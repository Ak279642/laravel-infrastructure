<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Exceptions;

use RuntimeException;
use Throwable;

final class CoreApiException extends RuntimeException
{
    /** @param array<string, mixed> $errors */
    public function __construct(
        string $message,
        private readonly int $statusCode,
        private readonly ?string $errorCode = null,
        private readonly array $errors = [],
        private readonly ?string $correlationId = null,
        private readonly bool $retryable = false,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    public function errorCode(): ?string
    {
        return $this->errorCode;
    }

    /** @return array<string, mixed> */
    public function errors(): array
    {
        return $this->errors;
    }

    public function correlationId(): ?string
    {
        return $this->correlationId;
    }

    public function isRetryable(): bool
    {
        return $this->retryable;
    }
}
