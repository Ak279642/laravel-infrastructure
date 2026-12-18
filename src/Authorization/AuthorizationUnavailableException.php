<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Authorization;

use RuntimeException;
use Throwable;

final class AuthorizationUnavailableException extends RuntimeException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('Authorization state is unavailable.', 0, $previous);
    }
}
