<?php

declare(strict_types=1);

namespace Nitromethane\Coroutine\Exception;

use RuntimeException;

final class ConcurrentTimeout extends RuntimeException
{
    public static function after(float $seconds, int $pending, int $total): self
    {
        return new self(sprintf(
            '%d of %d concurrent callbacks did not finish within %.3f seconds.',
            $pending,
            $total,
            $seconds,
        ));
    }
}
