<?php

declare(strict_types=1);

namespace Wearesho\Delivery\History;

use Psr\EventDispatcher\EventDispatcherInterface;
use Wearesho\Delivery\StatusChanged;
use Wearesho\Delivery\DeliveryReceipt;
use Wearesho\Delivery\DuplicateClaimException;
use Wearesho\Delivery\Reference;
use Wearesho\Delivery\Request;
use Wearesho\Delivery\SubmissionResult;
use Wearesho\Delivery\SubmissionStatus;

/** Single-process reference implementation for tests. */
final class MemoryRepository implements RepositoryInterface
{
    /** @var array<array-key, Item> */
    private array $items = [];

    /** @var array<string, DeliveryReceipt> */
    private array $events = [];

    /** @var array<string,StatusChanged> */
    private array $pending = [];
    private bool $dispatching = false;

    /** Synchronously drain in order. A failed event stays at the head for retry. */
    public function dispatchEvents(EventDispatcherInterface $dispatcher): void
    {
        if ($this->dispatching) {
            throw new \LogicException('Already dispatching events');
        }
        $this->dispatching = true;
        try {
            while ($this->pending) {
                $id = array_key_first($this->pending);
                $dispatcher->dispatch($this->pending[$id]);
                unset($this->pending[$id]);
            }
        } finally {
            $this->dispatching = false;
        }
    }

    private function save(Item $item): void
    {
        $id = $item->attempt->id;
        $event = StatusChanged::between($id, $this->get($id)?->status(), $item->status());
        $this->items[$id] = $item;
        if ($event !== null) {
            $this->pending[$event->eventId] = $event;
        }
    }

    public function claim(Request $request): void
    {
        $claims = [];
        $claimedAt = new \DateTimeImmutable();
        $clients = array_column($request->attempts, 'clientId');
        foreach ($this->items as $item) {
            if (!$item->scope->equals($request->scope)) {
                continue;
            }
            $client = $item->attempt->clientId;
            if ($item->requestId === $request->id || ($client !== null && in_array($client, $clients, true))) {
                throw new DuplicateClaimException('Request or client ID already claimed in this scope');
            }
        }
        foreach ($request->attempts as $attempt) {
            if (isset($this->items[$attempt->id])) {
                throw new DuplicateClaimException('Attempt already claimed');
            }
            $claims[$attempt->id] = new Item($request->scope, $request->id, $attempt, $claimedAt);
        }
        foreach ($claims as $item) {
            $this->save($item);
        }
    }

    public function record(SubmissionResult $result): void
    {
        $item = $this->get($result->attemptId) ?? throw new \LogicException('Unclaimed attempt');
        $this->save($item->withResult($result));
    }

    public function get(string $attemptId): ?Item
    {
        return $this->items[$attemptId] ?? null;
    }

    public function apply(DeliveryReceipt $receipt): ReceiptOutcome
    {
        $scope = $receipt->reference->scope;
        $key = serialize([$scope->provider, $scope->account, $receipt->eventId]);
        if (isset($this->events[$key])) {
            return $this->events[$key]->equals($receipt) ? ReceiptOutcome::Duplicate : ReceiptOutcome::Conflict;
        }
        $item = $this->resolve($receipt->reference);
        if ($item instanceof ReceiptOutcome) {
            return $item;
        }
        $projection = $item->project($receipt);
        if ($projection instanceof Item) {
            $this->save($projection);
            $this->events[$key] = $receipt;
            return ReceiptOutcome::Applied;
        }
        if ($projection === ReceiptOutcome::Ignored) {
            $this->events[$key] = $receipt;
        }
        return $projection;
    }

    private function resolve(Reference $ref): Item|ReceiptOutcome
    {
        $client = null;
        $gateways = [];
        $pendingRequests = [];
        foreach ($this->items as $item) {
            if (!$item->scope->equals($ref->scope)) {
                continue;
            }
            if ($ref->clientId !== null && $item->attempt->clientId === $ref->clientId) {
                $client = $item;
            }
            if ($ref->gatewayId !== null && $item->gatewayId === $ref->gatewayId) {
                $gateways[] = $item;
            }
            if (
                $ref->recipientKey !== null && $item->attempt->recipientKey === $ref->recipientKey
                && $item->result === null
            ) {
                $pendingRequests[$item->requestId] = true;
            }
        }

        if ($ref->clientId !== null) {
            if ($client === null) {
                return $gateways ? ReceiptOutcome::Conflict : ReceiptOutcome::Unmatched;
            }
            if ($ref->recipientKey !== null && $client->attempt->recipientKey !== $ref->recipientKey) {
                return ReceiptOutcome::Conflict;
            }
            if ($client->result === null) {
                $sameRequest = array_any($gateways, static fn(Item $item) => $item->requestId === $client->requestId);
                return !$gateways || $sameRequest ? ReceiptOutcome::Unmatched : ReceiptOutcome::Conflict;
            }
            if ($ref->gatewayId !== null && $client->gatewayId !== $ref->gatewayId) {
                // A verified client can recover a previously unseen gateway ID after a timeout.
                if (
                    $client->gatewayId !== null || $gateways
                    || !in_array($client->result->status, [SubmissionStatus::Accepted, SubmissionStatus::Unknown], true)
                ) {
                    return ReceiptOutcome::Conflict;
                }
            }
            $candidates = [$client];
        } else {
            $candidates = $gateways;
        }

        if (!$candidates) {
            return ReceiptOutcome::Unmatched;
        }
        if ($ref->recipientKey === null) {
            if (count($candidates) > 1 || $candidates[0]->attempt->recipientKey !== null) {
                return ReceiptOutcome::Ambiguous;
            }
            return $candidates[0];
        }
        $matches = array_values(array_filter(
            $candidates,
            static fn(Item $item) => $item->attempt->recipientKey === $ref->recipientKey,
        ));
        if (!$matches) {
            // A bulk receipt may arrive between two record() calls.
            $pendingSibling = $client === null && array_any(
                $gateways,
                static fn(Item $item) => isset($pendingRequests[$item->requestId]),
            );
            return $pendingSibling ? ReceiptOutcome::Unmatched : ReceiptOutcome::Conflict;
        }
        return count($matches) === 1 ? $matches[0] : ReceiptOutcome::Ambiguous;
    }
}
