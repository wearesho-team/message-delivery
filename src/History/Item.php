<?php

declare(strict_types=1);

namespace Wearesho\Delivery\History;

use DateTimeImmutable;
use Wearesho\Delivery\Attempt;
use Wearesho\Delivery\DeliveryReceipt;
use Wearesho\Delivery\DeliveryStatus;
use Wearesho\Delivery\DispatchResult;
use Wearesho\Delivery\Scope;
use Wearesho\Delivery\Status;
use Wearesho\Delivery\SubmissionResult;
use Wearesho\Delivery\SubmissionStatus;

/** Immutable attempt snapshot. A null claim time marks queued work. */
final readonly class Item
{
    public function __construct(
        public Scope $scope,
        public string $requestId,
        public Attempt $attempt,
        public ?DateTimeImmutable $claimedAt = new DateTimeImmutable(),
        public ?SubmissionResult $result = null,
        public ?DateTimeImmutable $recordedAt = null,
        public ?string $gatewayId = null,
        public ?DeliveryReceipt $receipt = null,
        public ?DateTimeImmutable $receivedAt = null,
        public ?DateTimeImmutable $deliveredAt = null,
        public ?DateTimeImmutable $readAt = null,
    ) {
        $hasReport = $receipt !== null || $receivedAt !== null || $deliveredAt !== null || $readAt !== null;
        if (
            ($result === null && ($hasReport || $recordedAt !== null || $gatewayId !== null))
            || ($result !== null && ($claimedAt === null || $result->attemptId !== $attempt->id))
        ) {
            throw new \InvalidArgumentException('Inconsistent attempt snapshot');
        }
    }

    public function status(): Status
    {
        if ($this->result === null) {
            return $this->claimedAt === null ? Status::Queued : Status::Processing;
        }
        return Status::fromEvidence($this->result, $this->receipt);
    }

    public function dispatch(): DispatchResult
    {
        return new DispatchResult($this->attempt->id, $this->status(), $this->result);
    }

    public function withResult(SubmissionResult $result): self
    {
        if ($this->claimedAt === null || $this->result !== null || $result->attemptId !== $this->attempt->id) {
            throw new \LogicException('Expected an unresolved claim for this attempt');
        }
        return new self(
            $this->scope,
            $this->requestId,
            $this->attempt,
            $this->claimedAt,
            $result,
            new DateTimeImmutable(),
            $result->gatewayId,
        );
    }

    private function deliveryStatus(): DeliveryStatus
    {
        return $this->receipt?->status ?? DeliveryStatus::Unknown;
    }

    /**
     * Project an already matched and deduplicated report. A new snapshot means Applied.
     * Keep the original result intact even when a verified report recovers the gateway ID.
     */
    public function project(DeliveryReceipt $report): self|ReceiptOutcome
    {
        if ($this->result === null) {
            return ReceiptOutcome::Unmatched;
        }
        $next = $report->status;
        if ($next === DeliveryStatus::Unknown) {
            return ReceiptOutcome::Ignored;
        }
        if (
            $this->result->status === SubmissionStatus::NotSent
            || ($this->result->status === SubmissionStatus::Rejected && $next !== DeliveryStatus::Rejected)
        ) {
            return ReceiptOutcome::Conflict;
        }

        $current = $this->deliveryStatus();
        if (
            $current->pendingRank() === null && $next->pendingRank() === null
            && $current !== $next && !($current->isDelivered() && $next->isDelivered())
        ) {
            return ReceiptOutcome::Conflict;
        }

        $delivered = $this->deliveredAt;
        $read = $this->readAt;
        if ($next === DeliveryStatus::Delivered) {
            $delivered ??= $report->occurredAt;
        }
        if ($next === DeliveryStatus::Read) {
            $read ??= $report->occurredAt;
        }
        if ($delivered !== null && $read !== null && $delivered > $read) {
            return ReceiptOutcome::Conflict;
        }

        $gateway = $this->gatewayId;
        if ($this->result->status !== SubmissionStatus::Rejected) {
            $gateway ??= $report->reference->gatewayId;
        }
        $advance = $this->advances($report);
        if (
            !$advance && $gateway === $this->gatewayId
            && $delivered === $this->deliveredAt && $read === $this->readAt
        ) {
            return ReceiptOutcome::Ignored;
        }

        return new self(
            $this->scope,
            $this->requestId,
            $this->attempt,
            $this->claimedAt,
            $this->result,
            $this->recordedAt,
            $gateway,
            $advance ? $report : $this->receipt,
            $advance ? new DateTimeImmutable() : $this->receivedAt,
            $delivered,
            $read,
        );
    }

    private function advances(DeliveryReceipt $report): bool
    {
        $current = $this->deliveryStatus();
        if ($report->status === $current) {
            return $this->receipt->occurredAt === null && $report->occurredAt !== null;
        }
        if ($current->pendingRank() !== null) {
            $rank = $report->status->pendingRank();
            return $rank === null || $rank > $current->pendingRank();
        }
        return $current === DeliveryStatus::Delivered && $report->status === DeliveryStatus::Read;
    }
}
