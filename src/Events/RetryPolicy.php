<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Events;

use InvalidArgumentException;

final readonly class RetryPolicy
{
    public function __construct(
        public int $maxAttempts = 8,
        public int $baseDelaySeconds = 5,
        public int $maxDelaySeconds = 900,
        public int $leaseSeconds = 120,
    ) {
        if (
            $maxAttempts < 1
            || $maxAttempts > 30
            || $baseDelaySeconds < 1
            || $maxDelaySeconds < $baseDelaySeconds
            || $maxDelaySeconds > 86400
            || $leaseSeconds < 1
            || $leaseSeconds > 3600
        ) {
            throw new InvalidArgumentException('Invalid event retry policy.');
        }
    }

    public function delay(int $attempt): int
    {
        if ($attempt < 1) {
            throw new InvalidArgumentException('Attempt must be positive.');
        }

        return (int) min($this->maxDelaySeconds, $this->baseDelaySeconds * 2 ** min($attempt - 1, 30));
    }
}
