<?php

declare(strict_types=1);

namespace Wearesho\Delivery;

interface StatusProviderInterface extends ScopedInterface
{
    /**
     * Validate every scope and required identifier before returning.
     * Consume to completion to surface partial failures after valid reports.
     * @return iterable<DeliveryReceipt>
     * @throws \InvalidArgumentException For invalid references.
     * @throws LookupException For missing or inaccessible results.
     */
    public function lookup(Reference ...$references): iterable;
}
