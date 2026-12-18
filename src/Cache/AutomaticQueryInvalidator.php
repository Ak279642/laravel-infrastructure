<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Cache;

use Ak279642\LaravelInfrastructure\Database\SqlStatement;
use Ak279642\LaravelInfrastructure\Logging\CustomLog;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use LogicException;
use Throwable;
use WeakMap;
use WeakReference;

/** Invalidate successful SQL writes at the outermost commit. */
final class AutomaticQueryInvalidator
{
    /** @var WeakMap<Connection, array{pdo:?WeakReference, levels:array<int, array{tags:array,shared:array,intents:array}>}> */
    private WeakMap $pending;

    /** @var WeakMap<Connection, true> */
    private WeakMap $registered;

    public function __construct(private readonly CacheInvalidator $invalidator)
    {
        $this->pending = new WeakMap;
        $this->registered = new WeakMap;
    }

    public function registerConnection(Connection $connection): void
    {
        unset($this->pending[$connection]);
        if (isset($this->registered[$connection])) {
            return;
        }
        $connection->beforeExecuting(function (string $sql, array $bindings, Connection $connection): void {
            if (! CacheInvalidationOutbox::enabled($connection)) {
                return;
            }
            $tables = SqlCacheDependency::writeTables($sql, $connection->getDriverName());
            if ($tables === null || $this->isOutboxWrite($connection, $tables)) {
                return;
            }
            if (SqlStatement::isDdl($sql)) {
                if ($connection->transactionLevel() > 0) {
                    throw new LogicException('Schema statements must run outside durable cache invalidation transactions.');
                }

                return;
            }
            if (! CacheInvalidationOutbox::covers($connection, $tables)) {
                return;
            }
            if ($connection->transactionLevel() === 0 || ! $connection->getPdo()->inTransaction()) {
                throw new LogicException('Durable cache invalidation requires an active local Laravel transaction for data writes.');
            }
        });
        $this->registered[$connection] = true;
    }

    public function onQuery(QueryExecuted $event): void
    {
        $connection = $event->connection;
        $tables = SqlCacheDependency::writeTables($event->sql, $connection->getDriverName());
        if ($tables === null) {
            return;
        }
        $durable = CacheInvalidationOutbox::covers($connection, $tables);
        if (CacheInvalidationOutbox::enabled($connection) && $this->isOutboxWrite($connection, $tables)) {
            return;
        }

        $tags = [SqlCacheDependency::unknownReadTag($connection)];
        $shared = [];
        $unknown = $tables === [];
        $dependencies = config('laravel-infrastructure.auto_invalidation.table_dependencies', []);
        $cascadeDependencies = config('laravel-infrastructure.auto_invalidation.cascade_table_dependencies', []);
        $verified = count($tables) === 1 && app(TargetedEloquentWrites::class)->consumes($event, $tables[0]);

        foreach ($tables as $table) {
            $dependency = SqlCacheDependency::resolve($connection, $table);
            if ($dependency === null) {
                $unknown = true;

                continue;
            }
            $tableTag = SqlCacheDependency::resolvedTableTag($dependency['database'], $dependency['table']);
            $database = $dependency['database'];
            $tags[] = $tableTag;
            $tags[] = $database.':unknown-read';
            if ($verified) {
                $shared[] = $tableTag.':untracked-write';
            } else {
                $tags[] = $tableTag.':untracked-write';
            }
            foreach ($cascadeDependencies[$table] ?? $cascadeDependencies[SqlCacheDependency::normalizeTable($table)] ?? [] as $related) {
                $relatedTag = SqlCacheDependency::tableTag($connection, SqlCacheDependency::physicalTable($connection, $related));
                $tags[] = $relatedTag;
                $tags[] = $relatedTag.':untracked-write';
            }
            foreach ($dependencies[$table] ?? $dependencies[SqlCacheDependency::normalizeTable($table)] ?? [] as $modelOrTag) {
                if (is_string($modelOrTag) && $modelOrTag !== '') {
                    $tags[] = str_starts_with($modelOrTag, 'model:') ? $modelOrTag : CacheTag::fromModel($modelOrTag);
                }
            }
        }

        if ($unknown) {
            $tags = CacheTag::merge(
                $tags,
                [SqlCacheDependency::databaseTag($connection)],
                array_keys(SqlCacheDependency::databaseIdentities())
            );
        }
        $tags = CacheTag::tags(...$tags);
        RequestReadCache::clear();

        $level = $connection->transactionLevel();
        if ($level === 0) {
            unset($this->pending[$connection]);
            $this->invalidate($connection, $tags, $shared, []);

            return;
        }

        $entry = $this->state($connection);
        $frame = $entry['levels'][$level] ?? [
            'tags' => [],
            'shared' => [],
            'intents' => []
        ];
        $newTags = $this->unrecorded($entry['levels'], 'tags', $tags);
        $newShared = $this->unrecorded($entry['levels'], 'shared', $shared);
        // In selective mode a preceding non-durable query may already have
        // registered these tags in memory. It must not suppress persistence
        // of a later protected write. Keep full-policy deduplication intact.
        $selective = config('laravel-infrastructure.auto_invalidation.durable_tables', []) !== [];
        $durableTags = $selective ? $tags : $newTags;
        $durableShared = $selective ? $shared : $newShared;
        if ($durable && ($durableTags !== [] || $durableShared !== [])) {
            try {
                $frame['intents'][] = app(CacheInvalidationOutbox::class)
                    ->enqueue($connection, $durableTags, $durableShared, $this->context($connection));
            } catch (Throwable $e) {
                // The business statement already ran. Abort the enclosing
                // transaction even if a caller catches the recording error.
                $connection->rollBack(0);
                CustomLog::error('Unable to record a durable cache invalidation intent.', $this->context($connection) + [
                    'tags' => $tags,
                    'exception_class' => $e::class,
                ]);
                throw $e;
            }
        }
        $frame['tags'] += array_fill_keys($newTags, true);
        $frame['shared'] += array_fill_keys($newShared, true);
        $entry['levels'][$level] = $frame;
        $this->pending[$connection] = $entry;
    }

    public function onBegin(TransactionBeginning $event): void
    {
        $this->discardFrom($event->connection, $event->connection->transactionLevel());
    }

    public function onRollback(TransactionRolledBack $event): void
    {
        $this->discardFrom($event->connection, $event->connection->transactionLevel() + 1);
        RequestReadCache::clear();
    }

    public function onCommit(TransactionCommitted $event): void
    {
        $connection = $event->connection;
        $entry = $this->state($connection);
        $level = $connection->transactionLevel();
        $frame = $entry['levels'][$level + 1] ?? null;
        unset($entry['levels'][$level + 1]);
        if ($level === 0) {
            unset($this->pending[$connection]);
            if ($frame !== null) {
                $this->invalidate($connection, array_keys($frame['tags']), array_keys($frame['shared']), $frame['intents']);
            }

            return;
        }
        if ($frame !== null) {
            $parent = $entry['levels'][$level] ?? [
                'tags' => [],
                'shared' => [],
                'intents' => []
            ];
            $entry['levels'][$level] = [
                'tags' => $parent['tags'] + $frame['tags'],
                'shared' => $parent['shared'] + $frame['shared'],
                'intents' => [...$parent['intents'], ...$frame['intents']],
            ];
            $this->pending[$connection] = $entry;
        }
    }

    private function discardFrom(Connection $connection, int $level): void
    {
        $entry = $this->state($connection);
        $entry['levels'] = array_filter($entry['levels'], static fn (int $depth): bool => $depth < $level, ARRAY_FILTER_USE_KEY);
        if ($entry['levels'] === []) {
            unset($this->pending[$connection]);
        } else {
            $this->pending[$connection] = $entry;
        }
    }

    /** @return array{pdo:?WeakReference, levels:array<int, array{tags:array,shared:array,intents:array}>} */
    private function state(Connection $connection): array
    {
        $pdo = $connection->getRawPdo();
        $entry = $this->pending[$connection] ?? null;
        if (is_object($pdo) && $entry !== null && $entry['pdo']?->get() === $pdo) {
            return $entry;
        }

        // A disconnected PDO can release its transaction immediately.
        return [
            'pdo' => is_object($pdo) ? WeakReference::create($pdo) : null,
            'levels' => []
        ];
    }

    private function unrecorded(array $levels, string $type, array $tags): array
    {
        $pending = array_fill_keys($tags, true);
        foreach ($levels as $frame) {
            $pending = array_diff_key($pending, $frame[$type]);
        }

        return array_keys($pending);
    }

    private function invalidate(Connection $connection, array $tags, array $shared, array $intents): void
    {
        if ($tags === [] && $shared === []) {
            return;
        }

        $attempts = max(1, min(3, (int) config('laravel-infrastructure.auto_invalidation.immediate_attempts', 1)));
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            if (! $this->invalidator->invalidateDatabaseDependencies(
                $tags,
                $shared,
                $this->context($connection) + [
                    'attempt' => $attempt,
                    'durable' => $intents !== [],
                ]
            )) {
                continue;
            }
            if ($intents !== []) {
                try {
                    app(CacheInvalidationOutbox::class)->acknowledge($connection, $intents);
                } catch (Throwable $e) {
                    CustomLog::error('Delivered cache invalidation could not be acknowledged.', $this->context($connection) + [
                        'event_ids' => $intents,
                        'exception_class' => $e::class,
                    ]);
                }
            }

            return;
        }
    }

    private function isOutboxWrite(Connection $connection, array $tables): bool
    {
        return $tables === [SqlCacheDependency::physicalTable($connection, 'outbox_events')];
    }

    private function context(Connection $connection): array
    {
        return [
            'connection' => $connection->getName(),
            'database' => $connection->getDatabaseName(),
            'database_identity' => SqlCacheDependency::configuredIdentity($connection),
        ];
    }
}
