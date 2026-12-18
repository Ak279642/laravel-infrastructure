<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Cache;

use Ak279642\LaravelInfrastructure\Database\SqlStatement;
use Ak279642\LaravelInfrastructure\Database\SqlTableReferences;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;

/**
 * Captures physical tables actually read by repository cache callbacks.
 * QueryExecuted fires for joins, subqueries, eager loads and raw SELECTs,
 * so no extra SELECTs or model hydration are needed for dependency discovery.
 *
 * This service is request-scoped, never a process-global static tracker.
 */
final class SqlReadTracker
{
    public const OPAQUE_CACHE_TAG = 'infra:cache:opaque';

    /** @var list<array{tags: array<string, true>, unsafe: bool, scope: ?string, cachedDependencies: array<string,true>, queries: list<array{sql:string,bindings:array,connection:Connection}>}> */
    private array $frames = [];

    public function observe(QueryExecuted $event): void
    {
        if ($this->frames === []) {
            return;
        }

        if (! SqlStatement::isReadOnly($event->sql) || $event->connection->transactionLevel() > 0) {
            $this->markUnsafe();

            return;
        }

        $tables = SqlTableReferences::reads($event->sql, $event->connection->getDriverName() === 'pgsql');
        if ($tables === null || $tables === []) {
            $this->markUnsafe();

            return;
        }
        $tags = [];
        foreach ($tables as $table) {
            $dependency = SqlCacheDependency::resolve($event->connection, $table);
            if ($dependency === null) {
                $this->markUnsafe();

                return;
            }
            $tags[] = $dependency['database'];
            $tags[] = SqlCacheDependency::resolvedTableTag($dependency['database'], $dependency['table']);
        }
        if (! ObservedTablePolicy::permits($tags)) {
            $this->markUnsafe();
        }
        foreach ($this->frames as &$frame) {
            $frame['queries'][] = [
                'sql' => $event->sql,
                'bindings' => $event->bindings,
                'connection' => $event->connection,
            ];
        }
        unset($frame);

        $this->dependOn($tags);
    }

    /**
     * A nested cache HIT may depend on rows outside the enclosing loader's
     * executed SQL. Keep its tag footprint separate so a root-table scope
     * cannot be inferred incorrectly from only the visible outer SELECTs.
     *
     * @param  list<string>  $tags
     */
    public function dependOnCached(array $tags, ?string $scope = null): void
    {
        $this->dependOn($tags);
        if (! ObservedTablePolicy::permits($tags)) {
            $this->markUnsafe();
        }

        foreach ($this->frames as &$frame) {
            if ($frame['scope'] !== $scope || in_array(self::OPAQUE_CACHE_TAG, $tags, true)) {
                $frame['unsafe'] = true;
            }

            foreach ($tags as $tag) {
                $frame['cachedDependencies'][$tag] = true;
            }
        }
        unset($frame);
    }

    public function markUnsafe(): void
    {
        foreach ($this->frames as &$frame) {
            $frame['unsafe'] = true;
        }
        unset($frame);
    }

    /** @param list<string> $tags */
    public function dependOn(array $tags): void
    {
        if ($this->frames === []) {
            return;
        }

        foreach ($this->frames as &$frame) {
            foreach ($tags as $tag) {
                $frame['tags'][$tag] = true;
            }
        }
        unset($frame);
    }

    /**
     * @return array{value: mixed, tags: list<string>, unsafe: bool}
     */
    public function capture(callable $callback, ?string $scope = null): array
    {
        $this->frames[] = [
            'tags' => [],
            'unsafe' => false,
            'scope' => $scope,
            'queries' => [],
            'cachedDependencies' => []
        ];

        try {
            $value = $callback();
        } finally {
            $frame = array_pop($this->frames);
        }

        return [
            'value' => $value,
            'tags' => array_keys($frame['tags']),
            'unsafe' => $frame['unsafe'],
            'queries' => $frame['queries'],
            'cachedDependencies' => array_keys($frame['cachedDependencies']),
        ];
    }
}
