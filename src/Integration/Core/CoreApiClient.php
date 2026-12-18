<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Integration\Core;

use Ak279642\LaravelInfrastructure\Contracts\HttpTransport;
use Ak279642\LaravelInfrastructure\Contracts\ServiceAccessTokenProvider;
use Ak279642\LaravelInfrastructure\DTO\CoreApiResponse;
use Ak279642\LaravelInfrastructure\Exceptions\CoreApiException;
use Ak279642\LaravelInfrastructure\Http\Client\TransportException;
use Ak279642\LaravelInfrastructure\Http\Client\ServiceEndpoint;
use Ak279642\LaravelInfrastructure\Http\Client\TransportRequest;
use Ak279642\LaravelInfrastructure\Logging\CorrelationId;
use InvalidArgumentException;

/** Authenticated, scope-limited HTTP client for the Core service. */
final class CoreApiClient
{
    /** @param list<string> $allowedScopes */
    public function __construct(
        private readonly HttpTransport $transport,
        private readonly ServiceAccessTokenProvider $tokens,
        private readonly string $baseUrl,
        private readonly string $audience,
        private readonly array $allowedScopes,
        private readonly int $timeoutSeconds = 8,
        private readonly int $connectTimeoutSeconds = 3,
        private readonly int $maxAttempts = 2,
        private readonly int $retryDelayMilliseconds = 100,
        private readonly string $correlationHeader = 'X-Request-ID',
    ) {}

    /**
     * @param  list<string>  $requiredScopes
     * @param  array<string, scalar|array|null>  $query
     * @param  array<string, mixed>|null  $json
     */
    public function request(
        string $method,
        string $path,
        array $requiredScopes,
        array $query = [],
        ?array $json = null,
        ?string $idempotencyKey = null,
    ): CoreApiResponse {
        $method = strtoupper(trim($method));
        $this->validateRequest($method, $path, $requiredScopes, $idempotencyKey);

        $scopes = array_values(array_unique($requiredScopes));
        sort($scopes, SORT_STRING);
        $token = $this->tokens->getAccessToken($this->audience, $scopes);
        if (! $token->isUsable()) {
            $this->tokens->forgetAccessToken($this->audience, $scopes);
            throw new CoreApiException('Core service access token is expired or invalid.', 0, 'CORE_TOKEN_INVALID');
        }

        $correlationId = CorrelationId::current();
        if ($correlationId === null || ! CorrelationId::isValid($correlationId)) {
            $correlationId = bin2hex(random_bytes(16));
        }

        $headers = [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer '.$token->accessToken,
            $this->correlationHeader => $correlationId,
        ];
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        $request = new TransportRequest(
            method: $method,
            url: rtrim($this->baseUrl, '/').'/'.ltrim($path, '/'),
            headers: $headers,
            query: $query,
            json: $json,
            timeoutSeconds: $this->timeoutSeconds,
            connectTimeoutSeconds: $this->connectTimeoutSeconds,
            verifyTls: true,
        );

        $retryableOperation = in_array($method, ['GET', 'HEAD'], true) || $idempotencyKey !== null;
        $attempts = $retryableOperation ? max(1, min(3, $this->maxAttempts)) : 1;
        $lastTransportException = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $transportResponse = $this->transport->send($request);
            } catch (TransportException $exception) {
                $lastTransportException = $exception;
                if ($attempt < $attempts) {
                    $this->delayBeforeRetry($attempt);

                    continue;
                }

                throw new CoreApiException(
                    'Core service could not be reached.',
                    0,
                    'CORE_TRANSPORT_ERROR',
                    [],
                    $correlationId,
                    true,
                    $exception,
                );
            }

            if ($transportResponse->statusCode === 401) {
                $this->tokens->forgetAccessToken($this->audience, $scopes);
            }

            if ($this->isRetryableStatus($transportResponse->statusCode) && $attempt < $attempts) {
                $this->delayBeforeRetry($attempt);

                continue;
            }

            $response = CoreApiResponse::fromTransportResponse($transportResponse, $this->correlationHeader, $correlationId);
            if (! $transportResponse->isSuccessful() || ! $response->success) {
                $message = $response->message !== '' ? $response->message : 'Core service request failed.';
                throw new CoreApiException(
                    $message,
                    $response->statusCode,
                    $response->errorCode,
                    $response->errors,
                    $response->correlationId ?? $correlationId,
                    $this->isRetryableStatus($response->statusCode),
                );
            }

            return $response;
        }

        // The loop either returns or throws; this is a defensive unreachable branch.
        throw new CoreApiException(
            'Core service could not be reached.',
            0,
            'CORE_TRANSPORT_ERROR',
            [],
            $correlationId,
            true,
            $lastTransportException,
        );
    }

    /** @param list<string> $requiredScopes */
    private function validateRequest(string $method, string $path, array $requiredScopes, ?string $idempotencyKey): void
    {
        if (! in_array($method, [
            'GET',
            'HEAD',
            'POST',
            'PUT',
            'PATCH',
            'DELETE'
        ], true)) {
            throw new InvalidArgumentException('Unsupported Core API HTTP method.');
        }

        $base = parse_url($this->baseUrl);
        if (
            ! is_array($base)
            || ! ServiceEndpoint::allows($this->baseUrl)
            || ! isset($base['host'])
            || isset($base['user'])
            || isset($base['pass'])
            || isset($base['query'])
            || isset($base['fragment'])
            || preg_match('#(^|/)\.\.?(/|$)#', rawurldecode((string) ($base['path'] ?? ''))) === 1
            || $this->audience === ''
        ) {
            throw new InvalidArgumentException('Configure a service audience and an absolute HTTPS base URL or local loopback HTTP URL.');
        }

        if (
            $path === ''
            || str_starts_with($path, '//')
            || str_contains($path, '?')
            || str_contains($path, '#')
            || preg_match('#(^|/)\.\.?(/|$)#', $path) === 1
            || preg_match('~^[A-Za-z0-9_./{}-]+$~D', $path) !== 1
        ) {
            throw new InvalidArgumentException('Core API path must be a relative service path without traversal or query syntax.');
        }

        if (! array_is_list($requiredScopes) || $requiredScopes === []) {
            throw new InvalidArgumentException('Every Core API operation must declare at least one required scope.');
        }

        $allowed = array_fill_keys($this->allowedScopes, true);
        foreach ($requiredScopes as $scope) {
            if (! is_string($scope) || preg_match('/^[A-Za-z0-9:._-]{1,128}$/D', $scope) !== 1 || ! isset($allowed[$scope])) {
                throw new InvalidArgumentException('Core API operation requested a scope not allowed for this service client.');
            }
        }

        if ($idempotencyKey !== null && preg_match('/^[A-Za-z0-9._:-]{8,128}$/D', $idempotencyKey) !== 1) {
            throw new InvalidArgumentException('Idempotency key must be 8 to 128 safe characters.');
        }

        if (
            $this->timeoutSeconds < 1
            || $this->timeoutSeconds > 60
            || $this->connectTimeoutSeconds < 1
            || $this->connectTimeoutSeconds > $this->timeoutSeconds
            || $this->maxAttempts < 1
            || $this->maxAttempts > 3
            || $this->retryDelayMilliseconds < 0
            || $this->retryDelayMilliseconds > 5000
        ) {
            throw new InvalidArgumentException('Core API client timeout or retry configuration is invalid.');
        }
    }

    private function isRetryableStatus(int $status): bool
    {
        return in_array($status, [
            408,
            429,
            502,
            503,
            504
        ], true);
    }

    private function delayBeforeRetry(int $attempt): void
    {
        if ($this->retryDelayMilliseconds === 0) {
            return;
        }

        $delay = min(2000, $this->retryDelayMilliseconds * (2 ** max(0, $attempt - 1)));
        usleep($delay * 1000);
    }
}
