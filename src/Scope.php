<?php

declare(strict_types=1);

namespace Wearesho\Delivery;

final readonly class Scope
{
    public function __construct(public string $provider, public string $account)
    {
        Identifier::check($provider, $account);
    }

    public function equals(self $other): bool
    {
        return $this->provider === $other->provider && $this->account === $other->account;
    }

    public function assertMatches(self $other): void
    {
        if (!$this->equals($other)) {
            throw new \InvalidArgumentException('Provider or account mismatch');
        }
    }
}
