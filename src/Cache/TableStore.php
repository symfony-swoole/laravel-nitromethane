<?php

declare(strict_types=1);

namespace Nitromethane\Cache;

use Illuminate\Cache\RetrievesMultipleKeys;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Support\InteractsWithTime;
use Swoole\Table;

/**
 * The "nitro" cache store: values in a Swoole table, shared by every worker of the server and lost when it stops.
 * As fast as an in-process array, but one value for all workers. Keys longer than a table allows are hashed; a
 * value longer than the table's column (config/nitro.php, cache.bytes) is not stored.
 */
final class TableStore implements Store
{
    use InteractsWithTime;
    use RetrievesMultipleKeys;

    public function __construct(
        private readonly Table $table,
        private readonly int $maxBytes = 10000,
    ) {}

    public function get($key)
    {
        $row = $this->table->get($this->key($key));
        if ($row === false || $row === null) {
            return null;
        }

        if ($row['expiration'] !== 0 && $row['expiration'] <= $this->currentTime()) {
            $this->forget($key);

            return null;
        }

        return unserialize($row['value']);
    }

    public function put($key, $value, $seconds)
    {
        $value = serialize($value);
        if (strlen($value) > $this->maxBytes) {
            return false;
        }

        return $this->table->set($this->key($key), [
            'value' => $value,
            'expiration' => $seconds > 0 ? $this->availableAt($seconds) : 0,
        ]);
    }

    public function increment($key, $value = 1)
    {
        $current = $this->get($key);
        $new = ((int) $current) + $value;
        $row = $this->table->get($this->key($key));
        $this->table->set($this->key($key), [
            'value' => serialize($new),
            'expiration' => is_array($row) ? $row['expiration'] : 0,
        ]);

        return $new;
    }

    public function decrement($key, $value = 1)
    {
        return $this->increment($key, $value * -1);
    }

    public function forever($key, $value)
    {
        return $this->put($key, $value, 0);
    }

    public function touch($key, $seconds)
    {
        $row = $this->table->get($this->key($key));
        if ($row === false || $row === null) {
            return false;
        }

        return $this->table->set($this->key($key), [
            'value' => $row['value'],
            'expiration' => $seconds > 0 ? $this->availableAt($seconds) : 0,
        ]);
    }

    public function forget($key)
    {
        return $this->table->del($this->key($key));
    }

    public function flush()
    {
        foreach ($this->table as $key => $row) {
            $this->table->del($key);
        }

        return true;
    }

    public function getPrefix()
    {
        return '';
    }

    private function key(string $key): string
    {
        return strlen($key) > 56 ? 'h:' . md5($key) : $key;
    }
}
