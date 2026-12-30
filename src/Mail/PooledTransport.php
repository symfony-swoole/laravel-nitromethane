<?php

declare(strict_types=1);

namespace Nitromethane\Mail;

use Closure;
use Nitromethane\Pool\Pools;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Throwable;

/**
 * A mail transport that sends each message through one of the worker's pooled transports, borrowed for as long as
 * the sending takes. It holds no connection itself, so it can be kept and shared like any other object.
 */
final class PooledTransport implements TransportInterface
{
    /**
     * @param Closure(): ?string $pool the pool for the configuration as it is now, or null for none
     * @param Closure(): TransportInterface $connect makes a transport of that configuration
     */
    public function __construct(
        private readonly string $name,
        private readonly Closure $pool,
        private readonly Closure $connect,
    ) {}

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $name = ($this->pool)();
        if ($name === null) {
            return ($this->connect)()->send($message, $envelope);
        }

        // a mail server takes a while: waiting for a turn is better than failing
        $pool = Pools::get($name, ['wait_timeout' => 30.0]);
        $transport = $pool->borrow($this->connect);

        try {
            $sent = $transport->send($message, $envelope);
        } catch (Throwable $exception) {
            // the connection may be left in the middle of the message
            $pool->discard();

            throw $exception;
        }

        $pool->release($transport);

        return $sent;
    }

    public function __toString(): string
    {
        return 'pooled ' . $this->name;
    }
}
