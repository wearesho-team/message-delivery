<?php

declare(strict_types=1);

namespace Wearesho\Delivery;

interface ScopedInterface
{
    /** A stable provider and account alias, independent of credential rotation. */
    public function scope(): Scope;
}
