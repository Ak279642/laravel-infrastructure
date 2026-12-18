<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Database\Exceptions;

use RuntimeException;

final class ForeignServiceBoundaryException extends RuntimeException
{
    public static function blocked(string $connection, array $ownedConnections): self
    {
        return new self(sprintf(
            'Schema changes and multi-statement SQL are blocked on non-owned database connection [%s]. Owned service connections: [%s].',
            $connection !== '' ? $connection : '[default]',
            implode(', ', $ownedConnections),
        ));
    }
}
