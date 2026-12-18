<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\DTO;

final readonly class ServiceAccessToken
{
    public function __construct(
        public string $accessToken,
        public string $tokenType,
        public int $expiresAt,
    ) {}

    public static function validBearer(string $token): bool
    {
        return strlen($token) <= 16384 && preg_match('~^[A-Za-z0-9._\~+/-]+=*$~D', $token) === 1;
    }

    public function isUsable(int $minimumRemainingSeconds = 0, ?int $now = null): bool
    {
        return self::validBearer($this->accessToken)
            && strcasecmp($this->tokenType, 'Bearer') === 0
            && $this->expiresAt > (($now ?? time()) + max(0, $minimumRemainingSeconds));
    }
}
