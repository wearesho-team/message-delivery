<?php

declare(strict_types=1);

namespace Wearesho\Delivery;

/** A single wire operation. Split and preflight all chunks before submitting the first. */
final readonly class Request
{
    /** @var non-empty-list<Attempt> */
    public array $attempts;

    public function __construct(public Scope $scope, public string $id, Attempt ...$attempts)
    {
        Identifier::check($id);
        if (!$attempts) {
            throw new \InvalidArgumentException('At least one attempt is required');
        }
        foreach (['id', 'clientId', 'recipientKey'] as $field) {
            $seen = [];
            foreach ($attempts as $attempt) {
                $key = $attempt->$field;
                if ($key === null) {
                    continue;
                }
                if (isset($seen[$key])) {
                    throw new \InvalidArgumentException("Duplicate $field in request");
                }
                $seen[$key] = true;
            }
        }
        $this->attempts = array_values($attempts);
    }
}
