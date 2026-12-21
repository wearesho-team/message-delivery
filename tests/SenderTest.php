<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Tests;

use PHPUnit\Framework\TestCase;
use Wearesho\Delivery as D;

final class SenderTest extends TestCase
{
    private D\Message $one;
    private D\Scope $scope;
    private D\History\MemoryRepository $repo;

    protected function setUp(): void
    {
        $this->one = new D\Message('Hello', '+12025550101');
        $this->scope = new D\Scope('example', 'primary');
        $this->repo = new D\History\MemoryRepository();
    }

    private function adapter(callable $plan, callable $submit): D\RequestPlannerInterface
    {
        $adapter = $this->createStub(D\RequestPlannerInterface::class);
        $adapter->method('scope')->willReturn($this->scope);
        $adapter->method('planRequests')->willReturnCallback($plan);
        $adapter->method('submit')->willReturnCallback($submit);
        return $adapter;
    }

    public function testStubAndRepeatedInputs(): void
    {
        $sender = new D\Sender(new D\StubService(), $this->repo);
        self::assertSame([], $sender->batch([]));
        $result = $sender->send($this->one);
        self::assertSame(D\Status::Accepted, $result->status);
        self::assertSame($result->attemptId, $result->submission->attemptId);
        self::assertEquals($result, $this->repo->get($result->attemptId)->dispatch());
        $messages = function () {
            yield 'same' => $this->one;
            yield 'same' => $this->one;
        };
        $results = $sender->batch($messages());
        self::assertSame([0, 1], array_keys($results));
        self::assertCount(3, array_unique(array_column([$result, ...$results], 'attemptId')));
    }

    public function testAllPlansValidatedBeforeFirstClaim(): void
    {
        $r = fn($id, $a) => new D\Request($this->scope, $id, $a);
        $bad = [
            fn($a) => [$r('a', $a[0])],
            fn($a) => [$r('a', $a[0]), $r('a', $a[1])],
            fn($a) => [$r('a', $a[0]), $r('b', $a[0])],
            fn($a) => [$r('a', $a[0]), $r('b', new D\Attempt('foreign', $this->one))],
            fn($a) => [$r('a', $a[0]), $r('b', new D\Attempt($a[1]->id, new D\Message('x', 'y')))],
            fn($a) => [$r('a', $a[0]), new D\Request(new D\Scope('x', 'y'), 'b', $a[1])],
            fn($a) => array_map(fn($i) => $r($i->id, new D\Attempt($i->id, $this->one, '1')), $a),
            fn($a) => [$r('a', $a[0]), $r('invalid', $a[1])],
        ];
        $repo = $this->createMock(D\History\RepositoryInterface::class);
        $repo->expects(self::never())->method('claim');
        foreach ($bad as $plan) {
            $adapter = $this->adapter($plan, fn() => self::fail('Sent before preflight'));
            $adapter->method('validate')->willReturnCallback(static function ($request) {
                if ($request->id === 'invalid') {
                    throw new \InvalidArgumentException('Invalid last chunk');
                }
            });
            try {
                (new D\Sender($adapter, $repo))->batch([$this->one, $this->one]);
                self::fail('Invalid plan');
            } catch (\InvalidArgumentException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    public function testReorderedMixedOutcomesAndMissingResult(): void
    {
        $adapter = $this->adapter(fn($a) => [
            new D\Request($this->scope, 'a', $a[2], $a[0]),
            new D\Request($this->scope, 'b', $a[1]),
        ], static function (D\Request $r) {
            if ($r->id === 'a') {
                yield new D\SubmissionResult($r->attempts[1]->id, D\SubmissionStatus::Rejected);
                yield new D\SubmissionResult($r->attempts[0]->id, D\SubmissionStatus::Accepted, 'ok');
            }
        });
        $out = (new D\Sender($adapter, $this->repo))->batch(array_fill(0, 3, $this->one));
        self::assertSame([D\Status::Rejected, D\Status::Unknown, D\Status::Accepted], array_column($out, 'status'));
    }

    public function testInterruptionKeepsEarlierAndPartialHistory(): void
    {
        $error = new \RuntimeException('timeout');
        $adapter = $this->adapter(fn($a) => [
            new D\Request($this->scope, 'first', $a[2]),
            new D\Request($this->scope, 'second', $a[3], $a[0]),
            new D\Request($this->scope, 'third', $a[1]),
        ], static function (D\Request $request) use ($error) {
            yield new D\SubmissionResult($request->attempts[0]->id, D\SubmissionStatus::Accepted, 'ok');
            if ($request->id === 'second') {
                throw $error;
            }
        });
        try {
            (new D\Sender($adapter, $this->repo))->batch(array_fill(0, 4, $this->one));
            self::fail('Expected interruption');
        } catch (D\SubmissionInterrupted $failure) {
            self::assertSame($error, $failure->getPrevious());
            self::assertSame([2], array_keys($failure->completed));
            self::assertSame([0, 3], $failure->interrupted);
            self::assertSame([1], $failure->unstarted);
            self::assertSame($failure->attemptIds[2], $failure->completed[2]->attemptId);
            self::assertSame(D\Status::Accepted, $this->repo->get($failure->attemptIds[3])->status());
            self::assertSame(D\Status::Unknown, $this->repo->get($failure->attemptIds[0])->status());
            self::assertNull($this->repo->get($failure->attemptIds[1]));
        }
    }

    public function testDomainChangesDuringPlanningCannotMutateTheSnapshot(): void
    {
        $text = 'original';
        $message = $this->createStub(D\MessageInterface::class);
        $message->method('getText')->willReturnCallback(static function () use (&$text) {
            return $text;
        });
        $message->method('getRecipient')->willReturn('+12025550101');
        $message->method('getOptions')->willReturn([]);
        $adapter = $this->adapter(function ($attempts) use (&$text) {
            $text = 'changed';
            return [new D\Request($this->scope, 'r', ...$attempts)];
        }, static fn() => []);
        $result = (new D\Sender($adapter, $this->repo))->send($message);
        self::assertSame('changed', $message->getText());
        self::assertSame('original', $this->repo->get($result->attemptId)->attempt->message->getText());
    }

    public function testStorageFailureDoesNotTriggerRecoveryReads(): void
    {
        $repo = $this->createMock(D\History\RepositoryInterface::class);
        $repo->expects(self::never())->method('get');
        $error = new \RuntimeException('write failed');
        $repo->expects(self::once())->method('record')->willThrowException($error);
        try {
            (new D\Sender(new D\StubService(), $repo))->send($this->one);
            self::fail('Storage error swallowed');
        } catch (D\SubmissionInterrupted $failure) {
            self::assertSame($error, $failure->getPrevious());
            self::assertSame([0], $failure->interrupted);
        }
    }
}
