<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Tests\Feature;

use Ak279642\LaravelInfrastructure\DTO\CoreAddress;
use Ak279642\LaravelInfrastructure\DTO\CoreUser;
use Ak279642\LaravelInfrastructure\Exceptions\CoreApiException;
use Ak279642\LaravelInfrastructure\Http\Client\TransportResponse;
use Ak279642\LaravelInfrastructure\Integration\Core\CoreApiClient;
use Ak279642\LaravelInfrastructure\Integration\Core\CoreIdentityClient;
use Ak279642\LaravelInfrastructure\Services\ClientCredentialsServiceTokenProvider;
use Ak279642\LaravelInfrastructure\Tests\Support\FakeHttpTransport;
use Ak279642\LaravelInfrastructure\Tests\Support\FakeServiceAccessTokenProvider;
use Ak279642\LaravelInfrastructure\Tests\TestCase;
use InvalidArgumentException;
use UnexpectedValueException;

final class CoreApiClientTest extends TestCase
{
    public function test_local_client_can_get_a_service_token_and_call_a_loopback_api(): void
    {
        config(['app.env' => 'local']);
        $transport = new FakeHttpTransport;
        $base = 'http://127.0.0.1:8001/api';
        $transport->responses = [
            new TransportResponse(200, [], '{"access_token":"test","token_type":"Bearer","expires_in":120}'),
            new TransportResponse(200, [], '{"success":true,"data":{"id":42}}'),
        ];
        $tokens = new ClientCredentialsServiceTokenProvider($transport, $this->app['cache.store'], $base.'/v1/token', 'client', 'secret');
        $client = new CoreApiClient($transport, $tokens, $base, 'central', ['users.read']);

        $response = $client->request('GET', '/v1/users/42', ['users.read']);

        self::assertSame(['id' => 42], $response->data);
        self::assertSame($base.'/v1/token', $transport->requests[0]->url);
        self::assertSame($base.'/v1/users/42', $transport->requests[1]->url);
    }

    public function test_plain_http_is_rejected_for_remote_hosts_and_in_production(): void
    {
        foreach ([['local', 'service.example.com'], ['production', '127.0.0.1']] as [$environment, $host]) {
            config(['app.env' => $environment]);
            $tokens = new FakeServiceAccessTokenProvider;
            $client = new CoreApiClient(new FakeHttpTransport, $tokens, 'http://'.$host, 'central', ['users.read']);

            try {
                $client->request('GET', '/v1/users/42', ['users.read']);
                self::fail('Expected HTTP to be rejected.');
            } catch (InvalidArgumentException) {
                self::assertSame([], $tokens->requests);
            }
        }
    }

    public function test_get_sends_audience_bound_bearer_token_scope_and_correlation_id(): void
    {
        $transport = new FakeHttpTransport;
        $transport->responses[] = new TransportResponse(
            200,
            [
                'X-Request-ID' => ['core-request-123'],
            ],
            json_encode([
                'success' => true,
                'message' => 'Success',
                'data' => ['id' => 42],
            ], JSON_THROW_ON_ERROR)
        );
        $tokens = new FakeServiceAccessTokenProvider;
        $client = $this->client($transport, $tokens);

        $response = $client->request('GET', '/internal/v1/users/42', ['users.read']);

        self::assertTrue($response->success);
        self::assertSame(['id' => 42], $response->data);
        self::assertSame('core-request-123', $response->correlationId);
        self::assertSame('Bearer test-service-token', $transport->requests[0]->headers['Authorization']);
        self::assertSame('example.core', $tokens->requests[0]['audience']);
        self::assertSame(['users.read'], $tokens->requests[0]['scopes']);
        self::assertArrayHasKey('X-Request-ID', $transport->requests[0]->headers);
    }

    public function test_core_client_rejects_scopes_outside_its_allow_list_before_network_call(): void
    {
        $transport = new FakeHttpTransport;
        $tokens = new FakeServiceAccessTokenProvider;
        $client = $this->client($transport, $tokens);

        try {
            $client->request('GET', '/internal/v1/users/42', ['users.write']);
            self::fail('Expected a scope allow-list failure.');
        } catch (InvalidArgumentException) {
            self::assertSame([], $transport->requests);
            self::assertSame([], $tokens->requests);
        }
    }

    public function test_get_retries_a_transient_gateway_response_with_a_bounded_attempt_count(): void
    {
        $transport = new FakeHttpTransport;
        $transport->responses = [
            new TransportResponse(503, [], json_encode([
                'success' => false,
                'message' => 'Unavailable'
            ], JSON_THROW_ON_ERROR)),
            new TransportResponse(200, [], json_encode([
                'success' => true,
                'message' => 'Success',
                'data' => []
            ], JSON_THROW_ON_ERROR)),
        ];
        $client = $this->client($transport, new FakeServiceAccessTokenProvider, 2);

        $response = $client->request('GET', '/internal/v1/users/42', ['users.read']);

        self::assertTrue($response->success);
        self::assertCount(2, $transport->requests);
    }

    public function test_write_is_not_retried_without_an_idempotency_key(): void
    {
        $transport = new FakeHttpTransport;
        $transport->responses[] = new TransportResponse(503, [], json_encode([
            'success' => false,
            'message' => 'Unavailable'
        ], JSON_THROW_ON_ERROR));
        $client = $this->client($transport, new FakeServiceAccessTokenProvider, 3);

        try {
            $client->request('POST', '/internal/v1/users/42/addresses', ['addresses.write'], [], ['street' => 'Main Road']);
            self::fail('Expected the Core API request to fail.');
        } catch (CoreApiException $exception) {
            self::assertSame(503, $exception->statusCode());
            self::assertCount(1, $transport->requests);
        }
    }

    public function test_write_can_retry_only_when_an_idempotency_key_is_provided(): void
    {
        $transport = new FakeHttpTransport;
        $transport->responses = [
            new TransportResponse(502, [], json_encode([
                'success' => false,
                'message' => 'Bad gateway'
            ], JSON_THROW_ON_ERROR)),
            new TransportResponse(
                200,
                [],
                json_encode([
                    'success' => true,
                    'message' => 'Created',
                    'data' => ['id' => 7]
                ], JSON_THROW_ON_ERROR)
            ),
        ];
        $client = $this->client($transport, new FakeServiceAccessTokenProvider, 2);

        $response = $client->request(
            'POST',
            '/internal/v1/users/42/addresses',
            ['addresses.write'],
            [],
            ['street' => 'Main Road'],
            'address-create-0001',
        );

        self::assertTrue($response->success);
        self::assertCount(2, $transport->requests);
        self::assertSame('address-create-0001', $transport->requests[0]->headers['Idempotency-Key']);
        self::assertSame('address-create-0001', $transport->requests[1]->headers['Idempotency-Key']);
    }

    public function test_unauthorized_response_invalidates_cached_service_token(): void
    {
        $transport = new FakeHttpTransport;
        $transport->responses[] = new TransportResponse(401, [], json_encode([
            'success' => false,
            'message' => 'Unauthorized'
        ], JSON_THROW_ON_ERROR));
        $tokens = new FakeServiceAccessTokenProvider;
        $client = $this->client($transport, $tokens);

        try {
            $client->request('GET', '/internal/v1/users/42', ['users.read']);
            self::fail('Expected an unauthorized Core API response.');
        } catch (CoreApiException $exception) {
            self::assertSame(401, $exception->statusCode());
            self::assertCount(1, $tokens->invalidations);
        }
    }

    public function test_identity_client_maps_core_user_and_address_payloads_to_typed_dtos(): void
    {
        $transport = new FakeHttpTransport;
        $transport->responses = [
            new TransportResponse(
                200,
                [],
                json_encode([
                    'success' => true,
                    'message' => 'Success',
                    'data' => [
                        'id' => 42,
                        'name' => 'Customer',
                        'email' => null,
                        'mobile_e164' => '+919876543210',
                        'status' => 'active',
                        'profile_version' => 3,
                    ]
                ], JSON_THROW_ON_ERROR)
            ),
            new TransportResponse(
                200,
                [],
                json_encode([
                    'success' => true,
                    'message' => 'Success',
                    'data' => [
                        [
                            'id' => 9,
                            'user_id' => 42,
                            'state_id' => 10,
                            'city_id' => 11,
                            'area_id' => 12,
                            'pincode_id' => 13,
                            'type' => 'home',
                            'street' => 'Main Road',
                            'flat_no' => null,
                            'latitude' => 25.6,
                            'longitude' => 85.1,
                            'version' => 2,
                            'archived_at' => null,
                        ]
                    ]
                ], JSON_THROW_ON_ERROR)
            ),
        ];
        $client = new CoreIdentityClient($this->client($transport, new FakeServiceAccessTokenProvider));

        $user = $client->getUser(42);
        $addresses = $client->getAddressesForUser(42);

        self::assertInstanceOf(CoreUser::class, $user);
        self::assertSame('42', $user->id);
        self::assertSame(3, $user->profileVersion);
        self::assertCount(1, $addresses);
        self::assertInstanceOf(CoreAddress::class, $addresses[0]);
        self::assertSame('Main Road', $addresses[0]->street);
        self::assertSame(2, $addresses[0]->version);
    }

    public function test_identity_client_reads_a_single_address_using_the_address_scope(): void
    {
        $transport = new FakeHttpTransport;
        $transport->responses[] = new TransportResponse(
            200,
            [],
            json_encode([
                'success' => true,
                'message' => 'Success',
                'data' => [
                    'id' => '18446744073709551615',
                    'user_id' => 42,
                    'state_id' => '18446744073709551614',
                    'city_id' => 11,
                    'area_id' => 12,
                    'pincode_id' => 13,
                    'type' => 'home',
                    'street' => 'Main Road',
                    'flat_no' => null,
                    'latitude' => 25.6,
                    'longitude' => 85.1,
                    'version' => 2,
                    'archived_at' => null,
                ],
            ], JSON_THROW_ON_ERROR)
        );
        $client = new CoreIdentityClient($this->client($transport, new FakeServiceAccessTokenProvider));

        $address = $client->getAddress(42, '18446744073709551615');

        self::assertInstanceOf(CoreAddress::class, $address);
        self::assertSame('18446744073709551615', $address->id);
        self::assertSame('18446744073709551614', $address->stateId);
        self::assertSame('42', $address->userId);
    }

    public function test_identity_dto_rejects_unsigned_bigint_overflow(): void
    {
        $this->expectException(UnexpectedValueException::class);
        CoreUser::fromArray([
            'id' => '18446744073709551616',
            'name' => 'Customer',
            'status' => 'active',
            'profile_version' => 1,
        ]);
    }

    private function client(FakeHttpTransport $transport, FakeServiceAccessTokenProvider $tokens, int $maxAttempts = 1): CoreApiClient
    {
        return new CoreApiClient(
            $transport,
            $tokens,
            'https://core.example.com',
            'example.core',
            ['users.read', 'addresses.read', 'addresses.write'],
            5,
            2,
            $maxAttempts,
            0,
        );
    }
}
