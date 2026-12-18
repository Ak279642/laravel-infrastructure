<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Authorization;

use Ak279642\LaravelInfrastructure\Contracts\WorkforceAccessStateProvider;
use Throwable;

final class WorkforceAuthorizer
{
    public function __construct(
        private readonly string $issuer,
        private readonly string $audience,
        private readonly ?WorkforceAccessStateProvider $provider = null,
    ) {}

    public function authenticated(WorkforcePrincipal $principal, ?int $now = null): bool
    {
        return $this->issuer !== '' && $this->audience !== ''
            && $principal->issuer === $this->issuer && $principal->audience === $this->audience
            && $principal->principalType === 'workforce' && $principal->staffId !== ''
            && $principal->sessionId !== '' && $principal->expiresAt > ($now ?? time())
            && $principal->authorizationVersion >= 0;
    }

    /** Null resource is allowed only by an explicit domain-wide grant. */
    public function allows(
        WorkforcePrincipal $principal,
        string $domain,
        string $permission,
        ?ResourceContext $resource = null,
        ?int $now = null
    ): bool
    {
        $now ??= time();
        if (
            ! $this->authenticated($principal, $now)
            || trim($domain) === ''
            || trim($permission) === ''
            || ($resource !== null && ($resource->domain !== $domain || $resource->resourceType === '' || $resource->resourceId === ''))
        ) {
            return false;
        }
        if ($this->provider === null) {
            throw new AuthorizationUnavailableException;
        }
        try {
            $state = $this->provider->current($principal, $domain);
        } catch (Throwable $exception) {
            throw new AuthorizationUnavailableException($exception);
        }
        if (
            $state === null
            || ! $state->active
            || ! $state->sessionActive
            || ! $state->membershipActive
            || $state->staffId !== $principal->staffId
            || $state->sessionId !== $principal->sessionId
            || $state->audience !== $principal->audience
            || $state->domain !== $domain
            || $state->authorizationVersion !== $principal->authorizationVersion
        ) {
            return false;
        }
        foreach ($state->grants as $grant) {
            if ($grant instanceof PermissionGrant && $grant->allows($permission, $principal, $resource, $now)) {
                return true;
            }
        }

        return false;
    }
}
