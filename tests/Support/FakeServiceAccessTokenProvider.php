<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Tests\Support;

use Ak279642\LaravelInfrastructure\Contracts\ServiceAccessTokenProvider;
use Ak279642\LaravelInfrastructure\DTO\ServiceAccessToken;

final class FakeServiceAccessTokenProvider implements ServiceAccessTokenProvider
{
    /** @var list<array{audience: string, scopes: list<string>}> */
    public array $requests = [];

    /** @var list<array{audience: string, scopes: list<string>}> */
    public array $invalidations = [];

    public function getAccessToken(string $audience, array $scopes): ServiceAccessToken
    {
        $this->requests[] = [
            'audience' => $audience,
            'scopes' => $scopes
        ];

        return new ServiceAccessToken('test-service-token', 'Bearer', time() + 120);
    }

    public function forgetAccessToken(string $audience, array $scopes): void
    {
        $this->invalidations[] = [
            'audience' => $audience,
            'scopes' => $scopes
        ];
    }
}
