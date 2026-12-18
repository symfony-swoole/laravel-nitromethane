<?php

declare(strict_types=1);

namespace Nitromethane\Integrations;

use Nitromethane\Foundation\Application;

/**
 * What a package needs to serve concurrent requests from one worker. Nitromethane ships integrations for the most
 * used packages (Integrations::defaults()); an application adds its own in config/nitro.php (integrations).
 *
 * Each integration only applies when its package is installed.
 */
interface Integration
{
    /**
     * Whether the package is installed.
     */
    public function applies(): bool;

    /**
     * Shared services whose listed properties hold one request's state, as in CoroutineState::services().
     *
     * @return array<string, array{
     *     properties?: list<string>,
     *     isolated?: list<string>,
     *     reset?: array<string, mixed>,
     *     traits?: list<trait-string>,
     * }>
     */
    public function services(): array;

    /**
     * Services the worker may resolve while booting that belong to a single request.
     *
     * @return list<string>
     */
    public function flushed(): array;

    /**
     * Services to resolve while booting, shared by every request.
     *
     * @return list<string>
     */
    public function warmed(): array;

    /**
     * "Class::property" the leak detector leaves alone: state the package shares by design.
     *
     * @return list<string>
     */
    public function sharedByDesign(): array;

    /**
     * Runs before the application's kernel bootstraps it: register extenders, rebind services.
     */
    public function install(Application $app): void;

    /**
     * Runs once the application has booted, before it is sealed.
     */
    public function booted(Application $app): void;
}
