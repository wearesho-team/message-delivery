<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Tests;

use PHPUnit\Framework\TestCase;
use Wearesho\Delivery as D;
use Wearesho\Delivery\History\MemoryRepository;

final class CapabilitiesTest extends TestCase
{
    public function testLookupValidatesAllReferencesEagerlyAndSurfacesPartialFailure(): void
    {
        $provider = new class implements D\StatusProviderInterface {
            public function scope(): D\Scope
            {
                return new D\Scope('turbosms', 'example');
            }

            public function lookup(D\Reference ...$references): iterable
            {
                foreach ($references as $reference) {
                    $this->scope()->assertMatches($reference->scope);
                    if ($reference->gatewayId === null) {
                        throw new \InvalidArgumentException('Gateway ID required');
                    }
                }
                return $this->reports(...$references);
            }

            private function reports(D\Reference ...$references): iterable
            {
                $failed = [];
                foreach ($references as $reference) {
                    if ($reference->gatewayId === 'inaccessible') {
                        $failed[] = $reference;
                    } else {
                        yield new D\DeliveryReceipt($reference, 'poll:1', D\DeliveryStatus::Delivered, 'Delivered');
                    }
                }
                if ($failed) {
                    throw new D\LookupException($failed);
                }
            }
        };
        $scope = $provider->scope();
        $ok = new D\Reference($scope, 'ok');
        $wrong = new D\Reference(new D\Scope('turbosms', 'other'), 'ok');
        foreach ([$wrong, new D\Reference($scope, clientId: 'no-gateway')] as $invalid) {
            try {
                $provider->lookup($ok, $invalid);
                self::fail('Did not validate eagerly');
            } catch (\InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
        $repo = new MemoryRepository();
        $repo->claim(new D\Request($scope, 'r', new D\Attempt('a', new D\Message('Hi', 'first'))));
        $repo->record(new D\SubmissionResult('a', D\SubmissionStatus::Accepted, 'ok'));
        $missing = new D\Reference($scope, 'inaccessible');
        try {
            foreach ($provider->lookup($ok, $missing) as $receipt) {
                $repo->apply($receipt);
            }
            self::fail('Partial failure was hidden');
        } catch (D\LookupException $exception) {
            self::assertSame([$missing], $exception->failed);
            self::assertTrue($repo->get('a')->status()->isDelivered());
        }
    }

    public function testParserAuthenticatesBytesBeforeReturning(): void
    {
        // Fixture for the header contract. Production verification belongs to each adapter.
        $parser = new class implements D\WebhookParserInterface {
            public function scope(): D\Scope
            {
                return new D\Scope('alphasms', 'example');
            }

            public function parse(string $body, array $headers): array
            {
                $signatures = [];
                foreach ($headers as $name => $values) {
                    if (strcasecmp($name, 'X-Signature') === 0) {
                        array_push($signatures, ...$values);
                    }
                }
                $expected = hash('sha256', $body . 'example-key');
                if (count($signatures) !== 1 || !hash_equals($expected, $signatures[0])) {
                    throw new D\AuthenticationException();
                }
                return [];
            }
        };
        $body = '{"example": true}';
        $signature = hash('sha256', $body . 'example-key');
        $valid = ['x-signature' => [$signature]];
        self::assertSame([], $parser->parse($body, $valid));
        $duplicates = $valid + ['X-Signature' => [$signature]];
        $rejected = 0;
        foreach ([[$body, []], [$body, $duplicates], [trim($body) . ' ', $valid]] as [$bytes, $headers]) {
            try {
                $parser->parse($bytes, $headers);
                self::fail('Invalid signature accepted');
            } catch (D\AuthenticationException) {
                ++$rejected;
            }
        }
        self::assertSame(3, $rejected);
    }
}
