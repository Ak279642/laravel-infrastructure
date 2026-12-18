<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Authorization;

/** One effective role permission with one explicit domain-bound scope. */
final readonly class PermissionGrant
{
    public function __construct(
        public string $permission,
        public string $scopeType,
        public ?string $scopeId = null,
        public ?string $resourceType = null,
        public ?int $startsAt = null,
        public ?int $endsAt = null,
    ) {}

    public function allows(string $permission, WorkforcePrincipal $principal, ?ResourceContext $resource, int $now): bool
    {
        if (
            $permission === ''
            || $this->permission !== $permission
            || ($this->startsAt !== null && $now < $this->startsAt)
            || ($this->endsAt !== null && $now >= $this->endsAt)
        ) {
            return false;
        }
        if ($this->scopeType === 'domain') {
            return $this->scopeId === null && $this->resourceType === null;
        }
        if ($resource === null || $resource->resourceId === '' || $resource->resourceType === '') {
            return false;
        }
        if ($this->scopeType === 'self') {
            return $this->scopeId === null && $this->resourceType === null
                && $resource->ownerStaffId === $principal->staffId;
        }
        if ($this->scopeId === null || $this->scopeId === '') {
            return false;
        }

        return match ($this->scopeType) {
            'team' => $this->resourceType === null && in_array($this->scopeId, $resource->teamIds, true),
            'store' => $this->resourceType === null && $this->scopeId === $resource->storeId,
            'city' => $this->resourceType === null && $this->scopeId === $resource->cityId,
            'resource' => $this->resourceType === $resource->resourceType && $this->scopeId === $resource->resourceId,
            default => false,
        };
    }
}
