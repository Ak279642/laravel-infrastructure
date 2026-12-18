<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Services;

final readonly class ServiceTokenClaims
{
    public const REQUEST_ATTRIBUTE = 'laravel-infrastructure.service_principal';

    public static function requestAttribute(): string
    {
        $attribute = config('laravel-infrastructure.service_auth.request_attribute');

        return is_string($attribute) && trim($attribute) !== '' ? trim($attribute) : self::REQUEST_ATTRIBUTE;
    }

    /**
     * @param  list<string>  $scopes
     */
    public function __construct(
        public string $issuer,
        public string $clientId,
        public string $audience,
        public array $scopes,
        public int $issuedAt,
        public int $notBefore,
        public int $expiresAt,
        public string $tokenId,
        public int $authorizationVersion,
    ) {}

    /**
     * @param  list<string>  $requiredScopes
     */
    public function hasScopes(array $requiredScopes): bool
    {
        return array_diff($requiredScopes, $this->scopes) === [];
    }
}
