<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\DTO;

use Ak279642\LaravelInfrastructure\Http\Client\TransportResponse;

final readonly class CoreApiResponse
{
    /** @param array<string, mixed> $errors */
    public function __construct(
        public int $statusCode,
        public bool $success,
        public string $message,
        public mixed $data,
        public array $errors = [],
        public ?string $errorCode = null,
        public ?string $correlationId = null,
    ) {}

    public static function fromTransportResponse(
        TransportResponse $response,
        string $correlationHeader = 'X-Request-ID',
        ?string $fallbackCorrelationId = null
    ): self
    {
        $payload = $response->json();

        if ($payload === null || ! is_bool($payload['success'] ?? null)) {
            return new self(
                statusCode: $response->statusCode,
                success: false,
                message: 'Core returned a response that does not match the service API contract.',
                data: null,
                errors: [],
                errorCode: 'CORE_INVALID_RESPONSE',
                correlationId: $response->header($correlationHeader) ?? $fallbackCorrelationId,
            );
        }

        $message = $payload['message'] ?? '';
        $errors = $payload['errors'] ?? [];
        $errorCode = $payload['error_code'] ?? null;

        return new self(
            statusCode: $response->statusCode,
            success: $payload['success'],
            message: is_string($message)
                ? (function_exists('mb_substr') ? mb_substr($message, 0, 500, 'UTF-8') : substr($message, 0, 500))
                : '',
            data: $payload['data'] ?? null,
            errors: is_array($errors) ? $errors : [],
            errorCode: is_string($errorCode)
                ? (function_exists('mb_substr') ? mb_substr($errorCode, 0, 128, 'UTF-8') : substr($errorCode, 0, 128))
                : null,
            correlationId: $response->header($correlationHeader) ?? $fallbackCorrelationId,
        );
    }
}
