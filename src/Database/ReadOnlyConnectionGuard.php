<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Database;

use Ak279642\LaravelInfrastructure\Database\Exceptions\ReadOnlyConnectionException;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use WeakMap;

/**
 * Blocks non-read queries on explicitly configured reference connections.
 */
final class ReadOnlyConnectionGuard
{
    /** @var WeakMap<Connection, true> */
    private WeakMap $registeredConnections;

    public function __construct(private readonly DatabaseManager $database)
    {
        $this->registeredConnections = new WeakMap;
    }

    public function register(): void
    {
        $referenceConnections = $this->referenceConnections();

        if ($referenceConnections === []) {
            return;
        }

        $ownedConnections = (array) config('laravel-infrastructure.database.owned_connections', []);
        $serviceConnection = config('laravel-infrastructure.database.service_connection');
        if (is_string($serviceConnection) && trim($serviceConnection) !== '') {
            $ownedConnections[] = trim($serviceConnection);
        }
        $ownedConnections = array_values(array_unique(array_map(
            'trim',
            array_filter(
                $ownedConnections,
                static fn (mixed $name): bool => is_string($name) && trim($name) !== '',
            ),
        )));

        $overlap = array_values(array_intersect($referenceConnections, $ownedConnections));
        if ($overlap !== []) {
            throw new LogicException(
                'A database connection cannot be both service-owned and read-only: '.implode(', ', $overlap).'.',
            );
        }

        $connections = (array) config('database.connections', []);

        foreach ($referenceConnections as $name) {
            if (
                ! is_array($connections[$name] ?? null)
                || ! is_string($connections[$name]['driver'] ?? null)
                || $connections[$name]['driver'] === ''
            ) {
                throw new LogicException(
                    "Read-only reference connection [{$name}] is not configured in database.connections.",
                );
            }

            $this->registerConnection($this->database->connection($name));
        }
    }

    public function registerConnection(Connection $connection): void
    {
        $name = (string) ($connection->getName() ?? '');

        if (! in_array($name, $this->referenceConnections(), true)) {
            throw new LogicException(
                "Connection [{$name}] is not listed in laravel-infrastructure.database.reference_connections.",
            );
        }

        if (isset($this->registeredConnections[$connection])) {
            return;
        }

        $connection->beforeExecuting(function (
            string $query,
            array $bindings,
            Connection $executingConnection,
        ): void {
            if (! SqlStatement::isReadOnly($query)) {
                throw ReadOnlyConnectionException::blocked(
                    (string) ($executingConnection->getName() ?? ''),
                );
            }
        });

        $this->registeredConnections[$connection] = true;
    }

    /**
     * @return list<string>
     */
    public function referenceConnections(): array
    {
        $connections = (array) config('laravel-infrastructure.database.reference_connections', []);

        return array_values(array_unique(array_map(
            'trim',
            array_filter(
                $connections,
                static fn (mixed $name): bool => is_string($name) && trim($name) !== '',
            ),
        )));
    }

    public static function isReadOnlyStatement(string $query): bool
    {
        return SqlStatement::isReadOnly($query);
    }
}
