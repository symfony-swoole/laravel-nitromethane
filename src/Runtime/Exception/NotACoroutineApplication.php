<?php

declare(strict_types=1);

namespace Nitromethane\Runtime\Exception;

use LogicException;
use Nitromethane\Foundation\Application;

final class NotACoroutineApplication extends LogicException
{
    public static function given(object $app): self
    {
        return new self(sprintf(
            "bootstrap/app.php made a %s. Nitromethane serves many requests at once from one container, which needs\n"
            . "%s: in bootstrap/app.php, use it in place of Illuminate\\Foundation\\Application\n"
            . '(php artisan nitro:install does that), or extend it from your own application class.',
            $app::class,
            Application::class,
        ));
    }
}
