<?php

declare(strict_types=1);

namespace Wearesho\Delivery;

/** Effective state. The original submission and receipt remain independent evidence. */
enum Status: string
{
    case Queued = 'Queued';
    case Processing = 'Processing';
    case NotSent = 'NotSent';
    case Accepted = 'Accepted';
    case Rejected = 'Rejected';
    case Unknown = 'Unknown';
    case ProviderQueued = 'ProviderQueued';
    case ProviderAccepted = 'ProviderAccepted';
    case ProviderRejected = 'ProviderRejected';
    case ProviderCancelled = 'ProviderCancelled';
    case Sent = 'Sent';
    case Partial = 'Partial';
    case Delivered = 'Delivered';
    case Read = 'Read';
    case Expired = 'Expired';
    case Undelivered = 'Undelivered';
    case Failed = 'Failed';

    public function stage(): Stage
    {
        return match ($this) {
            self::Queued, self::Processing, self::NotSent => Stage::Dispatch,
            self::Accepted, self::Rejected, self::Unknown => Stage::Submission,
            default => Stage::Delivery,
        };
    }

    public function isDelivered(): bool
    {
        return $this === self::Delivered || $this === self::Read;
    }

    public static function fromEvidence(SubmissionResult $result, ?DeliveryReceipt $receipt = null): self
    {
        return match ($receipt?->status) {
            null, DeliveryStatus::Unknown => self::from($result->status->value),
            DeliveryStatus::Queued => self::ProviderQueued,
            DeliveryStatus::Accepted => self::ProviderAccepted,
            DeliveryStatus::Rejected => self::ProviderRejected,
            DeliveryStatus::Cancelled => self::ProviderCancelled,
            default => self::from($receipt->status->value),
        };
    }
}
