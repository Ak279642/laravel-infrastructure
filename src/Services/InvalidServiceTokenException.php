<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Services;

use RuntimeException;

final class InvalidServiceTokenException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The service token is invalid or expired.');
    }
}
