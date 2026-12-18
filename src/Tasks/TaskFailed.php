<?php

declare(strict_types=1);

namespace Nitromethane\Tasks;

use RuntimeException;

final class TaskFailed extends RuntimeException
{
    public static function from(TaskFailure $failure): self
    {
        return new self(sprintf("A task failed in a task worker: %s: %s\n%s", $failure->class, $failure->message, $failure->trace));
    }

    public static function timedOut(float $seconds): self
    {
        return new self(sprintf('A task did not finish within %.3f seconds.', $seconds));
    }
}
