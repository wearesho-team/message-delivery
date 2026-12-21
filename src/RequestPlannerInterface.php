<?php

declare(strict_types=1);

namespace Wearesho\Delivery;

interface RequestPlannerInterface extends ServiceInterface
{
    /**
     * Retain original attempt IDs and messages. Prepare provider keys without sending.
     * @param list<Attempt> $attempts
     * @return list<Request> One per wire operation.
     */
    public function planRequests(array $attempts): array;
}
