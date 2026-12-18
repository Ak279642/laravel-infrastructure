<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Authorization;

/** Created only by a trusted host authentication adapter, never from raw request input. */
final readonly class WorkforcePrincipal
{
    public function __construct(
        public string $issuer,
        public string $staffId,
        public string $sessionId,
        public string $audience,
        public int $expiresAt,
        public int $authorizationVersion,
        public string $principalType = 'workforce',
    ) {}
}
