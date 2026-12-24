<?php

declare(strict_types=1);

namespace Nitromethane\Redis;

use Nitromethane\Coroutine\Context;
use Nitromethane\Coroutine\Scope;
use Nitromethane\Pool\Pools;

/**
 * A Redis connection whose client each coroutine borrows from the worker's pool, made by the connection's own
 * connector, and gives back when its scope ends. One phpredis client cannot serve two coroutines: the second one's
 * command would read the first one's reply.
 *
 * The client is borrowed before anything reads the property. Borrowing waits, for a connection to open or for another
 * coroutine to give one back, and while one coroutine waits inside __get(), PHP's guard against recursion makes the
 * same property of the same object undefined for every other one. So every method that reads it borrows first.
 *
 * @mixin \Illuminate\Redis\Connections\PhpRedisConnection
 */
trait BorrowsRedisClientFromPool
{
    protected function nitroInitialize(string $name, Scope $scope): mixed
    {
        if ($name !== 'client' || !is_callable($this->connector ?? null)) {
            return $this->nitroPristine($name);
        }

        $pool = Pools::get('redis.' . ($this->getName() ?? 'default'));
        $client = $pool->borrow(fn() => ($this->connector)());

        $scope->defer(function () use ($pool, $client): void {
            if ($this->client !== $client) {
                $pool->discard();

                return;
            }

            $pool->release($client);
        });

        return $client;
    }

    private function nitroBorrowClient(): void
    {
        $scope = Context::current();
        $id = spl_object_id($this);

        if ($scope !== null && !array_key_exists('client', $scope->state[$id] ?? [])) {
            $client = $this->nitroInitialize('client', $scope);
            $scope->state[$id]['client'] = $client;
        }
    }

    public function client()
    {
        $this->nitroBorrowClient();

        return parent::client();
    }

    public function command($method, array $parameters = [])
    {
        $this->nitroBorrowClient();

        return parent::command($method, $parameters);
    }

    public function scan(...$arguments)
    {
        $this->nitroBorrowClient();

        return parent::scan(...$arguments);
    }

    public function zscan(...$arguments)
    {
        $this->nitroBorrowClient();

        return parent::zscan(...$arguments);
    }

    public function hscan(...$arguments)
    {
        $this->nitroBorrowClient();

        return parent::hscan(...$arguments);
    }

    public function sscan(...$arguments)
    {
        $this->nitroBorrowClient();

        return parent::sscan(...$arguments);
    }

    public function subscribe(...$arguments)
    {
        $this->nitroBorrowClient();

        return parent::subscribe(...$arguments);
    }

    public function psubscribe(...$arguments)
    {
        $this->nitroBorrowClient();

        return parent::psubscribe(...$arguments);
    }

    public function flushdb(...$arguments)
    {
        $this->nitroBorrowClient();

        return parent::flushdb(...$arguments);
    }

    public function disconnect()
    {
        $this->nitroBorrowClient();

        parent::disconnect();
    }

    public function pack(array $values): array
    {
        $this->nitroBorrowClient();

        return parent::pack($values);
    }

    public function withoutSerializationOrCompression(callable $callback)
    {
        $this->nitroBorrowClient();

        return parent::withoutSerializationOrCompression($callback);
    }

    public function serialized(): bool
    {
        $this->nitroBorrowClient();

        return parent::serialized();
    }

    public function compressed(): bool
    {
        $this->nitroBorrowClient();

        return parent::compressed();
    }
}
