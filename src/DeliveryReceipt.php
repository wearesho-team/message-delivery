<?php

declare(strict_types=1);

namespace Wearesho\Delivery;

final readonly class DeliveryReceipt
{
    public function __construct(
        public Reference $reference,
        public string $eventId,
        public DeliveryStatus $status,
        public string $rawStatus,
        public ?\DateTimeImmutable $occurredAt = null,
        public ?string $channel = null,
        public ?string $reason = null,
    ) {
        Identifier::check($eventId);
    }

    /** Compare identifiers strictly, and provider instants independent of timezone. */
    public function equals(self $other): bool
    {
        return $this->reference->equals($other->reference)
            && $this->eventId === $other->eventId
            && $this->status === $other->status
            && $this->rawStatus === $other->rawStatus
            && $this->occurredAt == $other->occurredAt
            && $this->channel === $other->channel
            && $this->reason === $other->reason;
    }
}
