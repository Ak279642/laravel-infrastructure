<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Exceptions;

use RuntimeException;
use Throwable;

final class ServiceTokenAcquisitionException extends RuntimeException
{
    public function __construct(string $message = 'A service access token could not be acquired.', ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
