<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Integration\Core;

use Ak279642\LaravelInfrastructure\DTO\CoreApiResponse;

/** Entry point for typed Core SDK capabilities and explicitly scoped API calls. */
final readonly class CoreClient
{
    public function __construct(
        private CoreApiClient $api,
        private CoreIdentityClient $identityClient,
    ) {}

    public function identity(): CoreIdentityClient
    {
        return $this->identityClient;
    }

    /** @param list<string> $requiredScopes @param array<string, scalar|array|null> $query @param array<string, mixed>|null $json */
    public function request(
        string $method,
        string $path,
        array $requiredScopes,
        array $query = [],
        ?array $json = null,
        ?string $idempotencyKey = null,
    ): CoreApiResponse {
        return $this->api->request($method, $path, $requiredScopes, $query, $json, $idempotencyKey);
    }
}
