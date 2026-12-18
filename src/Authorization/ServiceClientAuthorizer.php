<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Authorization;

use Ak279642\LaravelInfrastructure\Contracts\ServiceClientStateProvider;
use Ak279642\LaravelInfrastructure\Services\InvalidServiceTokenException;
use Ak279642\LaravelInfrastructure\Services\ServiceTokenClaims;
use Ak279642\LaravelInfrastructure\Services\ServiceTokenIssuer;
use Throwable;

final class ServiceClientAuthorizer
{
    public function __construct(private readonly ?ServiceClientStateProvider $provider = null)
    {
    }

    public function validate(ServiceTokenClaims $claims): void
    {
        $state = $this->current($claims->clientId, $claims->audience, $claims->tokenId);

        if (
            $state === null
            || ! $state->allows($claims->clientId, $claims->audience, $claims->scopes)
            || $state->authorizationVersion !== $claims->authorizationVersion
        ) {
            throw new InvalidServiceTokenException;
        }
    }

    /** Core must authenticate the client independently BEFORE invoking this method. */
    public function issueForAuthenticatedClient(
        ServiceTokenIssuer $issuer,
        string $authenticatedClientId,
        string $audience,
        array $scopes,
        int $ttlSeconds = 300
    ): string
    {
        $state = $this->current($authenticatedClientId, $audience);
        if ($state === null || ! $state->allows($authenticatedClientId, $audience, $scopes)) {
            throw new InvalidServiceTokenException;
        }

        return $issuer->issue($authenticatedClientId, $audience, $scopes, $state->authorizationVersion, $ttlSeconds);
    }

    private function current(string $clientId, string $audience, ?string $tokenId = null): ?ServiceClientState
    {
        if ($this->provider === null) {
            throw new AuthorizationUnavailableException;
        }
        try {
            return $this->provider->current($clientId, $audience, $tokenId);
        } catch (Throwable $exception) {
            throw new AuthorizationUnavailableException($exception);
        }
    }
}
