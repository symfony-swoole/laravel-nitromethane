<?php

declare(strict_types=1);

namespace Nitromethane\Coroutine;

use RuntimeException;
use Swoole\Coroutine;

/**
 * The extension running the coroutines: OpenSwoole or Swoole.
 *
 * Both expose the Swoole\ class names (OpenSwoole keeps them as aliases of its OpenSwoole\ classes), so most of the
 * package uses those. This is where the two differ.
 */
enum Engine: string
{
    case OpenSwoole = 'openswoole';
    case Swoole = 'swoole';

    public static function detect(): ?self
    {
        return match (true) {
            extension_loaded('openswoole') => self::OpenSwoole,
            extension_loaded('swoole') => self::Swoole,
            default => null,
        };
    }

    public static function require(): self
    {
        return self::detect() ?? throw new RuntimeException(
            'Nitromethane needs the OpenSwoole (^26.11.1) or the Swoole (^6.3.0) extension.',
        );
    }

    public function version(): string
    {
        return (string) phpversion($this->value);
    }

    public function label(): string
    {
        return match ($this) {
            self::OpenSwoole => 'OpenSwoole',
            self::Swoole => 'Swoole',
        };
    }

    /**
     * Runs the callback in a coroutine scheduler and returns once every coroutine it started has ended.
     */
    public function run(callable $callback): void
    {
        if (Coroutine::getCid() > 0) {
            $callback();

            return;
        }

        if ($this === self::OpenSwoole) {
            Coroutine::run($callback);

            return;
        }

        \Swoole\Coroutine\run($callback);
    }

    /**
     * Waits in the running coroutine: OpenSwoole's sleep() takes whole seconds, its usleep() microseconds. No wait
     * at all still yields once - for at least a millisecond on Swoole, which refuses a shorter timer with a warning.
     */
    public function sleep(float $seconds): void
    {
        if ($this === self::OpenSwoole) {
            Coroutine::usleep(max(1, (int) round($seconds * 1_000_000)));

            return;
        }

        Coroutine::sleep(max(0.001, $seconds));
    }

    /**
     * The runtime hooks that make blocking PHP functions - sockets, streams, sleep, curl, PDO - yield to other
     * coroutines.
     */
    public function allHooks(): int
    {
        return \SWOOLE_HOOK_ALL;
    }

    public function enableHooks(int $flags): void
    {
        \Swoole\Runtime::enableCoroutine($flags);
    }
}
