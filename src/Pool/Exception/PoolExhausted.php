<?php

declare(strict_types=1);

namespace Nitromethane\Pool\Exception;

use RuntimeException;

final class PoolExhausted extends RuntimeException
{
    public static function waited(string $pool, int $size, float $seconds): self
    {
        return new self(sprintf(
            'All %d connections of the pool "%s" stayed in use for %.1f seconds. Raise its size in config/nitro.php '
            . '(pools), or lower the concurrent requests per worker.',
            $size,
            $pool,
            $seconds,
        ));
    }
}
