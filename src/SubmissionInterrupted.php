<?php

declare(strict_types=1);

namespace Wearesho\Delivery;

/** Read history separately for the interrupted request, including any partial outcomes. */
final class SubmissionInterrupted extends Exception
{
    /**
     * @param list<string> $attemptIds Original input order
     * @param array<int,DispatchResult> $completed Finished requests keyed by input position
     * @param list<int> $interrupted Positions in the request that threw
     * @param list<int> $unstarted Positions in later requests
     */
    public function __construct(
        public readonly array $attemptIds,
        public readonly array $completed,
        public readonly array $interrupted,
        public readonly array $unstarted,
        \Throwable $previous,
    ) {
        parent::__construct('Submission interrupted. Reconcile by attempt ID before retrying.', 0, $previous);
    }
}
