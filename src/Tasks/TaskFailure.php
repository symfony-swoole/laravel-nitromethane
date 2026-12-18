<?php

declare(strict_types=1);

namespace Nitromethane\Tasks;

final readonly class TaskFailure
{
    public function __construct(
        public string $class,
        public string $message,
        public string $trace,
    ) {}
}
