<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Database\Exceptions;

use LogicException;

final class ReadOnlyReferenceModelException extends LogicException
{
    public static function blocked(string $model, string $operation): self
    {
        return new self(sprintf(
            'Cannot %s read-only reference model [%s]. Use the owning service SDK/API for writes.',
            $operation,
            $model,
        ));
    }
}
