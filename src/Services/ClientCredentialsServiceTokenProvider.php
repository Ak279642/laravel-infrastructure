<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Services;

use Ak279642\LaravelInfrastructure\Cache\ServiceCacheKey;
use Ak279642\LaravelInfrastructure\Contracts\HttpTransport;
use Ak279642\LaravelInfrastructure\Contracts\ServiceAccessTokenProvider;
use Ak279642\LaravelInfrastructure\DTO\ServiceAccessToken;
use Ak279642\LaravelInfrastructure\Exceptions\ServiceTokenAcquisitionException;
use Ak279642\LaravelInfrastructure\Http\Client\TransportException;
use Ak279642\LaravelInfrastructure\Http\Client\ServiceEndpoint;
use Ak279642\LaravelInfrastructure\Http\Client\TransportRequest;
use Ak279642\LaravelInfrastructure\Logging\CorrelationId;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use InvalidArgumentException;

/** Acquires Core-issued service JWTs using the agreed client-credentials contract. */
final class ClientCredentialsServiceTokenProvider implements ServiceAccessTokenProvider
{
    public function __construct(
        private readonly HttpTransport $transport,
        private readonly CacheRepository $cache,
        private readonly string $tokenEndpoint,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly int $timeoutSeconds = 5,
        private readonly int $connectTimeoutSeconds = 2,
        private readonly int $clockSkewSeconds = 15,
        private readonly int $maxTtlSeconds = 300,
        private readonly string $correlationHeader = 'X-Request-ID',
        private readonly string $cacheNamespace = 'infrastructure:service-token:v2',
    ) {}

    public function getAccessToken(string $audience, array $scopes): ServiceAccessToken
    {
        $scopes = self::normalizeScopes($scopes);
        $audience = trim($audience);
        $this->assertConfiguration($audience, $scopes);

        $cacheKey = $this->cacheKey($audience, $scopes);
        $cached = $this->cache->get($cacheKey);

        if (is_array($cached)) {
            $token = self::tokenFromCache($cached);
            if ($token !== null && $token->isUsable($this->clockSkewSeconds) && $token->expiresAt <= time() + $this->maxTtlSeconds) {
                return $token;
            }
        }

        $correlationId = CorrelationId::current();
        if ($correlationId === null || ! CorrelationId::isValid($correlationId)) {
            $correlationId = bin2hex(random_bytes(16));
        }
        $request = new TransportRequest(
            method: 'POST',
            url: $this->tokenEndpoint,
            headers: [
                'Accept' => 'application/json',
                'Authorization' => 'Basic '.base64_encode($this->clientId.':'.$this->clientSecret),
                $this->correlationHeader => $correlationId,
            ],
            form: [
                'grant_type' => 'client_credentials',
                'audience' => $audience,
                'scope' => implode(' ', $scopes),
            ],
            timeoutSeconds: $this->timeoutSeconds,
            connectTimeoutSeconds: $this->connectTimeoutSeconds,
            verifyTls: true,
        );

        try {
            $response = $this->transport->send($request);
        } catch (TransportException $exception) {
            throw new ServiceTokenAcquisitionException(previous: $exception);
        }

        if (! $response->isSuccessful()) {
            throw new ServiceTokenAcquisitionException(
                $response->statusCode === 401 || $response->statusCode === 403
                    ? 'Core rejected the service client credentials or requested access.'
                    : 'Core token endpoint returned an unsuccessful response.',
            );
        }

        $payload = $response->json();
        $accessToken = $payload['access_token'] ?? null;
        $tokenType = $payload['token_type'] ?? null;
        $expiresIn = $payload['expires_in'] ?? null;

        if (
            ! is_string($accessToken)
            || ! ServiceAccessToken::validBearer($accessToken)
            || ! is_string($tokenType)
            || strcasecmp($tokenType, 'Bearer') !== 0
            || ! is_int($expiresIn)
            || $expiresIn <= $this->clockSkewSeconds
            || $expiresIn > $this->maxTtlSeconds
        ) {
            throw new ServiceTokenAcquisitionException('Core returned an invalid service-token response.');
        }

        $token = new ServiceAccessToken($accessToken, 'Bearer', time() + $expiresIn);
        $cacheTtl = max(1, $expiresIn - $this->clockSkewSeconds);
        $this->cache->put(
            $cacheKey,
            [
                'access_token' => $token->accessToken,
                'token_type' => $token->tokenType,
                'expires_at' => $token->expiresAt,
            ],
            $cacheTtl
        );

        return $token;
    }

    public function forgetAccessToken(string $audience, array $scopes): void
    {
        $this->cache->forget($this->cacheKey(trim($audience), self::normalizeScopes($scopes)));
    }

    /** @param list<string> $scopes */
    private function cacheKey(string $audience, array $scopes): string
    {
        sort($scopes, SORT_STRING);

        return ServiceCacheKey::make($this->cacheNamespace, hash_hmac(
            'sha256',
            json_encode([
                $this->tokenEndpoint,
                $this->clientId,
                $audience,
                $scopes,
            ], JSON_THROW_ON_ERROR),
            $this->clientSecret
        ));
    }

    /** @param array<string, mixed> $cached */
    private static function tokenFromCache(array $cached): ?ServiceAccessToken
    {
        if (
            ! is_string($cached['access_token'] ?? null)
            || ! is_string($cached['token_type'] ?? null)
            || ! is_int($cached['expires_at'] ?? null)
        ) {
            return null;
        }

        return new ServiceAccessToken($cached['access_token'], $cached['token_type'], $cached['expires_at']);
    }

    /** @param list<string> $scopes @return list<string> */
    private static function normalizeScopes(array $scopes): array
    {
        if (! array_is_list($scopes) || $scopes === []) {
            throw new InvalidArgumentException('At least one service scope must be requested.');
        }

        $normalized = [];
        foreach ($scopes as $scope) {
            if (! is_string($scope)) {
                throw new InvalidArgumentException('Service scopes must be strings.');
            }
            $scope = trim($scope);
            if ($scope === '' || strlen($scope) > 128 || preg_match('/^[A-Za-z0-9:._-]+$/D', $scope) !== 1) {
                throw new InvalidArgumentException('A requested service scope is invalid.');
            }
            $normalized[] = $scope;
        }

        $normalized = array_values(array_unique($normalized));
        sort($normalized, SORT_STRING);

        return $normalized;
    }

    /** @param list<string> $scopes */
    private function assertConfiguration(string $audience, array $scopes): void
    {
        $parts = parse_url($this->tokenEndpoint);
        if (
            $this->clientId === ''
            || $this->clientSecret === ''
            || $audience === ''
            || $scopes === []
            || ! is_array($parts)
            || ! ServiceEndpoint::allows($this->tokenEndpoint)
            || ! isset($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || preg_match('#(^|/)\.\.?(/|$)#', rawurldecode((string) ($parts['path'] ?? ''))) === 1
            || str_contains($this->clientId, ':')
            || strlen($this->clientId) > 128
            || strlen($this->clientSecret) > 4096
            || strlen($audience) > 128
            || count($scopes) > 64
            || $this->timeoutSeconds < 1
            || $this->connectTimeoutSeconds < 1
            || $this->connectTimeoutSeconds > $this->timeoutSeconds
            || $this->clockSkewSeconds < 0
            || $this->maxTtlSeconds <= $this->clockSkewSeconds
        ) {
            throw new ServiceTokenAcquisitionException('Core service-client configuration is incomplete or invalid.');
        }
    }
}
