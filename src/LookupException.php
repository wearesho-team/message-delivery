<?php

declare(strict_types=1);

namespace Wearesho\Delivery;

final class LookupException extends Exception
{
    /** @param non-empty-list<Reference> $failed */
    public function __construct(
        public readonly array $failed,
        string $message = 'Unable to retrieve all delivery reports',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
