<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Http\Client;

use InvalidArgumentException;

final readonly class TransportRequest
{
    public string $method;

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, scalar|array|null>  $query
     * @param  array<string, mixed>|null  $json
     * @param  array<string, scalar|array|null>|null  $form
     */
    public function __construct(
        string $method,
        public string $url,
        public array $headers = [],
        public array $query = [],
        public ?array $json = null,
        public ?array $form = null,
        public int $timeoutSeconds = 5,
        public int $connectTimeoutSeconds = 2,
        public bool $verifyTls = true,
    ) {
        $method = strtoupper(trim($method));
        if (! in_array($method, [
            'GET',
            'HEAD',
            'POST',
            'PUT',
            'PATCH',
            'DELETE'
        ], true)) {
            throw new InvalidArgumentException('Unsupported HTTP method for service communication.');
        }
        $this->method = $method;

        if (! $verifyTls) {
            throw new InvalidArgumentException('TLS certificate verification is required for service communication.');
        }

        $parts = parse_url($url);
        $decodedPath = is_array($parts) ? rawurldecode((string) ($parts['path'] ?? '')) : '';
        if (
            ! is_array($parts)
            || ! ServiceEndpoint::allows($url)
            || ! isset($parts['host'])
            || preg_match('#(^|/)\.\.?(/|$)#', $decodedPath) === 1
            || str_contains($decodedPath, '\\')
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['fragment'])
        ) {
            throw new InvalidArgumentException('Use an absolute HTTPS service URL or a loopback HTTP URL in local development.');
        }

        if ($json !== null && $form !== null) {
            throw new InvalidArgumentException('A service HTTP request cannot contain both JSON and form bodies.');
        }

        if ($timeoutSeconds < 1 || $timeoutSeconds > 60 || $connectTimeoutSeconds < 1 || $connectTimeoutSeconds > $timeoutSeconds) {
            throw new InvalidArgumentException('Service HTTP timeouts are outside the supported bounds.');
        }

        foreach ($headers as $name => $value) {
            if (
                ! is_string($name)
                || trim($name) === ''
                || preg_match('/^[A-Za-z0-9-]+$/D', $name) !== 1
                || ! is_string($value)
                || preg_match('/[\x00-\x1f\x7f]/', $value) === 1
            ) {
                throw new InvalidArgumentException('Service HTTP request contains an invalid header.');
            }
        }
    }
}
