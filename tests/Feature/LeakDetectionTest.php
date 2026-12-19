<?php

declare(strict_types=1);

namespace Nitromethane\Tests\Feature;

use App\Services\LeakyCounter;
use Illuminate\Support\Facades\Facade;
use Nitromethane\Coroutine\Context;
use Nitromethane\LeakDetection\LeakDetector;
use Nitromethane\Testing\ConcurrentRequests;
use ReflectionProperty;

final class LeakDetectionTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        \PHPUnit\Framework\TestCase::setUp();
        LeakyCounter::$requests = 0;
        $this->boot([
            'leak_detection' => ['enabled' => true, 'namespaces' => ['App\\']],
            // shared by every request, as a singleton warmed at boot is
            'state' => ['warm' => [LeakyCounter::class]],
        ]);
    }

    public function test_a_warmed_singleton_that_keeps_request_state_is_reported(): void
    {
        $this->json(['x' => '/leak/x?sleep=0.05', 'y' => '/leak/y?sleep=0.01']);

        $leaks = array_column($this->detector()->leaks(), 'property');

        self::assertContains(LeakyCounter::class . '::count', $leaks);
        self::assertContains(LeakyCounter::class . '::lastUser', $leaks);
        self::assertContains(LeakyCounter::class . '::$requests', $leaks);
    }

    public function test_a_request_that_binds_a_service_while_serving_is_reported(): void
    {
        $this->requests->run(['/binds-at-runtime']);

        self::assertContains('app::bindings', array_column($this->detector()->leaks(), 'property'));
    }

    public function test_requests_that_keep_their_state_to_themselves_report_nothing(): void
    {
        $this->json(['a' => '/echo/a?q=a', 'b' => '/echo/b?q=b']);
        $this->json(['de' => '/locale/de', 'fr' => '/locale/fr']);
        $this->requests->run(['a' => '/view/a', 'b' => '/view/b']);
        $this->json([1 => self::request('/user', ['X-User' => '1']), 2 => self::request('/user', ['X-User' => '2'])]);

        self::assertSame([], $this->detector()->leaks());
    }

    private function detector(): LeakDetector
    {
        $property = new ReflectionProperty($this->requests->worker, 'leakDetector');
        $detector = $property->getValue($this->requests->worker);
        self::assertInstanceOf(LeakDetector::class, $detector);

        return $detector;
    }
}
