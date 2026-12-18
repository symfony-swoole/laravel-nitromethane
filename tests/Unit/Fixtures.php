<?php

declare(strict_types=1);

namespace Nitromethane\Tests\Unit;

class Counter
{
    public int $sum = 0;

    protected array $items = [];

    protected ?string $name = null;

    /** @var \Closure */
    protected $reader;

    protected array $shared = [];

    public function __construct()
    {
        $this->reader = fn () => $this->items;
        $this->shared['self'] = $this;
    }

    public function push(string $item): void
    {
        $this->items[] = $item;
    }

    public function pop(): ?string
    {
        return array_pop($this->items);
    }

    public function items(): array
    {
        return ($this->reader)();
    }

    public function reset(): void
    {
        $this->items = [];
    }

    public function name(?string $name = null): ?string
    {
        if ($name !== null) {
            $this->name = $name;
        }

        return $this->name;
    }

    public function hasName(): bool
    {
        return isset($this->name);
    }

    public function forgetName(): void
    {
        unset($this->name);
    }

    public function self(): self
    {
        return $this->shared['self'];
    }
}
