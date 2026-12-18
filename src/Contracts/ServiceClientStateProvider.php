<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Contracts;

use Ak279642\LaravelInfrastructure\Authorization\ServiceClientState;

interface ServiceClientStateProvider
{
    /**
     * Obtain fresh authoritative state (including token revocation when a JTI is supplied).
     * Return null for an unknown client/audience; throw on infrastructure failure.
     * Do not serve stale positive authorization state.
     */
    public function current(string $clientId, string $audience, ?string $tokenId = null): ?ServiceClientState;
}
