<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Tests\Feature;

use Ak279642\LaravelInfrastructure\Authorization\ServiceClientAuthorizer;
use Ak279642\LaravelInfrastructure\Authorization\ServiceClientState;
use Ak279642\LaravelInfrastructure\Contracts\ServiceClientStateProvider;
use Ak279642\LaravelInfrastructure\Exceptions\AccessForbiddenException;
use Ak279642\LaravelInfrastructure\Exceptions\ServiceUnavailableException;
use Ak279642\LaravelInfrastructure\Exceptions\UnauthorizedException;
use Ak279642\LaravelInfrastructure\Http\Middleware\ServiceTokenMiddleware;
use Ak279642\LaravelInfrastructure\Services\InvalidServiceTokenException;
use Ak279642\LaravelInfrastructure\Services\ServiceTokenClaims;
use Ak279642\LaravelInfrastructure\Services\ServiceTokenIssuer;
use Ak279642\LaravelInfrastructure\Services\ServiceTokenVerifier;
use Ak279642\LaravelInfrastructure\Tests\Support\RsaKeyPair;
use Ak279642\LaravelInfrastructure\Tests\TestCase;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

final class ServiceTokenTest extends TestCase
{
    public function test_core_can_issue_and_buyback_can_verify_a_scoped_service_token(): void
    {
        [$privateKey, $publicKey] = $this->rsaKeyPair();

        $issuer = new ServiceTokenIssuer('https://core.example.com', 'core-2026-01', $privateKey, 300);
        $verifier = new ServiceTokenVerifier(
            'https://core.example.com',
            'example.buyback',
            ['core-2026-01' => $publicKey],
            30,
            300,
        );

        $token = $issuer->issue(
            'buyback-production',
            'example.buyback',
            ['users.read', 'addresses.read'],
            7,
            120,
        );

        $claims = $verifier->verify($token);

        self::assertSame('buyback-production', $claims->clientId);
        self::assertSame('example.buyback', $claims->audience);
        self::assertSame(['users.read', 'addresses.read'], $claims->scopes);
        self::assertSame(7, $claims->authorizationVersion);
        self::assertTrue($claims->hasScopes(['users.read', 'addresses.read']));
        self::assertFalse($claims->hasScopes(['users.write']));
    }

    public function test_service_token_is_rejected_for_the_wrong_audience(): void
    {
        [$privateKey, $publicKey] = $this->rsaKeyPair();
        $issuer = new ServiceTokenIssuer('https://core.example.com', 'core-key', $privateKey, 300);
        $token = $issuer->issue('buyback', 'example.buyback', ['users.read'], 1, 60);

        $verifier = new ServiceTokenVerifier(
            'https://core.example.com',
            'example.vendor',
            ['core-key' => $publicKey],
            30,
            300,
        );

        $this->expectException(InvalidServiceTokenException::class);
        $verifier->verify($token);
    }

    public function test_service_token_is_rejected_when_signature_key_does_not_match(): void
    {
        [$privateKey] = $this->rsaKeyPair();
        [, $otherPublicKey] = $this->rsaKeyPair();
        $issuer = new ServiceTokenIssuer('https://core.example.com', 'core-key', $privateKey, 300);
        $token = $issuer->issue('buyback', 'example.buyback', ['users.read'], 1, 60);

        $verifier = new ServiceTokenVerifier(
            'https://core.example.com',
            'example.buyback',
            ['core-key' => $otherPublicKey],
            30,
            300,
        );

        $this->expectException(InvalidServiceTokenException::class);
        $verifier->verify($token);
    }

    public function test_service_token_is_rejected_when_payload_is_tampered_with(): void
    {
        [$privateKey, $publicKey] = $this->rsaKeyPair();
        $issuer = new ServiceTokenIssuer('https://core.example.com', 'core-key', $privateKey, 300);
        $token = $issuer->issue('buyback', 'example.buyback', ['users.read'], 1, 60);
        $parts = explode('.', $token);
        $parts[1] = rtrim(strtr(
            base64_encode(json_encode([
                'iss' => 'https://core.example.com',
                'aud' => 'example.buyback',
                'sub' => 'buyback',
                'principal_type' => 'service',
                'scope' => ['users.write'],
                'iat' => time(),
                'nbf' => time(),
                'exp' => time() + 60,
                'jti' => bin2hex(random_bytes(16)),
                'authorization_version' => 1,
            ], JSON_THROW_ON_ERROR)),
            '+/',
            '-_'
        ), '=');

        $verifier = new ServiceTokenVerifier(
            'https://core.example.com',
            'example.buyback',
            ['core-key' => $publicKey],
            30,
            300,
        );

        $this->expectException(InvalidServiceTokenException::class);
        $verifier->verify(implode('.', $parts));
    }

    public function test_service_token_is_rejected_after_expiry(): void
    {
        [$privateKey, $publicKey] = $this->rsaKeyPair();
        $issuer = new ServiceTokenIssuer('https://core.example.com', 'core-key', $privateKey, 300);
        $token = $issuer->issue('buyback', 'example.buyback', ['users.read'], 1, 30);

        $verifier = new ServiceTokenVerifier(
            'https://core.example.com',
            'example.buyback',
            ['core-key' => $publicKey],
            0,
            300,
        );

        $this->expectException(InvalidServiceTokenException::class);
        $verifier->verify($token, time() + 31);
    }

    public function test_middleware_enforces_route_scopes_and_exposes_the_verified_principal(): void
    {
        config()->set('laravel-infrastructure.service_auth.request_attribute', 'custom.service_principal');
        [$privateKey, $publicKey] = $this->rsaKeyPair();
        $issuer = new ServiceTokenIssuer('https://core.example.com', 'core-key', $privateKey, 300);
        $token = $issuer->issue('buyback', 'example.buyback', ['users.read'], 2, 60);
        $middleware = new ServiceTokenMiddleware(new ServiceTokenVerifier(
            'https://core.example.com',
            'example.buyback',
            ['core-key' => $publicKey],
            30,
            300,
        ), new ServiceClientAuthorizer(
            new class implements ServiceClientStateProvider
            {
                public function current(string $clientId, string $audience, ?string $tokenId = null): ?ServiceClientState
                {
                    return new ServiceClientState('buyback', 'example.buyback', true, 2, ['users.read']);
                }
            }
        ));

        $request = Request::create('/internal/customer', 'GET');
        $request->headers->set('Authorization', 'Bearer '.$token);
        $response = $middleware->handle(
            $request,
            static fn () => response()->json(['ok' => true]),
            'users.read',
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            'buyback',
            $request->attributes->get('custom.service_principal')->clientId,
        );
        self::assertFalse($request->attributes->has(ServiceTokenClaims::REQUEST_ATTRIBUTE));

        $deniedRequest = Request::create('/internal/customer', 'GET');
        $deniedRequest->headers->set('Authorization', 'Bearer '.$token);
        try {
            $middleware->handle($deniedRequest, static fn () => response()->json(['ok' => true]), 'users.write');
            self::fail('Missing service permission should throw the package exception.');
        } catch (AccessForbiddenException) {
            self::assertTrue(true);
        }
    }

    public function test_middleware_rechecks_revocation_and_fails_closed_without_authoritative_state(): void
    {
        [$privateKey, $publicKey] = $this->rsaKeyPair();
        $issuer = new ServiceTokenIssuer('core', 'key', $privateKey);
        $token = $issuer->issue('client', 'buyback', ['users.read'], 7, 60);
        $verifier = new ServiceTokenVerifier('core', 'buyback', ['key' => $publicKey]);
        $provider = new class implements ServiceClientStateProvider
        {
            public bool $revoked = false;

            public function current(string $clientId, string $audience, ?string $tokenId = null): ?ServiceClientState
            {
                return new ServiceClientState('client', 'buyback', true, 7, ['users.read'], $this->revoked);
            }
        };
        $request = Request::create('/internal/customer', 'GET');
        $request->headers->set('Authorization', 'Bearer '.$token);
        $next = static fn () => response()->json(['ok' => true]);
        $middleware = new ServiceTokenMiddleware($verifier, new ServiceClientAuthorizer($provider));
        self::assertSame(200, $middleware->handle($request, $next, 'users.read')->getStatusCode());
        $provider->revoked = true;
        try {
            $middleware->handle($request, $next, 'users.read');
            self::fail('Revoked service tokens should throw the package exception.');
        } catch (UnauthorizedException) {
            self::assertTrue(true);
        }
        self::assertFalse($request->attributes->has(ServiceTokenClaims::REQUEST_ATTRIBUTE));
        try {
            (new ServiceTokenMiddleware($verifier))->handle($request, $next, 'users.read');
            self::fail('Missing authoritative service state should throw the package exception.');
        } catch (ServiceUnavailableException) {
            self::assertTrue(true);
        }
    }

    public function test_issuer_rejects_empty_scopes_and_ttl_above_the_limit(): void
    {
        [$privateKey] = $this->rsaKeyPair();
        $issuer = new ServiceTokenIssuer('https://core.example.com', 'core-key', $privateKey, 60);

        try {
            $issuer->issue('buyback', 'example.buyback', [], 1, 30);
            self::fail('Expected an empty-scope token to be rejected.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        $this->expectException(InvalidArgumentException::class);
        $issuer->issue('buyback', 'example.buyback', ['users.read'], 1, 61);
    }

    /**
     * @return array{string, string}
     */
    private function rsaKeyPair(): array
    {
        if (! extension_loaded('openssl')) {
            $this->markTestSkipped('ext-openssl is required for RS256 service-token tests.');
        }

        try {
            return RsaKeyPair::generate();
        } catch (RuntimeException $exception) {
            $this->markTestSkipped($exception->getMessage());
        }
    }
}
