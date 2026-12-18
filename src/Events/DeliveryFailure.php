<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Events;

use InvalidArgumentException;
use RuntimeException;

/** Do not include raw response bodies, credentials or payloads in the failure code. */
final class DeliveryFailure extends RuntimeException
{
    public function __construct(public readonly string $failureCode, public readonly bool $retryable = true)
    {
        if (preg_match('/^[A-Z0-9_]{1,64}$/D', $failureCode) !== 1) {
            throw new InvalidArgumentException('Invalid delivery failure code.');
        }
        parent::__construct($failureCode);
    }
}
