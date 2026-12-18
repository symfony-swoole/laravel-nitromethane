<?php

declare(strict_types=1);

namespace Nitromethane\Laravel;

use Nitromethane\Coroutine\Mutex;

/**
 * Blade's compiler, compiling one view at a time per worker.
 *
 * The compiler keeps what it is compiling in its own properties (raw blocks, the footer, the last section), and
 * compiling reads and writes files - where a coroutine waits and another may start compiling. Compiled views are
 * cached, so this only ever waits on the first requests after a deploy (or never, after php artisan view:cache).
 *
 * @mixin \Illuminate\View\Compilers\BladeCompiler
 */
trait CompilesOneViewAtATime
{
    public function compile($path = null)
    {
        Mutex::named('nitromethane.blade')->run(fn() => parent::compile($path));
    }
}
