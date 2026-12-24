<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use RuntimeException;
use Throwable;

/**
 * Writes state every job shares a service for, waits, and records what it reads afterwards.
 */
final class Probe implements ShouldQueue
{
    use Queueable;

    private static int $running = 0;

    public function __construct(
        public readonly string $run,
        public readonly int $number,
        public readonly string $does = 'wait',
        public readonly float $seconds = 0.2,
    ) {}

    public function handle(): void
    {
        $overlap = ++self::$running;

        try {
            Context::add('number', $this->number);
            App::setLocale('l' . $this->number);
            $connection = DB::connection('mysql')->scalar('select connection_id()');

            match ($this->does) {
                'compute' => $this->compute(),
                'query' => DB::connection('mysql')->select('select sleep(?)', [$this->seconds]),
                default => usleep((int) ($this->seconds * 1_000_000)),
            };

            if ($this->does === 'fail') {
                throw new RuntimeException('Job ' . $this->number . ' fails.');
            }

            if ($this->does === 'dispatch') {
                self::dispatch($this->run, $this->number + 100);
            }

            Redis::rpush($this->run, json_encode([
                'number' => $this->number,
                'context' => Context::get('number'),
                'locale' => App::getLocale(),
                'same connection' => $connection === DB::connection('mysql')->scalar('select connection_id()'),
                'overlap' => max($overlap, self::$running),
                'attempt' => $this->job?->attempts(),
            ]));
        } finally {
            self::$running--;
        }
    }

    public function failed(?Throwable $exception): void
    {
        Redis::rpush($this->run . ':failed', json_encode(['number' => $this->number, 'message' => $exception?->getMessage()]));
    }

    private function compute(): void
    {
        for ($until = microtime(true) + $this->seconds; microtime(true) < $until;) {
            md5('nothing yields here');
        }
    }
}
