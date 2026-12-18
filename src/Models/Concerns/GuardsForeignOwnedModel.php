<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Models\Concerns;

use Ak279642\LaravelInfrastructure\Database\Exceptions\ReadOnlyReferenceModelException;
use Ak279642\LaravelInfrastructure\Database\MigrationConnectionGuard;
use Ak279642\LaravelInfrastructure\Database\ReadOnlyConnectionGuard;
use LogicException;

/** For a model that is locally owned before a service split and a reference after it. */
trait GuardsForeignOwnedModel
{
    abstract protected function isForeignOwnedReference(): bool;

    public function save(array $options = [])
    {
        $this->assertLocalOwnership('save');

        return parent::save($options);
    }

    public function delete()
    {
        $this->assertLocalOwnership('delete');

        return parent::delete();
    }

    public function getConnection()
    {
        $connection = parent::getConnection();
        if (! $this->isForeignOwnedReference()) {
            return $connection;
        }

        $readOnly = app(ReadOnlyConnectionGuard::class);
        if (in_array($connection->getName(), $readOnly->referenceConnections(), true)) {
            $readOnly->registerConnection($connection);

            return $connection;
        }

        $guard = app(MigrationConnectionGuard::class);
        if (! $guard->guardsQualifiedWrites() || MigrationConnectionGuard::ownsTable($connection, $this->getTable())) {
            throw new LogicException('A foreign-owned model requires a guarded foreign table or a read-only connection.');
        }
        $guard->registerConnection($connection);

        return $connection;
    }

    private function assertLocalOwnership(string $operation): void
    {
        if ($this->isForeignOwnedReference()) {
            throw ReadOnlyReferenceModelException::blocked(static::class, $operation);
        }
    }
}
