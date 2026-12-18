<?php

declare(strict_types=1);

namespace Nitromethane\Laravel;

use Illuminate\Log\Logger;
use Nitromethane\State\CoroutineLocal;
use Nitromethane\State\CoroutineLocalObject;

/**
 * The log manager's, so that Log::withContext() adds to the current request's log records only.
 *
 * A channel's logger is made once and kept for every request; its context is coroutine-local.
 *
 * @mixin \Illuminate\Log\LogManager
 */
trait KeepsLogContextPerRequest
{
    protected function get($name, ?array $config = null)
    {
        $logger = parent::get($name, $config);

        if ($logger instanceof Logger && !$logger instanceof CoroutineLocalObject) {
            $logger = CoroutineLocal::upgrade($logger, ['context']);

            if (($this->channels[$name] ?? null) !== null) {
                $this->channels[$name] = $logger;
            }
        }

        return $logger;
    }
}
