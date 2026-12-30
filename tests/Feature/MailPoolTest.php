<?php

declare(strict_types=1);

namespace Nitromethane\Tests\Feature;

use Closure;
use Nitromethane\Pool\Pools;
use Nitromethane\Testing\ConcurrentRequests;
use Nitromethane\Tests\Fixtures\FakeSmtpServer;
use Symfony\Component\Mailer\Exception\TransportException;

final class MailPoolTest extends FeatureTestCase
{
    public function test_requests_reuse_the_workers_smtp_connections(): void
    {
        $server = $this->smtp(function (FakeSmtpServer $server): void {
            for ($round = 0; $round < 3; $round++) {
                ConcurrentRequests::concurrently(array_fill(0, 4, fn() => $this->send('someone@example.com')));
            }
        });

        self::assertSame(12, $server->delivered);
        self::assertSame(4, $server->connections, 'One connection for each send that ran at once, kept after.');
        self::assertSame(0, array_sum(array_column(Pools::stats(), 'borrowed')));
    }

    public function test_a_transport_held_between_requests_is_safe_to_share(): void
    {
        $server = $this->smtp(function (): void {
            $transport = $this->requests->worker->app->make('mail.manager')->mailer('smtp')->getSymfonyTransport();

            ConcurrentRequests::concurrently(array_fill(0, 4, static function () use ($transport): void {
                $transport->send((new \Symfony\Component\Mime\Email())
                    ->from('app@example.com')->to('someone@example.com')->text('hello'));
            }));
        });

        self::assertSame(4, $server->delivered);
        self::assertSame(4, $server->connections);
    }

    public function test_a_mailer_configured_otherwise_never_gets_the_others_connection(): void
    {
        $server = $this->smtp(function (): void {
            ConcurrentRequests::concurrently([fn() => $this->send('someone@example.com', 'tenant-a')]);
            ConcurrentRequests::concurrently([fn() => $this->send('someone@example.com', 'tenant-b')]);
        });

        self::assertSame(2, $server->connections);
    }

    public function test_a_connection_that_failed_to_send_is_not_used_again(): void
    {
        $server = $this->smtp(function (): void {
            ConcurrentRequests::concurrently([function (): void {
                try {
                    $this->send('refused@example.com');
                    self::fail('The server refuses this address.');
                } catch (TransportException) {
                }
            }]);
            ConcurrentRequests::concurrently([fn() => $this->send('someone@example.com')]);
        });

        self::assertSame(2, $server->connections);
        self::assertSame(1, $server->delivered);
    }

    private function send(string $to, string $username = ''): void
    {
        $app = $this->requests->worker->app;
        if ($username !== '') {
            $app['config']->set('mail.mailers.smtp.username', $username);
            $app['mail.manager']->purge('smtp');
        }

        $app['mail.manager']->mailer('smtp')->raw('hello', static function ($message) use ($to): void {
            $message->from('app@example.com')->to($to);
        });
    }

    /**
     * @param Closure(FakeSmtpServer): void $test
     */
    private function smtp(Closure $test): FakeSmtpServer
    {
        $server = new FakeSmtpServer();
        $this->requests->worker->app['config']->set(
            'mail.mailers.smtp',
            ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => $server->port(), 'auto_tls' => false],
        );

        $server->serve(static fn() => $test($server));

        return $server;
    }
}
