<?php

declare(strict_types=1);

namespace Nitromethane\Tests\Feature;

use Nitromethane\Pool\Pools;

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
}
