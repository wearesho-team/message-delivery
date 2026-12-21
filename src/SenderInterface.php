<?php

declare(strict_types=1);

namespace Wearesho\Delivery;

interface SenderInterface
{
    public function send(MessageInterface $message): DispatchResult;

    /**
     * @param iterable<MessageInterface> $messages
     * @return list<DispatchResult> In input order, regardless of iteration keys.
     * @throws SubmissionInterrupted On interrupted synchronous execution.
     */
    public function batch(iterable $messages): array;
}
