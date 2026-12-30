<?php

declare(strict_types=1);

namespace Nitromethane\Mail;

use Illuminate\Support\Arr;
use Nitromethane\Pool\SharedClients;

/**
 * The mail manager's, so that connections to a mail server or a mail API are kept by the worker rather than opened
 * by every request that sends. Each request still gets a mailer of its own.
 *
 * @mixin \Illuminate\Mail\MailManager
 */
trait PoolsMailTransports
{
    public function createSymfonyTransport(array $config)
    {
        $transport = (string) ($config['transport'] ?? $this->app['config']['mail.driver']);

        if (!SharedClients::poolsMail($transport) || isset($this->customCreators[$transport])) {
            return parent::createSymfonyTransport($config);
        }

        $name = (string) ($config['name'] ?? $transport);
        // the API transports are built from config/services.php as well
        $service = str_starts_with($transport, 'ses') ? 'ses' : $transport;

        return new PooledTransport(
            $name,
            fn(): ?string => SharedClients::poolName('mail', $name, [
                Arr::except($config, ['name', 'from', 'reply_to', 'to', 'return_path']),
                $this->app['config']->get('services.' . $service),
            ]),
            fn() => parent::createSymfonyTransport($config),
        );
    }
}
