<?php

declare(strict_types=1);

namespace Wearesho\Delivery;

final readonly class SubmissionResult
{
    public function __construct(
        public string $attemptId,
        public SubmissionStatus $status,
        public ?string $gatewayId = null,
        public ?string $reason = null,
    ) {
        Identifier::check($attemptId, $gatewayId);
    }

    public function isAccepted(): bool
    {
        return $this->status === SubmissionStatus::Accepted;
    }
}
