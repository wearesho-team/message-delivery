<?php

declare(strict_types=1);

namespace Wearesho\Delivery;

final readonly class Reference
{
    public function __construct(
        public Scope $scope,
        public ?string $gatewayId = null,
        public ?string $clientId = null,
        public ?string $recipientKey = null,
    ) {
        Identifier::check($gatewayId, $clientId, $recipientKey);
        if ($gatewayId === null && $clientId === null) {
            throw new \InvalidArgumentException('A gateway ID or client ID is required');
        }
    }

    public function equals(self $other): bool
    {
        return $this->scope->equals($other->scope)
            && $this->gatewayId === $other->gatewayId
            && $this->clientId === $other->clientId
            && $this->recipientKey === $other->recipientKey;
    }
}
