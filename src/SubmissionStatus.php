<?php

declare(strict_types=1);

namespace Wearesho\Delivery;

enum SubmissionStatus: string
{
    case Accepted = 'Accepted';
    case Rejected = 'Rejected';
    case Unknown = 'Unknown';
    case NotSent = 'NotSent';
}
