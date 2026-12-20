<?php

declare(strict_types=1);

namespace Wearesho\Delivery;

enum DeliveryStatus: string
{
    case Unknown = 'Unknown';
    case Queued = 'Queued';
    case Accepted = 'Accepted';
    case Sent = 'Sent';
    case Partial = 'Partial';
    case Delivered = 'Delivered';
    case Read = 'Read';
    case Expired = 'Expired';
    case Undelivered = 'Undelivered';
    case Rejected = 'Rejected';
    case Failed = 'Failed';
    case Cancelled = 'Cancelled';

    public function isDelivered(): bool
    {
        return $this === self::Delivered || $this === self::Read;
    }

    /** @internal Terminal statuses have no pending rank. */
    public function pendingRank(): ?int
    {
        return match ($this) {
            self::Unknown => 0,
            self::Queued => 1,
            self::Accepted => 2,
            self::Sent => 3,
            self::Partial => 4,
            default => null,
        };
    }
}
