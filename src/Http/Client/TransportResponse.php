<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Http\Client;

use JsonException;

final readonly class TransportResponse
{
    /** @param array<string, mixed> $headers */
    public function __construct(
        public int $statusCode,
        public array $headers,
        public string $body,
    ) {}

    public function isSuccessful(): bool
    {
        return $this->statusCode >= 200 && $this->statusCode < 300;
    }

    public function header(string $name): ?string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp((string) $key, $name) !== 0) {
                continue;
            }

            if (is_array($value)) {
                $value = $value[0] ?? null;
            }

            return is_scalar($value) ? (string) $value : null;
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public function json(): ?array
    {
        try {
            $decoded = json_decode($this->body, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }
}
