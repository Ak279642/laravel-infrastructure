<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Database;

use Ak279642\LaravelInfrastructure\Cache\SqlCacheDependency;
use Ak279642\LaravelInfrastructure\Database\Exceptions\ForeignServiceBoundaryException;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use WeakMap;

/**
 * Blocks schema-changing and multi-statement SQL on every connection not explicitly owned by the
 * current service. Hooks run before Laravel sends the SQL to the database.
 */
final class MigrationConnectionGuard
{
    /** @var WeakMap<Connection, true> */
    private WeakMap $registeredConnections;

    /** @var list<string>|null */
    private ?array $ownedConnections = null;

    public function __construct(private readonly DatabaseManager $database)
    {
        $this->registeredConnections = new WeakMap;
    }

    public function register(): void
    {
        if (! (bool) config('laravel-infrastructure.database.migration_guard.enabled', false)) {
            // The provider already registers new connections through ConnectionEstablished.
            // Also guard connections created before that listener was installed.
            if ($this->guardsQualifiedWrites()) {
                foreach ($this->database->getConnections() as $connection) {
                    $this->registerConnection($connection);
                }
            }

            return;
        }

        $connections = (array) config('database.connections', []);
        $owned = $this->ownedConnections();

        if ($owned === []) {
            throw new LogicException(
                'MigrationConnectionGuard is enabled but no owned_connections or service_connection is configured.',
            );
        }

        foreach ($owned as $name) {
            if (
                ! is_array($connections[$name] ?? null)
                || ! is_string($connections[$name]['driver'] ?? null)
                || $connections[$name]['driver'] === ''
            ) {
                throw new LogicException(
                    "MigrationConnectionGuard owns [{$name}], but that connection is not configured "
                    .'in database.connections.',
                );
            }
        }

        foreach (array_keys($connections) as $name) {
            $this->registerConnection($this->database->connection((string) $name));
        }
    }

    public function registerConnection(Connection $connection): void
    {
        if (
            ! $this->guardsQualifiedWrites()
            && ! (bool) config('laravel-infrastructure.database.migration_guard.enabled', false)
        ) {
            return;
        }

        if (isset($this->registeredConnections[$connection])) {
            return;
        }

        $connection->beforeExecuting(function (
            string $query,
            array $bindings,
            Connection $executingConnection,
        ): void {
            $name = (string) ($executingConnection->getName() ?? '');
            $owned = $this->ownedConnections();
            if (
                (bool) config('laravel-infrastructure.database.migration_guard.enabled', false)
                && SqlStatement::requiresOwnedConnection($query)
                && ! in_array($name, $owned, true)
            ) {
                throw ForeignServiceBoundaryException::blocked($name, $owned);
            }
            if ($this->guardsQualifiedWrites() && $this->hasForeignWriteTarget($executingConnection, $query)) {
                throw new ForeignServiceBoundaryException("A write with a foreign or ambiguous database qualifier was blocked on connection [{$name}].");
            }
        });

        $this->registeredConnections[$connection] = true;
    }

    /**
     * @return list<string>
     */
    public function ownedConnections(): array
    {
        if ($this->ownedConnections !== null) {
            return $this->ownedConnections;
        }

        $connections = (array) config('laravel-infrastructure.database.owned_connections', []);
        $serviceConnection = config('laravel-infrastructure.database.service_connection');

        if (is_string($serviceConnection) && trim($serviceConnection) !== '') {
            $connections[] = trim($serviceConnection);
        }

        $connections = array_values(array_unique(array_map(
            'trim',
            array_filter(
                $connections,
                static fn (mixed $name): bool => is_string($name) && trim($name) !== '',
            ),
        )));

        $this->ownedConnections = $connections;

        return $this->ownedConnections;
    }

    public function guardsQualifiedWrites(): bool
    {
        return (bool) config('laravel-infrastructure.database.qualified_write_guard', false)
            || config('laravel-infrastructure.database.cache_qualified_identities', []) !== []
            || config('laravel-infrastructure.database.scoped_write_tables', []) !== [];
    }

    private function hasForeignWriteTarget(Connection $connection, string $query): bool
    {
        if (SqlStatement::isReadOnly($query)) {
            return false;
        }
        $limited = config('laravel-infrastructure.database.scoped_write_tables', [])[$connection->getName()] ?? null;
        if ($limited !== null) {
            // A scoped maintenance connection can lock/mutate only reviewed tables.
            // Never permit DDL, multi-statements or unclassified writes on it.
            if (SqlStatement::requiresOwnedConnection($query)) {
                return true;
            }
            $targets = SqlStatement::verb($query) === 'SELECT'
                ? SqlTableReferences::nonReadOnlySelectTables($query, false)
                : SqlCacheDependency::writeTables($query, $connection->getDriverName());
            if (! is_array($targets) || $targets === []) {
                return true;
            }
            foreach ($targets as $target) {
                $parts = SqlTableReferences::parts($target);
                $schema = count($parts) === 1 ? $connection->getDatabaseName() : ($parts[0] ?? null);
                $table = end($parts);
                if (count($parts) > 2 || ! in_array($table, $limited[$schema] ?? [], true)) {
                    return true;
                }
            }
            return false;
        }
        $tokens = SqlTableReferences::tokens($query);
        $verb = strtoupper($tokens[0] ?? '');
        $setting = strtoupper($tokens[1] ?? '');
        if (
            $tokens === null
            || in_array($verb, [
                'USE',
                'ATTACH',
                'DETACH',
                'RESET',
                'DISCARD'
            ], true)
            || ($verb === 'SET' && in_array($setting, [
                'LOCAL',
                'SESSION',
                'SCHEMA',
                'SEARCH_PATH',
                'ROLE'
            ], true))
        ) {
            return true;
        }
        // Locking SELECT is not a read-only operation. Never lock another service's rows.
        if (SqlStatement::verb($query) === 'SELECT') {
            $tables = SqlTableReferences::nonReadOnlySelectTables($query, $connection->getDriverName() === 'pgsql');
            if ($tables === null) {
                return true;
            }
            foreach ($tables as $table) {
                if (! self::ownsTable($connection, $table)) {
                    return true;
                }
            }
        }
        if (
            ! SqlStatement::isMutating($query)
            && ! SqlStatement::requiresOwnedConnection($query)
            && ! in_array($verb, ['COPY', 'LOAD'], true)
        ) {
            return false;
        }
        $targets = SqlCacheDependency::writeTables($query, $connection->getDriverName()) ?? [];
        if ($targets !== []) {
            foreach ($targets as $table) {
                if (! self::ownsTable($connection, $table)) {
                    return true;
                }
            }

            return false;
        }
        // Complex mutations can target more than their first table.
        foreach ($tokens as $index => $token) {
            if ($token !== '.' || $index === 0) {
                continue;
            }
            $start = $index - 1;
            $parts = SqlTableReferences::name($tokens, $start, $connection->getDriverName() === 'pgsql');
            if (count($parts) > 1 && ! self::ownsTable($connection, SqlTableReferences::qualified($parts))) {
                return true;
            }
        }

        return false;
    }

    public static function ownsTable(Connection $connection, string $table): bool
    {
        $parts = SqlTableReferences::parts($table);
        $local = match ($connection->getDriverName()) {
            'mysql',
            'mariadb' => $connection->getDatabaseName(),
            'pgsql' => SqlCacheDependency::defaultSchema($connection),
            'sqlite' => 'main',
            default => null,
        };

        return (count($parts) === 1 && ($connection->getDriverName() !== 'pgsql' || $local !== null))
            || (count($parts) === 2 && $parts[0] === $local);
    }

    public static function requiresOwnedConnection(string $query): bool
    {
        return SqlStatement::requiresOwnedConnection($query);
    }
}
