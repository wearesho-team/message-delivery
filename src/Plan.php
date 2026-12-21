<?php

declare(strict_types=1);

namespace Wearesho\Delivery;

/** Fully checked wire requests plus the original input order. */
final readonly class Plan
{
    /**
     * @param list<string> $attemptIds
     * @param list<Request> $requests
     */
    private function __construct(public array $attemptIds, public array $requests)
    {
    }

    public static function id(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** @param iterable<MessageInterface> $messages */
    public static function prepare(RequestPlannerInterface $adapter, iterable $messages): self
    {
        $inputs = [];
        foreach ($messages as $message) {
            $attempt = new Attempt(self::id(), $message);
            if (isset($inputs[$attempt->id])) {
                throw new \LogicException('Duplicate generated attempt ID');
            }
            $inputs[$attempt->id] = $attempt;
        }
        if (!$inputs) {
            return new self([], []);
        }
        $scope = $adapter->scope();
        $order = array_keys($inputs);
        $requests = $adapter->planRequests(array_values($inputs));
        $ids = $clients = [];
        foreach ($requests as $request) {
            if (!$request instanceof Request || isset($ids[$request->id])) {
                throw new \InvalidArgumentException('Invalid or duplicate planned request');
            }
            $scope->assertMatches($request->scope);
            $ids[$request->id] = true;
            foreach ($request->attempts as $attempt) {
                $message = $inputs[$attempt->id]->message ?? null;
                if (
                    $message === null || $attempt->message->getText() !== $message->getText()
                    || $attempt->message->getRecipient() !== $message->getRecipient()
                    || $attempt->message->getOptions() !== $message->getOptions()
                ) {
                    throw new \InvalidArgumentException('Foreign, repeated or modified attempt');
                }
                unset($inputs[$attempt->id]);
                if ($attempt->clientId !== null) {
                    if (isset($clients[$attempt->clientId])) {
                        throw new \InvalidArgumentException('Repeated client ID across requests');
                    }
                    $clients[$attempt->clientId] = true;
                }
            }
            $adapter->validate($request);
        }
        if ($inputs) {
            throw new \InvalidArgumentException('Incomplete plan');
        }
        return new self($order, array_values($requests));
    }
}
