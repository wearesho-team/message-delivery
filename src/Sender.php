<?php

declare(strict_types=1);

namespace Wearesho\Delivery;

final readonly class Sender implements SenderInterface
{
    private History\Service $history;

    public function __construct(private RequestPlannerInterface $adapter, History\RepositoryInterface $repository)
    {
        $this->history = new History\Service($adapter, $repository);
    }

    public function send(MessageInterface $message): DispatchResult
    {
        return $this->batch([$message])[0];
    }

    public function batch(iterable $messages): array
    {
        $plan = Plan::prepare($this->adapter, $messages);
        $positions = array_flip($plan->attemptIds);
        $completed = [];
        foreach ($plan->requests as $request) {
            try {
                $results = $this->history->submit($request);
            } catch (\Throwable $error) {
                $interrupted = array_map(fn(Attempt $a) => $positions[$a->id], $request->attempts);
                sort($interrupted);
                ksort($completed);
                throw new SubmissionInterrupted(
                    $plan->attemptIds,
                    $completed,
                    $interrupted,
                    array_values(array_diff(array_keys($plan->attemptIds), array_keys($completed), $interrupted)),
                    $error,
                );
            }
            foreach ($results as $result) {
                $completed[$positions[$result->attemptId]] = new DispatchResult(
                    $result->attemptId,
                    Status::fromEvidence($result),
                    $result,
                );
            }
        }
        ksort($completed);
        return array_values($completed);
    }
}
