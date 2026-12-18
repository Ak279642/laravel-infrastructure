<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Tests\Feature;

use Ak279642\LaravelInfrastructure\Exceptions\ServiceTokenAcquisitionException;
use Ak279642\LaravelInfrastructure\Http\Client\TransportResponse;
use Ak279642\LaravelInfrastructure\Services\ClientCredentialsServiceTokenProvider;
use Ak279642\LaravelInfrastructure\Tests\Support\FakeHttpTransport;
use Ak279642\LaravelInfrastructure\Tests\TestCase;
use InvalidArgumentException;

final class ClientCredentialsServiceTokenProviderTest extends TestCase
{
    public function test_client_credentials_token_is_acquired_and_cached_by_audience_and_scopes(): void
    {
        $transport = new FakeHttpTransport;
        $transport->responses[] = new TransportResponse(
            200,
            [],
            json_encode([
                'access_token' => 'core-issued-jwt',
                'token_type' => 'Bearer',
                'expires_in' => 120,
            ], JSON_THROW_ON_ERROR)
        );
        $provider = new ClientCredentialsServiceTokenProvider(
            $transport,
            $this->app['cache.store'],
            'https://core.example.com/internal/v1/service-tokens',
            'buyback-production',
            'test-client-secret',
            5,
            2,
            10,
            300,
        );

        $first = $provider->getAccessToken('example.buyback', ['addresses.read', 'users.read']);
        $second = $provider->getAccessToken('example.buyback', ['users.read', 'addresses.read']);

        self::assertSame('core-issued-jwt', $first->accessToken);
        self::assertSame($first->accessToken, $second->accessToken);
        self::assertCount(1, $transport->requests);
        self::assertSame('Basic '.base64_encode('buyback-production:test-client-secret'), $transport->requests[0]->headers['Authorization']);
        self::assertSame('client_credentials', $transport->requests[0]->form['grant_type']);
        self::assertSame('example.buyback', $transport->requests[0]->form['audience']);
        self::assertSame('addresses.read users.read', $transport->requests[0]->form['scope']);
    }

    public function test_forgetting_a_cached_token_forces_a_new_token_exchange(): void
    {
        $transport = new FakeHttpTransport;
        $transport->responses = [
            new TransportResponse(
                200,
                [],
                json_encode([
                    'access_token' => 'first-token',
                    'token_type' => 'Bearer',
                    'expires_in' => 120
                ], JSON_THROW_ON_ERROR)
            ),
            new TransportResponse(
                200,
                [],
                json_encode([
                    'access_token' => 'second-token',
                    'token_type' => 'Bearer',
                    'expires_in' => 120
                ], JSON_THROW_ON_ERROR)
            ),
        ];
        $provider = new ClientCredentialsServiceTokenProvider(
            $transport,
            $this->app['cache.store'],
            'https://core.example.com/internal/v1/service-tokens',
            'buyback-production',
            'test-client-secret',
        );

        $first = $provider->getAccessToken('example.buyback', ['users.read']);
        $provider->forgetAccessToken('example.buyback', ['users.read']);
        $second = $provider->getAccessToken('example.buyback', ['users.read']);

        self::assertSame('first-token', $first->accessToken);
        self::assertSame('second-token', $second->accessToken);
        self::assertCount(2, $transport->requests);
    }

    public function test_invalid_core_token_response_is_rejected_without_caching(): void
    {
        $transport = new FakeHttpTransport;
        $transport->responses[] = new TransportResponse(
            200,
            [],
            json_encode([
                'access_token' => 'token',
                'token_type' => 'Basic',
                'expires_in' => 120,
            ], JSON_THROW_ON_ERROR)
        );
        $provider = new ClientCredentialsServiceTokenProvider(
            $transport,
            $this->app['cache.store'],
            'https://core.example.com/internal/v1/service-tokens',
            'buyback-production',
            'test-client-secret',
        );

        $this->expectException(ServiceTokenAcquisitionException::class);
        $provider->getAccessToken('example.buyback', ['users.read']);
    }

    public function test_token_endpoint_must_use_https(): void
    {
        $provider = new ClientCredentialsServiceTokenProvider(
            new FakeHttpTransport,
            $this->app['cache.store'],
            'http://core.example.com/internal/v1/service-tokens',
            'buyback-production',
            'test-client-secret',
        );

        $this->expectException(ServiceTokenAcquisitionException::class);
        $provider->getAccessToken('example.buyback', ['users.read']);
    }

    public function test_provider_rejects_empty_scope_lists(): void
    {
        $provider = new ClientCredentialsServiceTokenProvider(
            new FakeHttpTransport,
            $this->app['cache.store'],
            'https://core.example.com/internal/v1/service-tokens',
            'buyback-production',
            'test-client-secret',
        );

        $this->expectException(InvalidArgumentException::class);
        $provider->getAccessToken('example.buyback', []);
    }
}
