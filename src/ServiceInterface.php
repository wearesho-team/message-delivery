<?php

declare(strict_types=1);

namespace Wearesho\Delivery;

interface ServiceInterface extends ScopedInterface
{
    public function balance(): BalanceInterface;

    /**
     * Pure preflight of scope, normalized keys, options and wire limits.
     * @throws \InvalidArgumentException
     */
    public function validate(Request $request): void;

    /**
     * Validate eagerly, then send exactly one request. Results may arrive in any order.
     * @return iterable<SubmissionResult> One per attempt, identified by attemptId.
     * @throws Exception On transport failure. Never assume a retry is safe.
     */
    public function submit(Request $request): iterable;
}
