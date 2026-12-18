<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Cache;

use Ak279642\LaravelInfrastructure\Database\SqlStatement;
use Ak279642\LaravelInfrastructure\Database\SqlTableReferences;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ConfigurationUrlParser;
use InvalidArgumentException;

/** Compile SQL dependency tags without executing any SQL. */
final class SqlCacheDependency
{
    public static function databaseTag(Connection $connection): string
    {
        $identity = self::configuredIdentity($connection);
        if ($identity !== null) {
            return self::sharedDatabaseTag($identity);
        }

        return CacheKey::make('infra:db', [
            'connection' => $connection->getDatabaseName() === ':memory:' ? $connection->getName() : null,
            'driver' => $connection->getDriverName(),
            'host' => $connection->getConfig('host'),
            'port' => $connection->getConfig('port'),
            'socket' => $connection->getConfig('unix_socket'),
            'database' => $connection->getDatabaseName(),
        ]);
    }

    public static function configuredIdentity(Connection $connection): ?string
    {
        $identities = self::mappings('cache_identities');
        $identity = $identities[$connection->getName()] ?? null;
        // Connection aliases on a verifiably identical MySQL/PostgreSQL
        // endpoint share the identity even when only one alias is mapped.
        if (in_array($connection->getDriverName(), ['mysql', 'mariadb', 'pgsql'], true)) {
            foreach ($identities as $name => $candidate) {
                $config = ((array) config('database.connections', []))[$name] ?? null;
                if (! is_array($config)) {
                    continue;
                }
                $parsed = (new ConfigurationUrlParser)->parseConfiguration($config);
                if (! self::sameDatabase($connection, $parsed)) {
                    continue;
                }
                if ($identity !== null && $identity !== $candidate) {
                    throw new InvalidArgumentException('Conflicting cache identities for the same physical database.');
                }
                $identity = $candidate;
            }
        }

        return $identity;
    }

    private static function sameDatabase(Connection $connection, array $config): bool
    {
        $driver = $connection->getDriverName();
        $port = $driver === 'pgsql' ? 5432 : 3306;

        return $connection->getDatabaseName() === ($config['database'] ?? null)
            && ($driver !== 'pgsql' || self::defaultSchema($connection) === self::schemaFromConfig(
            $config['search_path'] ?? $config['schema'] ?? 'public',
        ))
            && (
            in_array($driver, ['mysql', 'mariadb'], true)
                ? in_array($config['driver'] ?? null, ['mysql', 'mariadb'], true)
                : $driver === ($config['driver'] ?? null)
        )
            && $connection->getConfig('host') === ($config['host'] ?? null)
            && (string) ($connection->getConfig('port') ?? $port) === (string) ($config['port'] ?? $port)
            && ($connection->getConfig('unix_socket') ?? '') === ($config['unix_socket'] ?? '')
            && ($connection->getConfig('write') ?? []) === ($config['write'] ?? [])
            && ($connection->getConfig('read') ?? []) === ($config['read'] ?? []);
    }

    private static function mappings(string $key): array
    {
        $mappings = config('laravel-infrastructure.database.'.$key, []);
        if (! is_array($mappings)) {
            throw new InvalidArgumentException("Database cache mapping [{$key}] must be an array.");
        }
        if ($key === 'cache_qualified_identities') {
            foreach ($mappings as $qualifiers) {
                if (! is_array($qualifiers)) {
                    throw new InvalidArgumentException('Qualified cache identities must be mapped per connection.');
                }
                foreach ($qualifiers as $qualifier => $identity) {
                    if (! is_string($qualifier) || $qualifier === '' || ! is_string($identity)) {
                        throw new InvalidArgumentException('A qualified cache mapping requires a qualifier and identity.');
                    }
                    self::sharedDatabaseTag($identity);
                }
            }
        } else {
            foreach ($mappings as $identity) {
                if (! is_string($identity)) {
                    throw new InvalidArgumentException('A shared database cache identity must be a string.');
                }
                self::sharedDatabaseTag($identity);
            }
        }

        return $mappings;
    }

    public static function validateMappings(): void
    {
        $aliases = self::mappings('cache_identities');
        $qualified = self::mappings('cache_qualified_identities');
        $parser = new ConfigurationUrlParser;
        $connections = (array) config('database.connections', []);
        foreach ($qualified as $name => $mapping) {
            if (! is_array($connections[$name] ?? null)) {
                continue;
            }
            $connection = $parser->parseConfiguration($connections[$name]);
            if (! in_array($connection['driver'] ?? null, ['mysql', 'mariadb'], true)) {
                continue;
            }
            $default = $connection['database'] ?? '';
            if (count($mapping) !== count(array_unique($mapping))) {
                throw new InvalidArgumentException("Distinct physical databases on [{$name}] must have distinct cache identities.");
            }
            foreach ($mapping as $database => $identity) {
                if (isset($aliases[$name]) && (($database === $default) !== ($aliases[$name] === $identity))) {
                    throw new InvalidArgumentException("Conflicting default and qualified database cache identities on [{$name}].");
                }
            }
        }
    }

    /** @return array{database:string, table:string}|null */
    public static function resolve(Connection $connection, string $table): ?array
    {
        $parts = SqlTableReferences::parts($table);
        if ($parts === [] || count($parts) > 2) {
            return null;
        }
        $name = array_pop($parts);
        $qualifier = $parts[0] ?? null;
        $identity = self::configuredIdentity($connection);
        $driver = $connection->getDriverName();
        $qualified = self::mappings('cache_qualified_identities')[$connection->getName()] ?? [];

        if ($driver === 'pgsql') {
            $defaultSchema = self::defaultSchema($connection);
            $schema = $qualifier ?? $defaultSchema;
            if ($schema === null || ($schema !== $defaultSchema && ! isset($qualified[$schema]))) {
                return null;
            }
            $identity = $qualified[$schema] ?? $identity;
            $name = SqlTableReferences::qualified([$schema, $name]);
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            $local = $connection->getDatabaseName();
            if (isset($qualified[$local]) && $qualified[$local] !== $identity) {
                throw new InvalidArgumentException('The default database qualifier must use its connection cache identity.');
            }
            if ($qualifier !== null && $qualifier !== $local) {
                $foreign = $qualified[$qualifier] ?? null;
                if ($foreign === null || $foreign === $identity) {
                    return null;
                }
                $identity = $foreign;
            }
        } elseif ($qualifier !== null && ! ($driver === 'sqlite' && $qualifier === 'main')) {
            return null;
        }

        return [
            'database' => $identity === null ? self::databaseTag($connection) : self::sharedDatabaseTag($identity),
            'table' => $driver === 'pgsql' ? $name : SqlTableReferences::qualified([$name]),
        ];
    }

    public static function defaultSchema(Connection $connection): ?string
    {
        return self::schemaFromConfig($connection->getConfig('search_path') ?? $connection->getConfig('schema') ?? 'public');
    }

    private static function schemaFromConfig(mixed $path): ?string
    {
        $parts = is_string($path) ? SqlTableReferences::parts($path) : [];
        if (is_array($path) && count($path) === 1 && is_string(reset($path))) {
            $parts = SqlTableReferences::parts(reset($path));
        }

        return count($parts) === 1 && $parts[0] !== '$user' ? $parts[0] : null;
    }

    /** @return array<string, string> */
    public static function databaseIdentities(): array
    {
        $identities = [];
        foreach (self::mappings('cache_identities') as $identity) {
            $identities[self::sharedDatabaseTag($identity)] = $identity;
        }
        foreach (self::mappings('cache_qualified_identities') as $qualifiers) {
            foreach ($qualifiers as $identity) {
                $identities[self::sharedDatabaseTag($identity)] = $identity;
            }
        }

        return $identities;
    }

    public static function forTable(string $databaseIdentity, string $table): array
    {
        if (preg_match('/^[a-zA-Z_][\w$]*(?:\.[a-zA-Z_][\w$]*)?$/D', $table) !== 1) {
            throw new InvalidArgumentException('A valid physical table name is required.');
        }

        $databaseTag = self::sharedDatabaseTag($databaseIdentity);

        return [$databaseTag, self::resolvedTableTag($databaseTag, $table)];
    }

    private static function sharedDatabaseTag(string $identity): string
    {
        if (preg_match('/^[a-z0-9_-]+(?::[a-z0-9_-]+)*$/D', $identity) !== 1) {
            throw new InvalidArgumentException('A shared database cache identity must be a lowercase namespace.');
        }

        return CacheKey::make('infra:db:shared', ['identity' => $identity]);
    }

    public static function rowColumnTag(
        Connection $connection,
        string $table,
        string $column,
        string|int $value,
    ): string {
        return self::tableTag($connection, $table)
            .':column:'.strtolower($column).':'.hash('sha256', (string) $value);
    }

    /** @return list<string> */
    public static function affectedRowTags(Model $model): array
    {
        $connection = $model->getConnection();
        $table = self::physicalTable($connection, $model->getTable());
        $attributes = $model->getAttributes();
        $original = $model->getRawOriginal();
        $tags = [];

        foreach (SqlBoundReadPartitions::columns() as $column) {
            foreach ([$attributes[$column] ?? null, $original[$column] ?? null] as $value) {
                if (is_string($value) || is_int($value)) {
                    $tags[] = self::rowColumnTag($connection, $table, $column, $value);
                }
            }
        }

        return CacheTag::tags(...$tags);
    }

    public static function untrackedTableTag(Connection $connection, string $table): string
    {
        return self::tableTag($connection, $table).':untracked-write';
    }

    public static function unknownReadTag(Connection $connection): string
    {
        return self::databaseTag($connection).':unknown-read';
    }

    public static function tableTag(Connection $connection, string $table): string
    {
        $dependency = self::resolve($connection, $table);

        return $dependency === null
            ? SqlReadTracker::OPAQUE_CACHE_TAG
            : self::resolvedTableTag($dependency['database'], $dependency['table']);
    }

    public static function resolvedTableTag(string $databaseTag, string $table): string
    {
        return $databaseTag.':table:'.rawurlencode(strtolower($table));
    }

    public static function normalizeTable(string $table): string
    {
        $table = trim($table, " \t\r\n\x60\"[]");
        $parts = explode('.', $table);

        return strtolower(trim((string) end($parts), " \t\r\n\x60\"[]"));
    }

    public static function physicalTable(Connection $connection, string $table): string
    {
        $parts = SqlTableReferences::parts($table);
        if ($parts === []) {
            return $table;
        }
        $parts[count($parts) - 1] = $connection->getTablePrefix().$parts[count($parts) - 1];

        return SqlTableReferences::qualified($parts);
    }

    /** @return list<string> */
    public static function readTables(string $sql): array
    {
        return SqlTableReferences::reads($sql) ?? [];
    }

    /**
     * null = read/not tracked; [] = unknown write target (broad fallback).
     *
     * @return list<string>|null
     */
    public static function writeTables(string $sql, ?string $driver = null): ?array
    {
        if (SqlStatement::isReadOnly($sql)) {
            return null;
        }
        $tokens = SqlTableReferences::tokens($sql);
        $verb = strtoupper($tokens[0] ?? '');
        if ($verb === 'WITH' || in_array(SqlStatement::verb($sql), ['COPY', 'LOAD', 'PRAGMA'], true)) {
            return [];
        }
        if (! in_array($verb, [
            'INSERT',
            'REPLACE',
            'UPDATE',
            'DELETE',
            'TRUNCATE'
        ], true)) {
            return SqlStatement::isMutating($sql) || SqlStatement::requiresOwnedConnection($sql) ? [] : null;
        }
        if (end($tokens) === ';') {
            array_pop($tokens);
        }
        if (in_array(';', $tokens, true)) {
            return [];
        }
        $index = 1;
        $next = strtoupper($tokens[$index] ?? '');
        if (in_array($verb, ['INSERT', 'REPLACE'], true)) {
            $index += $verb === 'INSERT' && $next === 'IGNORE' ? 1 : 0;
            if (strtoupper($tokens[$index++] ?? '') !== 'INTO') {
                return [];
            }
        } elseif ($verb === 'DELETE' || ($verb === 'TRUNCATE' && $next === 'TABLE')) {
            if ($verb === 'DELETE' && $next !== 'FROM') {
                return [];
            }
            $index++;
        }
        $name = SqlTableReferences::name($tokens, $index, $driver === 'pgsql');
        $next = strtoupper($tokens[$index] ?? '');
        if ($verb === 'UPDATE' && $next !== 'SET') {
            $index += $next === 'AS' ? 1 : 0;
            if (count(SqlTableReferences::name($tokens, $index)) !== 1) {
                return [];
            }
            $next = strtoupper($tokens[$index] ?? '');
        }
        $safe = match ($verb) {
            'UPDATE' => $next === 'SET',
            'DELETE' => in_array($next, [
                '',
                'WHERE',
                'RETURNING',
                'ORDER',
                'LIMIT'
            ], true),
            // Cascading truncates have additional, implicit write targets.
            'TRUNCATE' => in_array($next, ['', 'RESTRICT'], true),
            default => true,
        };

        return $name !== [] && $safe ? [SqlTableReferences::qualified($name)] : [];
    }
}
