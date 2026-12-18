<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Tests\Feature;

use Ak279642\LaravelInfrastructure\Http\Client\LaravelHttpTransport;
use Ak279642\LaravelInfrastructure\Http\Client\TransportRequest;
use Ak279642\LaravelInfrastructure\Tests\TestCase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

final class LaravelHttpTransportTest extends TestCase
{
    public function test_transport_sends_form_data_and_returns_normalized_response(): void
    {
        Http::fake([
            'core.example.com/*' => Http::response(
                [
                    'access_token' => 'issued-token',
                    'token_type' => 'Bearer',
                    'expires_in' => 120,
                ],
                200,
                ['X-Request-ID' => 'core-token-req']
            ),
        ]);

        $transport = new LaravelHttpTransport($this->app->make(Factory::class));
        $response = $transport->send(new TransportRequest(
            method: 'POST',
            url: 'https://core.example.com/internal/v1/service-tokens',
            headers: [
                'Authorization' => 'Basic dGVzdDpzZWNyZXQ=',
                'Accept' => 'application/json'
            ],
            form: [
                'grant_type' => 'client_credentials',
                'audience' => 'example.buyback',
                'scope' => 'users.read'
            ],
            timeoutSeconds: 5,
            connectTimeoutSeconds: 2,
        ));

        self::assertSame(200, $response->statusCode);
        self::assertSame('core-token-req', $response->header('X-Request-ID'));
        self::assertSame('issued-token', $response->json()['access_token'] ?? null);

        Http::assertSent(
            static fn (Request $request): bool => $request->hasHeader('Authorization', 'Basic dGVzdDpzZWNyZXQ=')
            && ($request->data()['grant_type'] ?? null) === 'client_credentials'
            && ($request->data()['audience'] ?? null) === 'example.buyback'
        );
    }

    public function test_transport_request_rejects_non_https_urls(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TransportRequest('GET', 'http://core.example.com/internal/v1/users/1');
    }

    public function test_transport_request_rejects_header_injection(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TransportRequest(
            'GET',
            'https://core.example.com/internal/v1/users/1',
            [
                'X-Request-ID' => "abc\r\nAuthorization: Bearer injected",
            ]
        );
    }
}
