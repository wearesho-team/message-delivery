<?php

declare(strict_types=1);

namespace Wearesho\Delivery\Tests\History;

use PHPUnit\Framework\TestCase;
use Wearesho\Delivery as D;
use Wearesho\Delivery\History\MemoryRepository;
use Wearesho\Delivery\History\Service;

final class ServiceTest extends TestCase
{
    private MemoryRepository $repo;
    private D\Request $request;
    private D\Scope $scope;

    protected function setUp(): void
    {
        $this->repo = new MemoryRepository();
        $this->scope = new D\Scope('example', 'primary');
        $this->request = new D\Request(
            $this->scope,
            'request',
            new D\Attempt('01', new D\Message('Hi', 'first')),
            new D\Attempt('1', new D\Message('Hi', 'second')),
            new D\Attempt('3', new D\Message('Hi', 'third')),
        );
    }

    private function service(callable $submit): Service
    {
        $adapter = $this->createStub(D\ServiceInterface::class);
        $adapter->method('scope')->willReturn($this->scope);
        $adapter->method('submit')->willReturnCallback($submit);
        return new Service($adapter, $this->repo);
    }

    public function testDrainsOutOfOrderResponseAndFillsMissingBeforeConsumerStops(): void
    {
        $service = $this->service(function (): iterable {
            self::assertNull($this->repo->get('01')->result);
            self::assertSame('request', $this->repo->get('3')->requestId);
            yield new D\SubmissionResult('1', D\SubmissionStatus::Rejected, reason: 'invalid');
            self::assertSame('invalid', $this->repo->get('1')->result->reason);
            yield new D\SubmissionResult('01', D\SubmissionStatus::Accepted, '007');
        });
        $results = $service->submit($this->request);
        self::assertSame(['01', '1', '3'], array_column($results, 'attemptId'));
        self::assertTrue($results[0]->isAccepted());
        self::assertNull($results[1]->gatewayId);
        self::assertSame(D\SubmissionStatus::Unknown, $this->repo->get('3')->result->status);
        self::assertSame('007', $this->repo->get('01')->gatewayId);
    }

    public function testExceptionBeforeAndDuringIteration(): void
    {
        foreach ([false, true] as $partial) {
            $this->repo = new MemoryRepository();
            $stream = static function (): iterable {
                yield new D\SubmissionResult('01', D\SubmissionStatus::Accepted, 'a');
                throw new D\Exception('timeout');
            };
            $service = $this->service(static fn() => $partial ? $stream() : throw new D\Exception('timeout'));
            try {
                $service->submit($this->request);
                self::fail('Exception swallowed');
            } catch (D\Exception $error) {
                self::assertSame('timeout', $error->getMessage());
            }
            self::assertSame($partial, $this->repo->get('01')->result->isAccepted());
            self::assertSame(D\SubmissionStatus::Unknown, $this->repo->get('1')->result->status);
            self::assertSame(D\SubmissionStatus::Unknown, $this->repo->get('3')->result->status);
        }
    }

    public function testInvalidResultsNeverOverwriteAcceptedAttempts(): void
    {
        foreach (['01', 'foreign', null] as $invalid) {
            $this->repo = new MemoryRepository();
            $service = $this->service(static function () use ($invalid): iterable {
                yield new D\SubmissionResult('01', D\SubmissionStatus::Accepted, 'a');
                yield $invalid === null ? null : new D\SubmissionResult($invalid, D\SubmissionStatus::Rejected);
            });
            try {
                $service->submit($this->request);
                self::fail('Invalid result accepted');
            } catch (\UnexpectedValueException) {
                self::assertTrue($this->repo->get('01')->result->isAccepted());
                self::assertSame(D\SubmissionStatus::Unknown, $this->repo->get('1')->result->status);
                self::assertNull($this->repo->get('foreign'));
            }
        }
    }

    public function testWrongScopeOrInvalidInputDoesNotClaimOrSend(): void
    {
        $adapter = $this->createMock(D\ServiceInterface::class);
        $adapter->method('scope')->willReturn($this->scope);
        $adapter->expects(self::never())->method('submit');
        $adapter->expects(self::once())->method('validate')->willThrowException(new \InvalidArgumentException());
        $service = new Service($adapter, $this->repo);
        $other = new D\Request(new D\Scope('example', 'secondary'), 'other', ...$this->request->attempts);
        foreach ([$other, $this->request] as $request) {
            try {
                $service->submit($request);
                self::fail('Invalid request accepted');
            } catch (\InvalidArgumentException) {
                self::assertNull($this->repo->get('01'));
            }
        }
    }

    public function testDuplicateClaimPreventsRepeatTransport(): void
    {
        $adapter = $this->createMock(D\ServiceInterface::class);
        $adapter->method('scope')->willReturn($this->scope);
        $adapter->expects(self::once())->method('submit')->willReturn([]);
        $service = new Service($adapter, $this->repo);
        $service->submit($this->request);
        $this->expectException(D\DuplicateClaimException::class);
        $service->submit($this->request);
    }

    public function testStorageFailureStopsWritesAndSurfacesOriginalError(): void
    {
        $storage = $this->createMock(D\History\RepositoryInterface::class);
        $failure = new \RuntimeException('write failed');
        $storage->expects(self::once())->method('record')->willThrowException($failure);
        $service = new Service(new D\StubService($this->scope), $storage);
        try {
            $service->submit($this->request);
            self::fail('Storage error swallowed');
        } catch (\RuntimeException $error) {
            self::assertSame($failure, $error);
        }
    }

    public function testStubSendsWithoutInventingDelivery(): void
    {
        $service = new Service(new D\StubService($this->scope), $this->repo);
        self::assertSame(0.0, $service->balance()->getAmount());
        self::assertSame('stub-01', $service->submit($this->request)[0]->gatewayId);
        self::assertSame(D\DeliveryStatus::Unknown, $this->repo->get('01')->status());
    }
}
