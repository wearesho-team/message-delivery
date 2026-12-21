<?php

declare(strict_types=1);

namespace Wearesho\Delivery\History;

use Wearesho\Delivery\BalanceInterface;
use Wearesho\Delivery\Request;
use Wearesho\Delivery\Scope;
use Wearesho\Delivery\ServiceInterface;
use Wearesho\Delivery\SubmissionResult;
use Wearesho\Delivery\SubmissionStatus;

final readonly class Service implements ServiceInterface
{
    public function __construct(private ServiceInterface $adapter, private RepositoryInterface $repository)
    {
    }

    public function scope(): Scope
    {
        return $this->adapter->scope();
    }

    public function balance(): BalanceInterface
    {
        return $this->adapter->balance();
    }

    public function validate(Request $request): void
    {
        $this->scope()->assertMatches($request->scope);
        $this->adapter->validate($request);
    }

    /** @return list<SubmissionResult> Fully persisted, in input order. */
    public function submit(Request $request): array
    {
        $this->validate($request);
        $this->repository->claim($request);

        $results = [];
        foreach ($request->attempts as $attempt) {
            $results[$attempt->id] = null;
        }
        $storageFailed = false;
        try {
            foreach ($this->adapter->submit($request) as $result) {
                if (
                    !$result instanceof SubmissionResult
                    || !array_key_exists($result->attemptId, $results)
                    || $results[$result->attemptId] !== null
                ) {
                    throw new \UnexpectedValueException('Invalid, duplicate or foreign submission result');
                }
                $results[$result->attemptId] = $result;
                try {
                    $this->repository->record($result);
                } catch (\Throwable $error) {
                    $storageFailed = true;
                    throw $error;
                }
            }
        } finally {
            // Never mask a storage failure with another write. Leave the claim for reconciliation.
            if (!$storageFailed) {
                foreach ($request->attempts as $attempt) {
                    if ($results[$attempt->id] === null) {
                        $unknown = new SubmissionResult($attempt->id, SubmissionStatus::Unknown);
                        $this->repository->record($unknown);
                        $results[$attempt->id] = $unknown;
                    }
                }
            }
        }

        return array_values($results);
    }
}
