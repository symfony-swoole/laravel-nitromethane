<?php

declare(strict_types=1);

namespace Nitromethane\Tests\Feature;

use Nitromethane\Coroutine\Co;
use Nitromethane\Pool\Pools;
use Nitromethane\Testing\ConcurrentRequests;

final class DiskPoolTest extends FeatureTestCase
{
    private int $built = 0;

    protected function setUp(): void
    {
        $this->boot(['pools' => ['disk_drivers' => ['probe']]]);

        $app = $this->requests->worker->app;
        $app['config']->set('filesystems.disks.remote', ['driver' => 'probe', 'bucket' => 'shared']);
        // Laravel binds the creator to the manager: the count is the test's, by reference
        $built = &$this->built;
        $app['filesystem']->extend('probe', static function () use (&$built): object {
            $built++;

            return new \stdClass();
        });
    }

    public function test_requests_reuse_disks_but_never_at_the_same_time(): void
    {
        $use = function (): array {
            $first = $this->requests->worker->app['filesystem']->disk('remote');
            Co::sleep(0.05);

            return [spl_object_id($first), spl_object_id($this->requests->worker->app['filesystem']->disk('remote'))];
        };

        for ($round = 0; $round < 3; $round++) {
            $seen = ConcurrentRequests::concurrently(array_fill(0, 4, $use));

            foreach ($seen as [$first, $second]) {
                self::assertSame($first, $second, 'A request keeps the disk it borrowed.');
            }
            self::assertCount(4, array_unique(array_column($seen, 0)));
        }

        self::assertSame(4, $this->built);
        self::assertSame(0, array_sum(array_column(Pools::stats(), 'borrowed')));
    }

    public function test_a_disk_configured_otherwise_is_not_handed_over(): void
    {
        foreach (['tenant-a', 'tenant-b'] as $bucket) {
            ConcurrentRequests::concurrently([function () use ($bucket): void {
                $app = $this->requests->worker->app;
                $app['config']->set('filesystems.disks.remote.bucket', $bucket);
                $app['filesystem']->disk('remote');
            }]);
        }

        self::assertSame(2, $this->built);
    }
}
