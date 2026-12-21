<?php

declare(strict_types=1);

namespace Wearesho\Delivery\History;

use Wearesho\Delivery\DeliveryReceipt;
use Wearesho\Delivery\DuplicateClaimException;
use Wearesho\Delivery\Request;
use Wearesho\Delivery\SubmissionResult;

/** Capture a StatusChanged for each effective transition atomically with the state change. */
interface RepositoryInterface
{
    /**
     * Atomically reserve every attempt before transport. No partial claims.
     * @throws DuplicateClaimException On a repeated attempt or scoped request/client ID.
     */
    public function claim(Request $request): void;

    /** Store the immediate outcome once. Never overwrite an earlier result. */
    public function record(SubmissionResult $result): void;

    /** Trusted lookup by globally unique ID, including any reserved work. Check scope before disclosure. */
    public function get(string $attemptId): ?Item;

    /** Resolve, deduplicate and advance under one transaction. See RepositoryTest. */
    public function apply(DeliveryReceipt $receipt): ReceiptOutcome;
}
