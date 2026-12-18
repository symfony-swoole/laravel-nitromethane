<?php

declare(strict_types=1);

namespace Nitromethane\Server;

use RuntimeException;

/**
 * What nitro:start hands the server process: where the application is, and config/nitro.php's values with the
 * command's options applied. Written to a JSON file, so that the server process loads nothing of the application
 * before its workers fork - a reload then loads every class of the application anew.
 */
final readonly class ServerState
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        public string $basePath,
        public string $autoload,
        public array $config,
    ) {}

    public static function read(string $file): self
    {
        $json = is_file($file) ? file_get_contents($file) : false;
        if ($json === false) {
            throw new RuntimeException(sprintf('The server state file "%s" cannot be read.', $file));
        }

        /** @var array{basePath: string, autoload: string, config: array<string, mixed>} $state */
        $state = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return new self($state['basePath'], $state['autoload'], $state['config']);
    }

    public function write(string $file): void
    {
        $directory = dirname($file);
        if (!is_dir($directory) && !mkdir($directory, 0o755, true) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('The directory "%s" cannot be made.', $directory));
        }

        file_put_contents($file, json_encode([
            'basePath' => $this->basePath,
            'autoload' => $this->autoload,
            'config' => $this->config,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->config;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }

            $value = $value[$segment];
        }

        return $value;
    }
}
