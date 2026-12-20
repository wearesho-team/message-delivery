<?php

declare(strict_types=1);

namespace Wearesho\Delivery;

final readonly class Attempt
{
    public Message $message;

    public function __construct(
        public string $id,
        MessageInterface $message,
        public ?string $clientId = null,
        public ?string $recipientKey = null,
    ) {
        Identifier::check($id, $clientId, $recipientKey);
        $this->message = new Message(
            $message->getText(),
            $message->getRecipient(),
            self::snapshot($message->getOptions()),
        );
    }

    /** Rebuild arrays to detach PHP references as well as mutable message implementations. */
    private static function snapshot(array $options, int $depth = 0): array
    {
        if ($depth > 64) {
            throw new \InvalidArgumentException('Recursive or deeply nested message options');
        }
        $copy = [];
        foreach ($options as $key => $value) {
            $copy[$key] = match (true) {
                is_array($value) => self::snapshot($value, $depth + 1),
                is_scalar($value), $value === null => $value,
                default => throw new \InvalidArgumentException('Message options must contain only values and arrays'),
            };
        }
        return $copy;
    }
}
