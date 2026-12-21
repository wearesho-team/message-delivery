<?php

declare(strict_types=1);

namespace Wearesho\Delivery;

interface WebhookParserInterface extends ScopedInterface
{
    /**
     * Authenticate the original bytes before parsing, in the configured account.
     * Reject missing or ambiguous authentication headers.
     * @param array<string,list<string>> $headers Case-insensitive field names.
     * @return list<DeliveryReceipt>
     * @throws AuthenticationException
     * @throws Exception For malformed or unsupported reports.
     */
    public function parse(string $body, array $headers): array;
}
