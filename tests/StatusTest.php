<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Tests;

use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Wearesho\Delivery as D;

final class StatusTest extends TestCase
{
    public function testAllStagesAndEvidenceMappings(): void
    {
        $scope = new D\Scope('example', 'test');
        $result = new D\SubmissionResult('a', D\SubmissionStatus::Accepted);
        foreach (D\Status::cases() as $status) {
            $stage = match ($status->value) {
                'Queued', 'Processing', 'NotSent' => D\Stage::Dispatch,
                'Accepted', 'Rejected', 'Unknown' => D\Stage::Submission,
                default => D\Stage::Delivery,
            };
            self::assertSame($stage, $status->stage());
            self::assertSame(in_array($status->value, ['Delivered', 'Read'], true), $status->isDelivered());
        }
        foreach (D\DeliveryStatus::cases() as $status) {
            $report = new D\DeliveryReceipt(new D\Reference($scope, 'g'), 'e', $status, $status->value);
            $effective = D\Status::fromEvidence($result, $report);
            $name = match ($status->value) {
                'Unknown' => 'Accepted',
                'Queued', 'Accepted', 'Cancelled', 'Rejected' => 'Provider' . $status->value,
                default => $status->value,
            };
            self::assertSame($name, $effective->value);
        }
    }

    public function testQueuedWorkHasNoSubmissionOrReceipt(): void
    {
        $scope = new D\Scope('example', 'test');
        $attempt = new D\Attempt('a', new D\Message('Hi', 'recipient'));
        $item = new D\History\Item($scope, 'r', $attempt, null);
        self::assertSame(D\Status::Queued, $item->dispatch()->status);
        self::assertNull($item->dispatch()->submission);
        $result = new D\SubmissionResult('a', D\SubmissionStatus::Accepted);
        foreach (
            [
            fn() => $item->withResult($result),
            fn() => new D\History\Item($scope, 'r', $attempt, null, $result),
            fn() => new D\History\Item($scope, 'r', $attempt, null, receivedAt: new \DateTimeImmutable()),
            fn() => new D\History\Item($scope, 'r', $attempt, null, deliveredAt: new \DateTimeImmutable()),
            fn() => new D\History\Item($scope, 'r', $attempt, null, readAt: new \DateTimeImmutable()),
            fn() => new D\DispatchResult('a', D\Status::Accepted),
            fn() => new D\DispatchResult('a', D\Status::Queued, $result),
            fn() => new D\DispatchResult('b', D\Status::Accepted, $result),
            fn() => new D\DispatchResult('a', D\Status::Rejected, $result),
            ] as $invalid
        ) {
            try {
                $invalid();
                self::fail('Invalid snapshot');
            } catch (\LogicException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    public function testInitialQueueAndReentrantDrain(): void
    {
        $event = D\StatusChanged::between('a', null, D\Status::Queued);
        self::assertNull($event->previous);
        self::assertSame(D\Status::Queued, $event->current);
        $repo = new D\History\MemoryRepository();
        $result = (new D\Sender(new D\StubService(), $repo))->send(new D\Message('Hello', 'recipient'));
        $ref = new D\Reference($repo->get($result->attemptId)->scope, $result->submission->gatewayId);
        foreach (['first' => null, 'second' => new \DateTimeImmutable()] as $id => $time) {
            $report = new D\DeliveryReceipt($ref, $id, D\DeliveryStatus::Delivered, 'DELIVRD', $time);
            self::assertSame(D\History\ReceiptOutcome::Applied, $repo->apply($report));
        }
        $nested = $this->createStub(EventDispatcherInterface::class);
        $nested->method('dispatch')->willReturnCallback(fn() => $repo->dispatchEvents($nested));
        try {
            $repo->dispatchEvents($nested);
            self::fail('Recursive drain');
        } catch (\LogicException $error) {
            self::assertSame('Already dispatching events', $error->getMessage());
        }
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::exactly(3))->method('dispatch')->willReturnArgument(0);
        $repo->dispatchEvents($dispatcher);
        self::assertNotNull($repo->get($result->attemptId)->deliveredAt);
    }

    public function testDeliveryAfterUnknownAndRetryWithStableIds(): void
    {
        $repo = new D\History\MemoryRepository();
        $scope = new D\Scope('example', 'test');
        $one = new D\Message('Hello', 'recipient');
        $repo->claim(new D\Request($scope, 'r', new D\Attempt('a', $one, '123'), new D\Attempt('b', $one)));
        $report = fn($id, $state, $at = null) => new D\DeliveryReceipt(
            new D\Reference($scope, 'g', '123'),
            $id,
            $state,
            $state->value,
            $at,
        );
        $read = $report('read', D\DeliveryStatus::Read);
        self::assertSame(D\History\ReceiptOutcome::Unmatched, $repo->apply($read));
        $repo->record(new D\SubmissionResult('a', D\SubmissionStatus::Unknown));
        $repo->record(new D\SubmissionResult('b', D\SubmissionStatus::NotSent));
        $before = $repo->get('a')->dispatch();
        self::assertSame(D\SubmissionStatus::NotSent, $repo->get('b')->dispatch()->submission->status);
        self::assertSame(D\History\ReceiptOutcome::Applied, $repo->apply($read));
        self::assertSame(D\History\ReceiptOutcome::Duplicate, $repo->apply($read));
        $repo->apply($report('late', D\DeliveryStatus::Delivered, new \DateTimeImmutable()));
        $repo->apply($report('sent', D\DeliveryStatus::Sent));
        $repo->apply($report('bad', D\DeliveryStatus::Expired));
        $after = $repo->get('a')->dispatch();
        self::assertSame(D\Status::Unknown, $before->status);
        self::assertSame($before->submission, $after->submission);
        self::assertTrue($after->status->isDelivered());
        $dispatcher = new class implements EventDispatcherInterface {
            public array $events = [];

            public function dispatch(object $event): object
            {
                $this->events[] = $event;
                if (count($this->events) === 2) {
                    throw new \RuntimeException('listener');
                }
                return $event;
            }
        };
        try {
            $repo->dispatchEvents($dispatcher);
            self::fail('Expected listener failure');
        } catch (\RuntimeException $error) {
            self::assertSame('listener', $error->getMessage());
        }
        $repo->dispatchEvents($dispatcher);
        $repo->dispatchEvents($dispatcher);
        $events = $dispatcher->events;
        self::assertSame($events[1], $events[2]);
        self::assertCount(5, array_unique(array_column($events, 'eventId')));
        $states = [D\Status::Processing, D\Status::Processing, D\Status::Processing,
            D\Status::Unknown, D\Status::NotSent, D\Status::Read];
        self::assertSame($states, array_column($events, 'current'));
        self::assertNull($events[0]->previous);
        self::assertSame(D\Status::Unknown, $events[5]->previous);
    }
}
