<?php

declare(strict_types=1);

namespace Nitromethane\Server;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Finds changed files by polling their modification times: no inotify needed, so it works on macOS and in Docker.
 *
 * A path is a file, a directory (everything under it) or a directory with a pattern ("resources/** /*.php" is every
 * PHP file under resources).
 */
final class FileWatcher
{
    /**
     * @var array<string, int>
     */
    private array $times;

    /**
     * @param list<string> $paths relative to the base path
     */
    public function __construct(private readonly string $basePath, private readonly array $paths)
    {
        $this->times = $this->scan();
    }

    /**
     * @return list<string> the files changed, added or removed since the last look
     */
    public function changed(): array
    {
        $now = $this->scan();
        $changed = [];

        foreach ($now as $file => $time) {
            if (($this->times[$file] ?? null) !== $time) {
                $changed[] = $file;
            }
        }

        foreach (array_keys(array_diff_key($this->times, $now)) as $file) {
            $changed[] = $file;
        }

        $this->times = $now;

        return $changed;
    }

    /**
     * @return array<string, int>
     */
    private function scan(): array
    {
        $times = [];

        foreach ($this->paths as $path) {
            [$directory, $pattern] = str_contains($path, '*')
                ? [rtrim(strstr($path, '*', true) ?: '', '/'), basename($path)]
                : [$path, null];

            $absolute = $this->basePath . '/' . ltrim($directory, '/');
            if (is_file($absolute)) {
                $times[$absolute] = (int) filemtime($absolute);

                continue;
            }

            if (!is_dir($absolute)) {
                continue;
            }

            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($absolute, FilesystemIterator::SKIP_DOTS),
            );

            foreach ($files as $file) {
                if (!$file->isFile() || ($pattern !== null && !fnmatch($pattern, $file->getFilename()))) {
                    continue;
                }

                $times[$file->getPathname()] = $file->getMTime();
            }
        }

        return $times;
    }
}
