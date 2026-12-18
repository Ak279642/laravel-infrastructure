<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Http\Client;

use RuntimeException;
use Throwable;

final class TransportException extends RuntimeException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('The remote service could not be reached.', 0, $previous);
    }
}
