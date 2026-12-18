<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Authorization;

/** Current authoritative state for one client and receiving audience. */
final readonly class ServiceClientState
{
    /** @param list<string> $scopes */
    public function __construct(
        public string $clientId,
        public string $audience,
        public bool $active,
        public int $authorizationVersion,
        public array $scopes,
        public bool $tokenRevoked = false,
    ) {}

    /** @param list<string> $scopes */
    public function allows(string $clientId, string $audience, array $scopes): bool
    {
        return $this->active && ! $this->tokenRevoked
            && $clientId !== '' && $audience !== ''
            && $this->clientId === $clientId && $this->audience === $audience
            && $this->authorizationVersion >= 0 && $scopes !== []
            && array_is_list($scopes) && array_is_list($this->scopes)
            && self::validScopes($this->scopes) && self::validScopes($scopes)
            && array_diff($scopes, $this->scopes) === [];
    }

    private static function validScopes(array $scopes): bool
    {
        foreach ($scopes as $scope) {
            if (! is_string($scope) || preg_match('/^[A-Za-z0-9:._-]{1,128}$/D', $scope) !== 1) {
                return false;
            }
        }

        return true;
    }
}
