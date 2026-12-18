<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Authorization;

/** Core supplies effective grants after resolving roles and membership status. */
final readonly class WorkforceAccessState
{
    /** @param list<PermissionGrant> $grants */
    public function __construct(
        public string $staffId,
        public string $sessionId,
        public string $audience,
        public string $domain,
        public bool $active,
        public bool $sessionActive,
        public bool $membershipActive,
        public int $authorizationVersion,
        public array $grants,
    ) {}
}
