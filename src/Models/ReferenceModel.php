<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Models;

use Ak279642\LaravelInfrastructure\Database\Exceptions\ReadOnlyReferenceModelException;
use Ak279642\LaravelInfrastructure\Database\MigrationConnectionGuard;
use Ak279642\LaravelInfrastructure\Database\SqlTableReferences;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Base class for models that represent data owned by another service.
 *
 * Use a read-only connection or a qualified foreign table on a guarded link.
 */
abstract class ReferenceModel extends Model
{
    protected $guarded = ['*'];

    public function getConnectionName(): ?string
    {
        if (count(SqlTableReferences::parts($this->getTable())) > 1) {
            // Laravel can inherit the parent's connection for an eager load.
            return parent::getConnectionName();
        }
        $name = parent::getConnectionName()
            ?: config('laravel-infrastructure.database.reference_connection');

        if (! is_string($name) || trim($name) === '') {
            throw new LogicException('A read-only reference model requires a database connection name.');
        }

        $name = trim($name);

        if (! in_array(
            $name,
            (array) config('laravel-infrastructure.database.reference_connections', []),
            true,
        )) {
            throw new LogicException(
                "Reference model connection [{$name}] must be listed in "
                .'laravel-infrastructure.database.reference_connections.',
            );
        }

        return $name;
    }

    public function getConnection()
    {
        $connection = parent::getConnection();
        if (
            count(SqlTableReferences::parts($this->getTable())) > 1
            && ! in_array(
                $connection->getName(),
                (array) config('laravel-infrastructure.database.reference_connections', []),
                true
            )
        ) {
            $guard = app(MigrationConnectionGuard::class);
            if (MigrationConnectionGuard::ownsTable($connection, $this->getTable()) || ! $guard->guardsQualifiedWrites()) {
                throw new LogicException('A qualified reference model requires a foreign table and the qualified write guard.');
            }
            $guard->registerConnection($connection);
        }

        return $connection;
    }

    public function save(array $options = []): bool
    {
        throw ReadOnlyReferenceModelException::blocked(static::class, 'save');
    }

    public function delete(): ?bool
    {
        throw ReadOnlyReferenceModelException::blocked(static::class, 'delete');
    }

    protected function performInsert(Builder $query): bool
    {
        throw ReadOnlyReferenceModelException::blocked(static::class, 'insert');
    }

    protected function performUpdate(Builder $query): bool
    {
        throw ReadOnlyReferenceModelException::blocked(static::class, 'update');
    }

    protected function performDeleteOnModel(): void
    {
        throw ReadOnlyReferenceModelException::blocked(static::class, 'delete');
    }
}
