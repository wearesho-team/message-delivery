<?php

declare(strict_types=1);

namespace Wearesho\Delivery;

enum Stage: string
{
    case Dispatch = 'Dispatch';
    case Submission = 'Submission';
    case Delivery = 'Delivery';
}
