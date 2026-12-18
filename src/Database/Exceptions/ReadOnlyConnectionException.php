<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Database\Exceptions;

use RuntimeException;

final class ReadOnlyConnectionException extends RuntimeException
{
    public static function blocked(string $connection): self
    {
        return new self(sprintf(
            'Write statements are blocked on read-only reference connection [%s].',
            $connection !== '' ? $connection : '[unknown]',
        ));
    }
}
