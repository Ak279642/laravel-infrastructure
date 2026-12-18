<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Contracts;

use Ak279642\LaravelInfrastructure\DTO\ServiceAccessToken;

interface ServiceAccessTokenProvider
{
    /** @param list<string> $scopes */
    public function getAccessToken(string $audience, array $scopes): ServiceAccessToken;

    /** @param list<string> $scopes */
    public function forgetAccessToken(string $audience, array $scopes): void;
}
