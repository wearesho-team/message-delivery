<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Tests\History;

use PHPUnit\Framework\TestCase;
use Wearesho\Delivery as D;
use Wearesho\Delivery\History\Item;
use Wearesho\Delivery\History\ReceiptOutcome;

final class ItemTest extends TestCase
{
    public function testEveryStatusPair(): void
    {
        $scope = new D\Scope('example', 'test');
        $ref = new D\Reference($scope, 'g');
        $item = new Item($scope, 'request', new D\Attempt('a', new D\Message('Hello', 'recipient')));
        $early = new D\DeliveryReceipt($ref, 'early', D\DeliveryStatus::Sent, 'Sent');
        self::assertSame(ReceiptOutcome::Unmatched, $item->project($early));
        $item = $item->withResult(new D\SubmissionResult('a', D\SubmissionStatus::Accepted, 'g'));
        $pending = ['Unknown', 'Queued', 'Accepted', 'Sent', 'Partial'];
        foreach (D\DeliveryStatus::cases() as $first) {
            $prior = $first === D\DeliveryStatus::Unknown
                ? $item
                : $item->project(new D\DeliveryReceipt($ref, 'one', $first, $first->value));
            self::assertSame(in_array($first->value, ['Delivered', 'Read'], true), $first->isDelivered());
            foreach (D\DeliveryStatus::cases() as $next) {
                $transition = $first->value . ' -> ' . $next->value;
                $projection = $prior->project(new D\DeliveryReceipt($ref, 'two', $next, $next->value));
                $from = array_search($first->value, $pending, true);
                $to = array_search($next->value, $pending, true);
                $expected = match (true) {
                    $first === $next, $transition === 'Read -> Delivered' => ReceiptOutcome::Ignored,
                    $transition === 'Delivered -> Read' => ReceiptOutcome::Applied,
                    $from === false && $to === false => ReceiptOutcome::Conflict,
                    $from === false, $to !== false && $to < $from => ReceiptOutcome::Ignored,
                    default => ReceiptOutcome::Applied,
                };
                if ($expected === ReceiptOutcome::Applied) {
                    self::assertInstanceOf(Item::class, $projection, $transition);
                    self::assertSame($next, $projection->receipt->status, $transition);
                } else {
                    self::assertSame($expected, $projection, $transition);
                }
            }
        }
    }

    public function testFillOnlyMissingTimesAndRejectImpossibleRead(): void
    {
        $scope = new D\Scope('example', 'test');
        $ref = new D\Reference($scope, 'g');
        $item = new Item($scope, 'request', new D\Attempt('a', new D\Message('Hello', 'recipient')));
        $item = $item->withResult(new D\SubmissionResult('a', D\SubmissionStatus::Accepted, 'g'));
        $status = D\DeliveryStatus::Delivered;
        $first = $item->project(new D\DeliveryReceipt($ref, 'one', $status, 'Delivered'));
        $at = new \DateTimeImmutable('2026-01-02T00:00:00Z');
        $earlier = $at->modify('-1 hour');
        $withTime = $first->project(new D\DeliveryReceipt($ref, 'two', $status, 'Delivered', $at));
        self::assertSame($at, $withTime->deliveredAt);
        $repeat = new D\DeliveryReceipt($ref, 'three', $status, 'Delivered', $earlier);
        self::assertSame(ReceiptOutcome::Ignored, $withTime->project($repeat));
        $read = new D\DeliveryReceipt($ref, 'four', D\DeliveryStatus::Read, 'Read', $earlier);
        self::assertSame(ReceiptOutcome::Conflict, $withTime->project($read));
        self::assertNull($first->deliveredAt);
    }
}
