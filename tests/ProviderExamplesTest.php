<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Tests;

use PHPUnit\Framework\TestCase;
use Wearesho\Delivery as D;
use Wearesho\Delivery\History\MemoryRepository;
use Wearesho\Delivery\History\ReceiptOutcome;

/** Synthetic provider fields after authentication. No real transport or credentials. */
final class ProviderExamplesTest extends TestCase
{
    public function testAlphaSmsKeepsClientIdForPollingAndHandlesClientOnlyRefusal(): void
    {
        $scope = new D\Scope('alphasms', 'example');
        $repo = new MemoryRepository();
        $repo->claim(new D\Request(
            $scope,
            'req-a',
            new D\Attempt('a', new D\Message('Hi', 'first'), clientId: '12345'),
            new D\Attempt('b', new D\Message('Hi', 'second'), clientId: '12346'),
        ));
        $repo->record(new D\SubmissionResult('a', D\SubmissionStatus::Accepted, '98765'));
        $repo->record(new D\SubmissionResult('b', D\SubmissionStatus::Rejected));
        $item = $repo->get('a');
        $query = ['type' => 'status', 'id' => (int)$item->attempt->clientId];
        self::assertSame(12345, $query['id']);
        $hook = [
            'id' => '12345',
            'msg_id' => '98765',
            'success' => true,
            'status' => 'PARTIALLY DELIVERED',
            'updated' => '2026-01-02T10:00:00+02:00',
        ];
        $report = new D\DeliveryReceipt(
            new D\Reference($scope, $hook['msg_id'], $hook['id']),
            'hook:' . hash('sha256', json_encode($hook, JSON_THROW_ON_ERROR)),
            D\DeliveryStatus::Partial,
            $hook['status'],
            new \DateTimeImmutable($hook['updated']),
        );
        self::assertSame(ReceiptOutcome::Applied, $repo->apply($report));
        self::assertFalse($repo->get('a')->status()->isDelivered());
        self::assertSame(7200, $repo->get('a')->receipt->occurredAt->getOffset());
        $refusal = new D\DeliveryReceipt(
            new D\Reference($scope, clientId: '12346'),
            'hook:refusal',
            D\DeliveryStatus::Rejected,
            'REJECTED',
        );
        self::assertSame(ReceiptOutcome::Applied, $repo->apply($refusal));
        self::assertNull($repo->get('b')->gatewayId);
    }

    public function testTurboSmsMixedResponseAndHybridChannel(): void
    {
        $scope = new D\Scope('turbosms', 'example');
        $options = [D\Options::CHANNEL => ['viber', 'sms']];
        $repo = new MemoryRepository();
        $repo->claim(new D\Request(
            $scope,
            'sequence-01',
            new D\Attempt('a', new D\Message('Hi', 'first', $options)),
            new D\Attempt('b', new D\Message('Hi', 'second', $options)),
        ));
        $repo->record(new D\SubmissionResult('b', D\SubmissionStatus::Rejected, reason: 'invalid_recipient'));
        $repo->record(new D\SubmissionResult('a', D\SubmissionStatus::Accepted, 'gw-a'));
        $event = ['id' => '17', 'data' => ['message_id' => 'gw-a', 'status' => 'DELIVRD', 'channel' => 'sms']];
        $report = new D\DeliveryReceipt(
            new D\Reference($scope, $event['data']['message_id']),
            'hook:' . $event['id'],
            D\DeliveryStatus::Delivered,
            $event['data']['status'],
            channel: $event['data']['channel'],
        );
        self::assertSame(ReceiptOutcome::Applied, $repo->apply($report));
        self::assertSame(ReceiptOutcome::Duplicate, $repo->apply($report));
        self::assertSame('sequence-01', $repo->get('a')->requestId);
        self::assertSame($options, $repo->get('a')->attempt->message->getOptions());
        self::assertSame('sms', $repo->get('a')->receipt->channel);
        self::assertNull($repo->get('b')->gatewayId);
        self::assertFalse($repo->get('b')->result->isAccepted());
    }

    public function testTermiiBulkReportUpdatesOnlyTheNamedReceiver(): void
    {
        $scope = new D\Scope('termii', 'example');
        $repo = new MemoryRepository();
        $repo->claim(new D\Request(
            $scope,
            'req-t',
            new D\Attempt('t1', new D\Message('Hi', '+12025550101'), recipientKey: '12025550101'),
            new D\Attempt('t2', new D\Message('Hi', '+12025550102'), recipientKey: '12025550102'),
        ));
        $reply = json_decode(
            '{"message_id":90000000000000000000001,"message_id_str":"90000000000000000000001"}',
            true,
            flags: JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR,
        );
        $id = $reply['message_id_str'] ?? $reply['message_id'];
        foreach (['t1', 't2'] as $attempt) {
            $repo->record(new D\SubmissionResult($attempt, D\SubmissionStatus::Accepted, $id));
        }
        $event = ['message_id' => '90000000000000000000001', 'receiver' => '12025550102', 'status' => 'Message Sent'];
        $report = new D\DeliveryReceipt(
            new D\Reference($scope, $event['message_id'], recipientKey: $event['receiver']),
            'hook:' . hash('sha256', json_encode($event, JSON_THROW_ON_ERROR)),
            D\DeliveryStatus::Sent,
            $event['status'],
        );
        self::assertSame(ReceiptOutcome::Applied, $repo->apply($report));
        self::assertSame(D\DeliveryStatus::Unknown, $repo->get('t1')->status());
        self::assertSame(D\DeliveryStatus::Sent, $repo->get('t2')->status());
        self::assertNull($repo->get('t2')->deliveredAt);
    }
}
