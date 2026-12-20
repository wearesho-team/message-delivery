<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Test\History;

use PHPUnit\Framework\TestCase;
use Wearesho\Delivery\Attempt;
use Wearesho\Delivery\DeliveryReceipt;
use Wearesho\Delivery\DeliveryStatus;
use Wearesho\Delivery\DuplicateClaimException;
use Wearesho\Delivery\History\ReceiptOutcome;
use Wearesho\Delivery\History\RepositoryInterface;
use Wearesho\Delivery\Message;
use Wearesho\Delivery\Reference;
use Wearesho\Delivery\Request;
use Wearesho\Delivery\Scope;
use Wearesho\Delivery\SubmissionResult;
use Wearesho\Delivery\SubmissionStatus;

/** Extend with a fresh, empty repository per test. */
abstract class RepositoryTest extends TestCase
{
    protected RepositoryInterface $repository;
    private Scope $scope;
    private Message $message;

    abstract protected function createRepository(): RepositoryInterface;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repository = $this->createRepository();
        $this->scope = new Scope('example', 'primary');
        $this->message = new Message('Hello', 'receiver');
    }

    private function report(
        Reference $ref,
        string $event = 'event',
        DeliveryStatus $status = DeliveryStatus::Delivered,
        ?string $at = null,
    ): DeliveryReceipt {
        return new DeliveryReceipt(
            $ref,
            $event,
            $status,
            $status->value,
            $at === null ? null : new \DateTimeImmutable($at),
        );
    }

    private function submit(
        string $id = 'a',
        ?string $gateway = 'gateway',
        SubmissionStatus $status = SubmissionStatus::Accepted,
        ?Scope $scope = null,
    ): Reference {
        $scope ??= $this->scope;
        $this->repository->claim(new Request($scope, 'req-' . $id, new Attempt($id, $this->message, 'client-' . $id)));
        $this->repository->record(new SubmissionResult($id, $status, $gateway));
        return new Reference($scope, $gateway, 'client-' . $id);
    }

    public function testClaimsAreAtomicAndScoped(): void
    {
        $repo = $this->repository;
        $this->submit();
        $new = new Attempt('new', $this->message, 'new');
        foreach (
            [
            new Request($this->scope, 'req-a', $new),
            new Request($this->scope, 'other', $new, new Attempt('a', $this->message)),
            new Request($this->scope, 'other', $new, new Attempt('b', $this->message, 'client-a')),
            ] as $duplicate
        ) {
            try {
                $repo->claim($duplicate);
                self::fail('Duplicate claim succeeded');
            } catch (DuplicateClaimException) {
                self::assertNull($repo->get('new'));
            }
        }
        $other = new Scope('example', 'secondary');
        $repo->claim(new Request($other, 'req-a', new Attempt('b', $this->message, 'client-a')));
        self::assertNull($repo->get('b')->result);
        $this->expectException(DuplicateClaimException::class);
        $repo->claim(new Request($other, 'other', new Attempt('a', $this->message)));
    }

    public function testRecordRequiresClaim(): void
    {
        $this->expectException(\LogicException::class);
        $this->repository->record(new SubmissionResult('absent', SubmissionStatus::Rejected));
    }

    public function testCannotOverwriteRecordedSubmission(): void
    {
        $this->submit();
        $this->expectException(\LogicException::class);
        $this->repository->record(new SubmissionResult('a', SubmissionStatus::Unknown));
    }

    public function testEarlyEventReplayAndScopedDeduplication(): void
    {
        $repo = $this->repository;
        $ref = new Reference($this->scope, '001', 'client');
        $event = $this->report($ref);
        self::assertSame(ReceiptOutcome::Unmatched, $repo->apply($event));
        $repo->claim(new Request($this->scope, 'request', new Attempt('a', $this->message, 'client')));
        self::assertSame(ReceiptOutcome::Unmatched, $repo->apply($event));
        $repo->record(new SubmissionResult('a', SubmissionStatus::Accepted, '001'));
        self::assertSame(ReceiptOutcome::Applied, $repo->apply($event));
        self::assertSame(ReceiptOutcome::Duplicate, $repo->apply($this->report($ref)));
        self::assertSame(ReceiptOutcome::Conflict, $repo->apply($this->report($ref, 'event', DeliveryStatus::Read)));
        self::assertSame(ReceiptOutcome::Conflict, $repo->apply($this->report(new Reference($this->scope, '1'))));
        self::assertSame(DeliveryStatus::Delivered, $repo->get('a')->status());

        foreach ([new Scope('example', 'other'), new Scope('other', 'primary')] as $i => $scope) {
            $other = $this->report(new Reference($scope, '001'));
            self::assertSame(ReceiptOutcome::Unmatched, $repo->apply($other));
            $this->submit("other-$i", '001', scope: $scope);
            self::assertSame(ReceiptOutcome::Applied, $repo->apply($other));
        }
    }

    public function testRecoverGatewayOnlyWithVerifiedClientAndConcreteEvidence(): void
    {
        $repo = $this->repository;
        $this->submit(gateway: null, status: SubmissionStatus::Unknown);
        $this->submit('b', 'taken');
        foreach (
            [
            new Reference($this->scope, 'taken', 'client-a'),
            new Reference($this->scope, 'taken', 'unknown'),
            new Reference($this->scope, 'taken', recipientKey: 'unexpected'),
            ] as $bad
        ) {
            self::assertSame(ReceiptOutcome::Conflict, $repo->apply($this->report($bad)));
        }
        $both = new Reference($this->scope, '00042', 'client-a');
        $unknown = $this->report($both, 'u', DeliveryStatus::Unknown);
        self::assertSame(ReceiptOutcome::Ignored, $repo->apply($unknown));
        self::assertSame(ReceiptOutcome::Duplicate, $repo->apply($unknown));
        self::assertNull($repo->get('a')->gatewayId);
        self::assertSame(ReceiptOutcome::Applied, $repo->apply($this->report($both, 's', DeliveryStatus::Sent)));
        self::assertSame('00042', $repo->get('a')->gatewayId);
        self::assertNull($repo->get('a')->result->gatewayId);
        self::assertSame(SubmissionStatus::Unknown, $repo->get('a')->result->status);
        $wrong = new Reference($this->scope, '42', 'client-a');
        self::assertSame(ReceiptOutcome::Conflict, $repo->apply($this->report($wrong, 'mismatch')));
        $gateway = new Reference($this->scope, '00042');
        self::assertSame(ReceiptOutcome::Applied, $repo->apply($this->report($gateway)));
    }

    public function testBulkReceiverRequiredEvenWhileOtherResultsArePending(): void
    {
        $repo = $this->repository;
        $id = '90000000000000000000001';
        $repo->claim(new Request(
            $this->scope,
            'bulk',
            new Attempt('a', $this->message, recipientKey: 'first'),
            new Attempt('b', new Message('Hello', 'other'), recipientKey: 'second'),
        ));
        $repo->record(new SubmissionResult('a', SubmissionStatus::Accepted, $id));
        $missing = $this->report(new Reference($this->scope, $id));
        $event = $this->report(new Reference($this->scope, $id, recipientKey: 'second'));
        self::assertSame(ReceiptOutcome::Ambiguous, $repo->apply($missing));
        self::assertSame(ReceiptOutcome::Unmatched, $repo->apply($event));
        $repo->record(new SubmissionResult('b', SubmissionStatus::Accepted, $id));
        self::assertSame(ReceiptOutcome::Ambiguous, $repo->apply($missing));
        self::assertSame(ReceiptOutcome::Applied, $repo->apply($event));
        self::assertSame(DeliveryStatus::Unknown, $repo->get('a')->status());
        self::assertSame(DeliveryStatus::Delivered, $repo->get('b')->status());
        self::assertSame($id, $repo->get('b')->gatewayId);
    }

    public function testUnresolvedClaimsOnlyDeferReportsForTheirOwnRequest(): void
    {
        $repo = $this->repository;
        $repo->claim(new Request(
            $this->scope,
            'other',
            new Attempt('unresolved', $this->message, 'unrelated', 'first'),
        ));
        $repo->claim(new Request(
            $this->scope,
            'bulk',
            new Attempt('a', $this->message, 'client-a', 'second'),
            new Attempt('b', $this->message, 'client-b', 'third'),
        ));
        $repo->record(new SubmissionResult('a', SubmissionStatus::Accepted, 'shared'));

        $wrongReceiver = new Reference($this->scope, 'shared', recipientKey: 'first');
        $wrongClient = new Reference($this->scope, 'shared', 'unrelated', 'first');
        self::assertSame(ReceiptOutcome::Conflict, $repo->apply($this->report($wrongReceiver, 'one')));
        self::assertSame(ReceiptOutcome::Conflict, $repo->apply($this->report($wrongClient, 'two')));
        $mismatch = new Reference($this->scope, 'shared', 'client-b', 'second');
        self::assertSame(ReceiptOutcome::Conflict, $repo->apply($this->report($mismatch, 'mismatch')));
        $sibling = $this->report(new Reference($this->scope, 'shared', 'client-b', 'third'));
        self::assertSame(ReceiptOutcome::Unmatched, $repo->apply($sibling));
        $repo->record(new SubmissionResult('b', SubmissionStatus::Accepted, 'shared'));
        self::assertSame(ReceiptOutcome::Applied, $repo->apply($sibling));
        self::assertSame(DeliveryStatus::Unknown, $repo->get('a')->status());
        self::assertNull($repo->get('unresolved')->result);
    }

    public function testPendingClientCannotClaimAnUnrelatedGateway(): void
    {
        $this->submit();
        $this->repository->claim(new Request(
            $this->scope,
            'unrelated',
            new Attempt('b', $this->message, 'client-b'),
        ));
        $wrong = $this->report(new Reference($this->scope, 'gateway', 'client-b'));
        self::assertSame(ReceiptOutcome::Conflict, $this->repository->apply($wrong));
        self::assertNull($this->repository->get('b')->result);
    }

    public function testMultipleMatchesAreNeverResolvedByRowOrder(): void
    {
        $this->submit();
        $ref = $this->submit('b');
        $shared = new Reference($this->scope, 'gateway');
        self::assertSame(ReceiptOutcome::Ambiguous, $this->repository->apply($this->report($shared)));
        self::assertSame(ReceiptOutcome::Applied, $this->repository->apply($this->report($ref)));
        self::assertSame(DeliveryStatus::Unknown, $this->repository->get('a')->status());
    }

    public function testNegativeOutcomesAndSubmissionCompatibility(): void
    {
        $repo = $this->repository;
        $ref = $this->submit(gateway: null, status: SubmissionStatus::Rejected);
        self::assertSame(ReceiptOutcome::Conflict, $repo->apply($this->report($ref)));
        $rejection = $this->report($ref, 'reject', DeliveryStatus::Rejected);
        self::assertSame(ReceiptOutcome::Applied, $repo->apply($rejection));
        $skipped = $this->submit('b', null, SubmissionStatus::NotSent);
        self::assertSame(ReceiptOutcome::Conflict, $repo->apply($this->report($skipped, 'other')));
        $pending = $this->submit('c');
        self::assertSame(ReceiptOutcome::Applied, $repo->apply($this->report($pending, 'x', DeliveryStatus::Expired)));
        foreach ([DeliveryStatus::Undelivered, DeliveryStatus::Delivered, DeliveryStatus::Read] as $status) {
            self::assertSame(ReceiptOutcome::Conflict, $repo->apply($this->report($pending, $status->value, $status)));
        }
        self::assertSame(DeliveryStatus::Expired, $repo->get('c')->status());
    }

    public function testProgressionAndReadBeforeDelivery(): void
    {
        $ref = $this->submit();
        $repo = $this->repository;
        $pending = [DeliveryStatus::Queued, DeliveryStatus::Accepted, DeliveryStatus::Sent, DeliveryStatus::Partial];
        foreach ($pending as $step) {
            self::assertSame(ReceiptOutcome::Applied, $repo->apply($this->report($ref, $step->value, $step)));
        }
        $read = $this->report($ref, 'read', DeliveryStatus::Read, '2026-01-01T10:01:00+02:00');
        self::assertSame(ReceiptOutcome::Applied, $repo->apply($read));
        self::assertNull($repo->get('a')->deliveredAt);
        $late = $this->report($ref, 'late', DeliveryStatus::Delivered, '2026-01-01T08:02:00Z');
        self::assertSame(ReceiptOutcome::Conflict, $repo->apply($late));
        $delivered = $this->report($ref, 'dlr', DeliveryStatus::Delivered, '2026-01-01T08:00:00Z');
        self::assertSame(ReceiptOutcome::Applied, $repo->apply($delivered));
        self::assertSame(ReceiptOutcome::Ignored, $repo->apply($this->report($ref, 'poll', DeliveryStatus::Sent)));
        $item = $repo->get('a');
        self::assertSame(DeliveryStatus::Read, $item->status());
        self::assertEquals($read->occurredAt, $item->readAt);
        self::assertEquals($delivered->occurredAt, $item->deliveredAt);
        self::assertSame('read', $item->receipt->eventId);
    }
}
