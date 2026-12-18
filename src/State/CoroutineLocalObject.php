<?php

declare(strict_types=1);

namespace Nitromethane\State;

/**
 * An object some of whose properties are coroutine-local (CoroutineLocalState).
 */
interface CoroutineLocalObject
{
    /**
     * @return array<string, mixed>
     */
    public function nitroBaseState(): array;

    public function nitroIsCoroutineLocal(string $name): bool;

    /**
     * Takes the current base values of the isolated properties as what every scope starts them from.
     */
    public function nitroSeal(): void;
}
