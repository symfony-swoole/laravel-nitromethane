<?php

namespace App\Services;

/**
 * A singleton that keeps request state - what the leak detector is for.
 */
class LeakyCounter
{
    public int $count = 0;

    public ?string $lastUser = null;

    public static int $requests = 0;
}
