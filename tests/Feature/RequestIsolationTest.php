<?php

declare(strict_types=1);

namespace Nitromethane\Tests\Feature;

use App\Services\LeakyCounter;

/**
 * Requests served at the same time by one worker never see each other's state: each one writes, waits while the
 * others run, and reads back its own.
 */
final class RequestIsolationTest extends FeatureTestCase
{
    public function test_the_request_route_parameters_and_facades_are_each_requests_own(): void
    {
        $responses = $this->json([
            'a' => '/echo/a?q=a&sleep=0.15',
            'b' => '/echo/b?q=b&sleep=0.05',
            'c' => '/echo/c?q=c&sleep=0.1',
        ]);

        foreach ($responses as $value => $response) {
            self::assertSame(
                ['route' => $value, 'query' => $value, 'facade' => $value, 'current_route' => $value, 'locale' => 'en'],
                $response['after'],
            );
        }
    }

    public function test_the_locale_and_runtime_configuration_are_each_requests_own(): void
    {
        $responses = $this->json(['de' => '/locale/de?sleep=0.1', 'fr' => '/locale/fr?sleep=0.05', 'sk' => '/locale/sk']);

        foreach ($responses as $locale => $response) {
            self::assertSame(['locale' => $locale, 'marker' => $locale, 'translator' => $locale], $response);
        }

        $app = $this->requests->worker->app;
        self::assertSame('en', $app->getLocale(), 'The worker\'s own locale is untouched.');
        self::assertNull($app['config']->get('app.request_marker'), 'The worker\'s own configuration is untouched.');
    }

    public function test_the_signed_in_user_is_each_requests_own(): void
    {
        $responses = $this->json([
            1 => self::request('/user?sleep=0.15', ['X-User' => '1']),
            2 => self::request('/user?sleep=0.05', ['X-User' => '2']),
            3 => self::request('/user?sleep=0.1', ['X-User' => '3']),
        ]);

        foreach ($responses as $id => $response) {
            self::assertSame(['before' => $id, 'id' => $id, 'user' => $id, 'facade' => $id], $response);
        }
    }

    public function test_a_view_renders_its_own_sections_stacks_and_shared_data(): void
    {
        $responses = $this->requests->run(['a' => '/view/a?sleep=0.1', 'b' => '/view/b?sleep=0.02', 'c' => '/view/c?sleep=0.05']);

        foreach ($responses as $name => $response) {
            $html = (string) $response->getContent();
            $others = array_diff(['a', 'b', 'c'], [$name]);

            self::assertStringContainsString("<title>page {$name}</title>", $html);
            self::assertStringContainsString("content {$name} shared {$name}", $html);
            self::assertStringContainsString("script {$name}", $html);
            foreach ($others as $other) {
                self::assertStringNotContainsString("script {$other}", $html);
                self::assertStringNotContainsString("content {$other}", $html);
            }
        }
    }

    public function test_queued_cookies_belong_to_their_request(): void
    {
        $responses = $this->requests->run(['vanilla' => '/cookie/vanilla?sleep=0.1', 'mint' => '/cookie/mint?sleep=0.02']);

        foreach ($responses as $flavour => $response) {
            $cookies = array_filter($response->headers->getCookies(), static fn($cookie) => $cookie->getName() === 'flavour');
            self::assertCount(1, $cookies, $flavour);
        }
    }

    public function test_url_defaults_belong_to_their_request(): void
    {
        $responses = $this->json(['en' => '/url-defaults/en?sleep=0.1', 'de' => '/url-defaults/de?sleep=0.02']);

        self::assertSame('http://localhost/en/localized', $responses['en']['url']);
        self::assertSame('http://localhost/de/localized', $responses['de']['url']);
        self::assertSame('http://localhost/url-defaults/en', $responses['en']['current']);
        self::assertSame('http://localhost/url-defaults/de', $responses['de']['current']);
    }

    public function test_log_context_belongs_to_its_request(): void
    {
        $responses = $this->json(['a' => '/log-context/a?sleep=0.1', 'b' => '/log-context/b?sleep=0.02']);

        self::assertSame(['value' => 'a'], $responses['a']['context']);
        self::assertSame(['value' => 'b'], $responses['b']['context']);
    }

    public function test_the_csp_nonce_belongs_to_its_request(): void
    {
        $responses = $this->json(['a' => '/vite-nonce/a?sleep=0.1', 'b' => '/vite-nonce/b?sleep=0.02']);

        self::assertSame('a', $responses['a']['nonce']);
        self::assertSame('b', $responses['b']['nonce']);
    }

    public function test_database_transactions_belong_to_their_coroutine(): void
    {
        $database = sys_get_temp_dir() . '/nitro-' . getmypid() . '.sqlite';
        touch($database);
        $this->requests->worker->app['config']->set('database.connections.sqlite.database', $database);

        try {
            $responses = $this->json([
                'a' => '/db/transaction/a?connection=sqlite&sleep=0.1',
                'b' => '/db/transaction/b?connection=sqlite&sleep=0.02',
            ]);
        } finally {
            @unlink($database);
        }

        foreach ($responses as $response) {
            self::assertSame(['began' => 1, 'after_sleep' => 1, 'rolled_back' => 0], $response);
        }
    }

    public function test_coroutines_a_request_starts_see_the_request_and_run_at_the_same_time(): void
    {
        $responses = $this->json([
            'a' => self::request('/concurrent?q=a', ['X-User' => '7']),
            'b' => self::request('/concurrent?q=b', ['X-User' => '8']),
        ]);

        self::assertSame('a', $responses['a']['query']);
        self::assertSame(7, $responses['a']['user']);
        self::assertSame(['a', 7], $responses['a']['concurrency']);
        self::assertSame('b', $responses['b']['query']);
        self::assertSame(8, $responses['b']['user']);
        self::assertSame(['b', 8], $responses['b']['concurrency']);
        self::assertLessThan(0.19, $responses['a']['seconds'], 'Two 0.1 s waits took as long as one.');
    }

    public function test_a_singleton_resolved_by_a_request_is_that_requests_own(): void
    {
        $responses = $this->json(['x' => '/leak/x?sleep=0.1', 'y' => '/leak/y?sleep=0.02']);

        // never warmed: each request resolved its own, so neither saw the other's write
        self::assertSame('x', $responses['x']['user']);
        self::assertSame('y', $responses['y']['user']);
        self::assertFalse($this->requests->worker->app->isSharedInstance(LeakyCounter::class, null));
    }
}
