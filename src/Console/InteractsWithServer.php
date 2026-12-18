<?php

declare(strict_types=1);

namespace Nitromethane\Console;

/**
 * The running server, found by its pid file.
 */
trait InteractsWithServer
{
    protected function pidFile(): string
    {
        return (string) config('nitro.pid_file', storage_path('logs/nitro-server.pid'));
    }

    protected function serverPid(): ?int
    {
        $file = $this->pidFile();
        if (!is_file($file)) {
            return null;
        }

        $pid = (int) trim((string) file_get_contents($file));

        return $pid > 0 && $this->isRunning($pid) ? $pid : null;
    }

    protected function isRunning(int $pid): bool
    {
        if (function_exists('posix_kill')) {
            return posix_kill($pid, 0);
        }

        return is_dir('/proc/' . $pid);
    }

    protected function signal(int $pid, int $signal): bool
    {
        if (function_exists('posix_kill')) {
            return posix_kill($pid, $signal);
        }

        exec(sprintf('kill -%d %d', $signal, $pid), result_code: $code);

        return $code === 0;
    }
}
