<?php

declare(strict_types=1);

namespace Wearesho\Delivery;

use DateTimeImmutable;

/** A single effective transition. Persist and reuse eventId on listener retries. */
final readonly class StatusChanged
{
    public function __construct(
        public string $eventId,
        public string $attemptId,
        public ?Status $previous,
        public Status $current,
        public DateTimeImmutable $occurredAt,
    ) {
        Identifier::check($eventId, $attemptId);
        if ($previous === $current) {
            throw new \InvalidArgumentException('Expected an effective change');
        }
    }

    public static function between(string $attemptId, ?Status $previous, Status $current): ?self
    {
        return $previous === $current ? null : new self(
            bin2hex(random_bytes(16)),
            $attemptId,
            $previous,
            $current,
            new DateTimeImmutable(),
        );
    }
}
