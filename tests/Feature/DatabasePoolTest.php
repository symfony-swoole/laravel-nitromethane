<?php

declare(strict_types=1);

namespace Nitromethane\Tests\Feature;

use Nitromethane\Pool\Pools;

/**
 * Against a MySQL server (compose.yaml's): each coroutine queries on a connection of its own, borrowed from the
 * worker's pool, so that queries of concurrent requests run at the same time.
 */
final class DatabasePoolTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        if (getenv('NITRO_TEST_MYSQL') !== '1') {
            self::markTestSkipped('Set NITRO_TEST_MYSQL=1 with a MySQL server at DB_HOST (docker compose run --rm php).');
        }

        parent::setUp();
    }

    public function test_concurrent_requests_query_at_the_same_time_on_connections_of_their_own(): void
    {
        $started = microtime(true);
        $responses = $this->json(['/mysql/sleep?seconds=0.3', '/mysql/sleep?seconds=0.3', '/mysql/sleep?seconds=0.3']);
        $seconds = microtime(true) - $started;

        self::assertCount(3, array_unique(array_column($responses, 'connection')));
        self::assertLessThan(0.75, $seconds, 'Three 0.3 s queries took about as long as one.');
        self::assertSame(0, $this->pool()['borrowed'], 'Every connection went back to the pool.');
    }

    public function test_coroutines_of_one_request_query_on_connections_of_their_own(): void
    {
        [$response] = $this->json(['/mysql/concurrent']);

        self::assertCount(3, array_unique($response['connections']));
        self::assertLessThan(0.45, $response['seconds']);
    }

    public function test_a_connection_given_back_serves_the_next_request(): void
    {
        [$first] = $this->json(['/mysql/sleep?seconds=0']);
        [$second] = $this->json(['/mysql/sleep?seconds=0']);

        self::assertSame($first['connection'], $second['connection']);
        self::assertSame(1, $this->pool()['open']);
    }

    public function test_requests_wait_for_a_connection_when_the_pool_is_full(): void
    {
        $this->tearDown();
        $config = (array) require self::APP . '/config/nitro.php';
        $config['pools']['connections'] = ['database.mysql' => ['size' => 1, 'wait_timeout' => 5.0]];
        $this->boot($config);

        $started = microtime(true);
        $responses = $this->json(['/mysql/sleep?seconds=0.2', '/mysql/sleep?seconds=0.2']);

        self::assertCount(1, array_unique(array_column($responses, 'connection')));
        self::assertGreaterThan(0.38, microtime(true) - $started, 'The second request waited for the first one\'s connection.');
    }

    public function test_transactions_belong_to_their_request(): void
    {
        $responses = $this->json([
            '/db/transaction/a?connection=mysql&sleep=0.1',
            '/db/transaction/b?connection=mysql&sleep=0.02',
        ]);

        foreach ($responses as $response) {
            self::assertSame(['began' => 1, 'after_sleep' => 1, 'rolled_back' => 0], $response);
        }
    }

    /**
     * @return array{name: string, size: int, open: int, borrowed: int, idle: int}
     */
    private function pool(): array
    {
        foreach (Pools::stats() as $pool) {
            if ($pool['name'] === 'database.mysql.write') {
                return $pool;
            }
        }

        self::fail('No pool of the mysql connection.');
    }
}
