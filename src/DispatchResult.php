<?php

declare(strict_types=1);

namespace Wearesho\Delivery;

final readonly class DispatchResult
{
    public function __construct(
        public string $attemptId,
        public Status $status,
        public ?SubmissionResult $submission = null,
    ) {
        Identifier::check($attemptId);
        $pending = $status === Status::Queued || $status === Status::Processing;
        if ($pending !== ($submission === null)) {
            throw new \InvalidArgumentException('Submission must be present exactly after recording');
        }
        if ($submission === null) {
            return;
        }
        $valid = $status->stage() === Stage::Delivery
            ? $submission->status !== SubmissionStatus::NotSent
                && ($submission->status !== SubmissionStatus::Rejected || $status === Status::ProviderRejected)
            : $status === Status::fromEvidence($submission);
        if (!$valid || $attemptId !== $submission->attemptId) {
            throw new \InvalidArgumentException('Inconsistent dispatch result');
        }
    }
}
