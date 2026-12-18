<?php

declare(strict_types=1);

namespace Nitromethane\Integrations\Passport;

use Laravel\Passport\ClientRepository;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\ResourceServer;
use Nitromethane\Integrations\BaseIntegration;

/**
 * laravel/passport: the client repository memoises the clients it finds (once()); shared by every request, a revoked
 * client would stay valid until the worker is replaced. It and the authorization server are each request's own; the
 * resource server, which only reads the public key, is shared, so that the key is parsed once per worker.
 */
final class PassportIntegration extends BaseIntegration
{
    public function applies(): bool
    {
        return class_exists(ClientRepository::class);
    }

    public function flushed(): array
    {
        return [ClientRepository::class, AuthorizationServer::class];
    }

    public function warmed(): array
    {
        return [ResourceServer::class];
    }
}
