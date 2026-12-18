<?php

declare(strict_types=1);

namespace Illuminate\Contracts\Cache {
    interface Repository
    {
        public function get($key, $default = null);

        public function put($key, $value, $ttl = null);

        public function forget($key);
    }
}

namespace Ak279642\LaravelInfrastructure\Logging {
    final class CorrelationId
    {
        public static function current(): ?string
        {
            return 'sdk-check-correlation-01';
        }

        public static function isValid(string $id): bool
        {
            return preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $id) === 1;
        }
    }
}

namespace {
    use Ak279642\LaravelInfrastructure\Contracts\HttpTransport;
    use Ak279642\LaravelInfrastructure\Contracts\ServiceAccessTokenProvider;
    use Ak279642\LaravelInfrastructure\DTO\CoreAddress;
    use Ak279642\LaravelInfrastructure\DTO\CoreUser;
    use Ak279642\LaravelInfrastructure\DTO\ServiceAccessToken;
    use Ak279642\LaravelInfrastructure\Exceptions\CoreApiException;
    use Ak279642\LaravelInfrastructure\Http\Client\TransportRequest;
    use Ak279642\LaravelInfrastructure\Http\Client\TransportResponse;
    use Ak279642\LaravelInfrastructure\Integration\Core\CoreApiClient;
    use Ak279642\LaravelInfrastructure\Services\ClientCredentialsServiceTokenProvider;
    use Illuminate\Contracts\Cache\Repository;

    $root = dirname(__DIR__);
    spl_autoload_register(static function (string $class) use ($root): void {
        $prefix = 'Ak279642\\LaravelInfrastructure\\';
        if (! str_starts_with($class, $prefix)) {
            return;
        }
        $relative = substr($class, strlen($prefix));
        $file = $root.'/src/'.str_replace('\\', '/', $relative).'.php';
        if (is_file($file)) {
            require $file;
        }
    });

    final class CheckCache implements Repository
    {
        private array $items = [];

        public function get($key, $default = null)
        {
            return $this->items[$key] ?? $default;
        }

        public function put($key, $value, $ttl = null)
        {
            $this->items[$key] = $value;

            return true;
        }

        public function forget($key)
        {
            unset($this->items[$key]);

            return true;
        }
    }

    final class CheckTransport implements HttpTransport
    {
        public array $requests = [];

        public array $responses = [];

        public function send(TransportRequest $request): TransportResponse
        {
            $this->requests[] = $request;
            $response = array_shift($this->responses);
            if (! $response instanceof TransportResponse) {
                throw new RuntimeException('No fake response queued.');
            }

            return $response;
        }
    }

    final class CheckTokenProvider implements ServiceAccessTokenProvider
    {
        public array $forgotten = [];

        public function getAccessToken(string $audience, array $scopes): ServiceAccessToken
        {
            return new ServiceAccessToken('fake-jwt', 'Bearer', time() + 120);
        }

        public function forgetAccessToken(string $audience, array $scopes): void
        {
            $this->forgotten[] = [$audience, $scopes];
        }
    }

    $passed = 0;
    $check = static function (bool $condition, string $label) use (&$passed): void {
        if (! $condition) {
            throw new RuntimeException('FAILED: '.$label);
        }
        $passed++;
        fwrite(STDOUT, "PASS: {$label}\n");
    };

    $transport = new CheckTransport;
    $transport->responses[] = new TransportResponse(
        200,
        ['X-Request-ID' => ['core-req-1']],
        json_encode([
            'success' => true,
            'message' => 'OK',
            'data' => ['id' => 42],
        ], JSON_THROW_ON_ERROR)
    );
    $tokens = new CheckTokenProvider;
    $client = new CoreApiClient($transport, $tokens, 'https://core.example.com', 'example.core', ['users.read'], 5, 2, 1, 0);
    $response = $client->request('GET', '/internal/v1/users/42', ['users.read']);
    $check($response->success && ($response->data['id'] ?? null) === 42, 'Core GET parses standard success envelope');
    $check(($transport->requests[0]->headers['Authorization'] ?? null) === 'Bearer fake-jwt', 'Core client attaches bearer service token');
    $check(($transport->requests[0]->headers['X-Request-ID'] ?? null) === 'sdk-check-correlation-01', 'Core client propagates correlation ID');

    $retryTransport = new CheckTransport;
    $retryTransport->responses = [
        new TransportResponse(503, [], json_encode([
            'success' => false,
            'message' => 'Unavailable'
        ], JSON_THROW_ON_ERROR)),
        new TransportResponse(200, [], json_encode([
            'success' => true,
            'message' => 'OK',
            'data' => []
        ], JSON_THROW_ON_ERROR)),
    ];
    $retryClient = new CoreApiClient(
        $retryTransport,
        new CheckTokenProvider,
        'https://core.example.com',
        'example.core',
        ['users.read'],
        5,
        2,
        2,
        0
    );
    $retryResponse = $retryClient->request('GET', '/internal/v1/users/42', ['users.read']);
    $check($retryResponse->success && count($retryTransport->requests) === 2, 'GET retries transient 503 within configured attempt bound');

    $writeTransport = new CheckTransport;
    $writeTransport->responses[] = new TransportResponse(503, [], json_encode([
        'success' => false,
        'message' => 'Unavailable'
    ], JSON_THROW_ON_ERROR));
    $writeClient = new CoreApiClient(
        $writeTransport,
        new CheckTokenProvider,
        'https://core.example.com',
        'example.core',
        ['users.write'],
        5,
        2,
        3,
        0
    );
    try {
        $writeClient->request('POST', '/internal/v1/users/42', ['users.write'], [], ['name' => 'New']);
        throw new RuntimeException('Expected POST to fail.');
    } catch (CoreApiException $exception) {
        $check($exception->statusCode() === 503 && count($writeTransport->requests) === 1, 'POST is not retried without idempotency key');
    }

    $cache = new CheckCache;
    $tokenTransport = new CheckTransport;
    $tokenTransport->responses[] = new TransportResponse(
        200,
        [],
        json_encode([
            'access_token' => 'core-issued-token',
            'token_type' => 'Bearer',
            'expires_in' => 120,
        ], JSON_THROW_ON_ERROR)
    );
    $provider = new ClientCredentialsServiceTokenProvider(
        $tokenTransport,
        $cache,
        'https://core.example.com/internal/v1/service-tokens',
        'buyback-client',
        'secret',
        5,
        2,
        10,
        300,
    );
    $one = $provider->getAccessToken('example.core', ['users.read', 'addresses.read']);
    $two = $provider->getAccessToken('example.core', ['addresses.read', 'users.read']);
    $check($one->accessToken === 'core-issued-token' && $one->accessToken === $two->accessToken, 'client-credentials token is acquired and cached');
    $check(count($tokenTransport->requests) === 1, 'same audience and normalized scopes reuse cached token');
    $check(($tokenTransport->requests[0]->form['grant_type'] ?? null) === 'client_credentials', 'token endpoint receives client-credentials grant');
    $check(str_starts_with($tokenTransport->requests[0]->headers['Authorization'] ?? '', 'Basic '), 'token endpoint receives HTTP Basic client authentication');

    $writeRetryTransport = new CheckTransport;
    $writeRetryTransport->responses = [
        new TransportResponse(503, [], json_encode([
            'success' => false,
            'message' => 'Unavailable'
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
    $writeRetryClient = new CoreApiClient(
        $writeRetryTransport,
        new CheckTokenProvider,
        'https://core.example.com',
        'example.core',
        ['addresses.write'],
        5,
        2,
        2,
        0
    );
    $writeRetryResponse = $writeRetryClient->request(
        'POST',
        '/internal/v1/users/42/addresses',
        ['addresses.write'],
        [],
        ['street' => 'Main Road'],
        'address-create-0001'
    );
    $check($writeRetryResponse->success && count($writeRetryTransport->requests) === 2, 'idempotent POST retries only when an idempotency key is supplied');

    $unauthorizedTransport = new CheckTransport;
    $unauthorizedTransport->responses[] = new TransportResponse(401, [], json_encode([
        'success' => false,
        'message' => 'Unauthorized'
    ], JSON_THROW_ON_ERROR));
    $unauthorizedTokens = new CheckTokenProvider;
    $unauthorizedClient = new CoreApiClient(
        $unauthorizedTransport,
        $unauthorizedTokens,
        'https://core.example.com',
        'example.core',
        ['users.read'],
        5,
        2,
        1,
        0
    );
    try {
        $unauthorizedClient->request('GET', '/internal/v1/users/42', ['users.read']);
        throw new RuntimeException('Expected 401 response.');
    } catch (CoreApiException $exception) {
        $check($exception->statusCode() === 401 && count($unauthorizedTokens->forgotten) === 1, '401 invalidates the cached token for the next call');
    }

    try {
        $client->request('GET', '/internal/v1/../users/42', ['users.read']);
        throw new RuntimeException('Expected path traversal rejection.');
    } catch (InvalidArgumentException) {
        $check(true, 'Core API rejects path traversal');
    }

    try {
        new TransportRequest('GET', 'http://core.example.com/internal/v1/users/42');
        throw new RuntimeException('Expected non-HTTPS URL rejection.');
    } catch (InvalidArgumentException) {
        $check(true, 'transport rejects non-HTTPS URLs');
    }

    try {
        new TransportRequest('GET', 'https://core.example.com/internal/v1/%2e%2e/users/42');
        throw new RuntimeException('Expected encoded path traversal rejection.');
    } catch (InvalidArgumentException) {
        $check(true, 'transport rejects encoded path traversal');
    }

    try {
        new TransportRequest(
            'GET',
            'https://core.example.com/internal/v1/users/42',
            ['X-Request-ID' => "id\r\nAuthorization: Bearer injected"]
        );
        throw new RuntimeException('Expected header injection rejection.');
    } catch (InvalidArgumentException) {
        $check(true, 'transport rejects HTTP header injection');
    }

    $user = CoreUser::fromArray([
        'id' => '42',
        'name' => 'Customer',
        'email' => null,
        'mobile_e164' => '+919876543210',
        'status' => 'active',
        'profile_version' => 4
    ]);
    $check($user->id === '42' && $user->profileVersion === 4, 'Core user DTO validates and maps identity fields');
    $address = CoreAddress::fromArray([
        'id' => '18446744073709551615',
        'user_id' => '42',
        'state_id' => '18446744073709551614',
        'type' => 'home',
        'version' => 1
    ]);
    $check($address->id === '18446744073709551615' && $address->stateId === '18446744073709551614', 'Core address DTO preserves unsigned BIGINT IDs as strings');

    $rotatedTransport = new CheckTransport;
    $rotatedTransport->responses[] = new TransportResponse(
        200,
        [],
        json_encode([
            'access_token' => 'rotated-token',
            'token_type' => 'Bearer',
            'expires_in' => 120
        ], JSON_THROW_ON_ERROR)
    );
    $rotated = new ClientCredentialsServiceTokenProvider(
        $rotatedTransport,
        $cache,
        'https://core.example.com/internal/v1/service-tokens',
        'buyback-client',
        'new-secret',
        5,
        2,
        10,
        300
    );
    $check($rotated->getAccessToken('example.core', ['users.read', 'addresses.read'])->accessToken === 'rotated-token' && count($rotatedTransport->requests) === 1, 'rotated client credential cannot reuse previous cache entry');
    $check(! (new ServiceAccessToken("bad\r\ntoken", 'Bearer', time() + 120))->isUsable(), 'malformed bearer rejected');
    $check(! (new ServiceAccessToken('bad token', 'Bearer', time() + 120))->isUsable(), 'whitespace bearer rejected');

    try {
        new TransportRequest('GET', 'https://core.example.com/internal/v1/users/42', verifyTls: false);
        throw new RuntimeException('Expected disabled TLS verification rejection.');
    } catch (InvalidArgumentException) {
        $check(true, 'transport refuses disabled TLS certificate verification');
    }
    try {
        new TransportRequest('GET', 'https://core.example.com/internal/v1/users/42', ['X-Request-ID' => "bad\x00value"]);
        throw new RuntimeException('Expected invalid control character rejection.');
    } catch (InvalidArgumentException) {
        $check(true, 'transport refuses NUL in header value');
    }

    echo "\nCore SDK standalone checks: {$passed} passed.\n";
}
