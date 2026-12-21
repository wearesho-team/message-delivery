<?php

declare(strict_types=1);

namespace Wearesho\Delivery;

/** @internal */
final class Identifier
{
    public static function check(?string ...$values): void
    {
        foreach ($values as $value) {
            if ($value !== null && trim($value) === '') {
                throw new \InvalidArgumentException('Identifiers must not be blank');
            }
        }
    }
}
