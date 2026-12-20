<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Tests;

use PHPUnit\Framework\TestCase;
use Wearesho\Delivery as D;

final class RequestTest extends TestCase
{
    public function testSnapshotDetachesReferencesAndDomainObjects(): void
    {
        $channels = ['viber', 'sms'];
        $options = [D\Options::CHANNEL => &$channels];
        $message = $this->createStub(D\MessageInterface::class);
        $message->method('getText')->willReturn('Hello');
        $message->method('getRecipient')->willReturn('receiver');
        $message->method('getOptions')->willReturn($options);
        $attempt = new D\Attempt('a', $message);
        $channels[0] = 'changed';
        self::assertInstanceOf(D\Message::class, $attempt->message);
        self::assertSame('Hello', $attempt->message->getText());
        self::assertSame('receiver', $attempt->message->getRecipient());
        self::assertSame(['viber', 'sms'], D\Options::get($attempt->message, D\Options::CHANNEL));
    }

    public function testInvalidIdentitiesAndMutableOptions(): void
    {
        $s = new D\Scope('example', 'test');
        $m = new D\Message('Hi', 'recipient');
        $a = new D\Attempt('a', $m, 'client', 'receiver');
        $recursive = [];
        $recursive['loop'] = &$recursive;
        $cases = [
            fn() => new D\Attempt('a', new D\Message('Hi', 'recipient', $recursive)),
            fn() => new D\Scope('example', ' '),
            fn() => new D\Attempt('', $m),
            fn() => new D\Attempt('a', new D\Message('Hi', 'recipient', [new \stdClass()])),
            fn() => new D\Request($s, 'r'),
            fn() => new D\Request($s, '', $a),
            fn() => new D\Request($s, 'r', $a, $a),
            fn() => new D\Request($s, 'r', $a, new D\Attempt('b', $m, 'client')),
            fn() => new D\Request($s, 'r', $a, new D\Attempt('b', $m, recipientKey: 'receiver')),
            fn() => new D\Reference($s, recipientKey: 'receiver'),
            fn() => new D\Reference($s, ''),
            fn() => new D\SubmissionResult('a', D\SubmissionStatus::Accepted, ''),
            fn() => new D\DeliveryReceipt(new D\Reference($s, 'g'), '', D\DeliveryStatus::Sent, 'Sent'),
        ];
        foreach ($cases as $case) {
            try {
                $case();
                self::fail('Invalid input accepted');
            } catch (\InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }
}
