<?php

declare(strict_types=1);

namespace Nitromethane\Tests\Feature;

use Illuminate\Http\Request;

/**
 * The integrations of the packages installed keep each request's state apart.
 */
final class IntegrationsTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        \PHPUnit\Framework\TestCase::setUp();
        $this->boot([
            'state' => ['warm' => [\Inertia\ResponseFactory::class]],
        ]);
    }

    public function test_inertia_shares_each_requests_own_props(): void
    {
        $responses = $this->requests->run([
            'alice' => self::inertia('/inertia/alice?sleep=0.1'),
            'bob' => self::inertia('/inertia/bob?sleep=0.02'),
        ]);

        foreach ($responses as $name => $response) {
            $page = json_decode((string) $response->getContent(), true);
            self::assertSame($name, $page['props']['user'] ?? null, (string) $response->getContent());
            self::assertSame('flash for ' . $name, $page['props']['flash']);
            self::assertSame($name, $page['props']['name']);
        }
    }

    public function test_the_permission_team_is_each_requests_own(): void
    {
        $responses = $this->json(['1' => '/permission/1?sleep=0.1', '2' => '/permission/2?sleep=0.02']);

        self::assertSame(['team' => 1, 'registrar' => 1], $responses['1']);
        self::assertSame(['team' => 2, 'registrar' => 2], $responses['2']);
    }

    public function test_socialite_drivers_are_each_requests_own(): void
    {
        $responses = $this->json(['read' => '/socialite/read?sleep=0.1', 'write' => '/socialite/write?sleep=0.02']);

        self::assertSame(['user:email', 'read'], $responses['read']['scopes']);
        self::assertSame(['user:email', 'write'], $responses['write']['scopes']);
    }

    public function test_livewire_requests_take_turns_and_render_their_own_components(): void
    {
        $started = microtime(true);
        $responses = $this->requests->run(['alice' => '/livewire/alice?sleep=0.1', 'bob' => '/livewire/bob?sleep=0.1']);

        foreach ($responses as $name => $response) {
            self::assertStringContainsString("Hello {$name}", (string) $response->getContent(), self::errorOf((string) $response->getContent()));
        }

        self::assertGreaterThan(0.19, microtime(true) - $started, 'One Livewire request at a time per worker.');
    }

    public function test_each_request_reports_to_a_sentry_hub_of_its_own(): void
    {
        $responses = $this->json(['1' => '/sentry/1?sleep=0.1', '2' => '/sentry/2?sleep=0.02']);

        self::assertSame(['user' => '1'], $responses['1']);
        self::assertSame(['user' => '2'], $responses['2']);
    }

    private static function inertia(string $uri): Request
    {
        return Request::create($uri, 'GET', [], [], [], ['HTTP_X_INERTIA' => 'true', 'HTTP_ACCEPT' => 'application/json']);
    }
}
