<?php

declare(strict_types=1);

namespace Wearesho\Delivery\History;

enum ReceiptOutcome: string
{
    case Applied = 'Applied';
    case Ignored = 'Ignored';
    case Duplicate = 'Duplicate';
    case Unmatched = 'Unmatched';
    case Ambiguous = 'Ambiguous';
    case Conflict = 'Conflict';
}
