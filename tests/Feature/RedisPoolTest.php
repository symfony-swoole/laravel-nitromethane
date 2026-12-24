<?php

declare(strict_types=1);

namespace Nitromethane\Tests\Feature;

use Nitromethane\Coroutine\Co;
use Nitromethane\Pool\Pools;
use Nitromethane\Testing\ConcurrentRequests;
use PHPUnit\Framework\Attributes\TestWith;

final class RedisPoolTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        if (getenv('NITRO_TEST_REDIS') !== '1' || !extension_loaded('redis')) {
            self::markTestSkipped('Set NITRO_TEST_REDIS=1 with a Redis server at REDIS_HOST and phpredis loaded.');
        }

        parent::setUp();
    }

    public function test_concurrent_requests_read_their_own_replies(): void
    {
        $values = ['a', 'b', 'c', 'd', 'e', 'f'];
        $responses = $this->json(array_combine($values, array_map(
            static fn(string $value): string => sprintf('/redis/%s?key=%s&sleep=%.2f', $value, uniqid(), mt_rand(1, 8) / 100),
            $values,
        )));

        foreach ($responses as $value => $response) {
            self::assertSame(['read' => $value, 'pipelined' => $value], $response);
        }

        $pool = array_values(array_filter(Pools::stats(), static fn(array $pool): bool => $pool['name'] === 'redis.default'))[0] ?? null;
        self::assertNotNull($pool);
        self::assertSame(0, $pool['borrowed']);
        self::assertGreaterThan(1, $pool['open'], 'Concurrent requests used clients of their own.');
    }

    /**
     * @param string $using a method of the connection that reads its client
     */
    #[TestWith(['command'])]
    #[TestWith(['client'])]
    #[TestWith(['scan'])]
    #[TestWith(['serialized'])]
    public function test_coroutines_that_use_a_connection_first_at_the_same_moment_each_open_one(string $using): void
    {
        $connection = $this->requests->worker->app->make('redis')->connection();

        $clients = ConcurrentRequests::concurrently(array_fill(0, 8, static function () use ($connection, $using): int {
            match ($using) {
                'command' => $connection->get('nothing'),
                'client' => $connection->client(),
                'scan' => $connection->scan(null),
                'serialized' => $connection->serialized(),
            };
            Co::sleep(0.05);

            return spl_object_id($connection->client());
        }));

        self::assertCount(8, array_unique($clients));
    }
}
