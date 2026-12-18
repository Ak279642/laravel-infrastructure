<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Tests\Unit;

use Ak279642\LaravelInfrastructure\Tests\Support\AuthorizationChecks;
use PHPUnit\Framework\TestCase;

final class AuthorizationFoundationTest extends TestCase
{
    public function test_service_and_workforce_authorization_enforce_current_permissions_and_token_validity(): void
    {
        if (! extension_loaded('openssl')) {
            self::markTestSkipped('ext-openssl is required.');
        }
        AuthorizationChecks::run(static fn (bool $ok, string $name) => self::assertTrue($ok, $name));
    }
}
