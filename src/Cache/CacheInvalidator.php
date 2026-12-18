<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Cache;

use Ak279642\LaravelInfrastructure\Logging\CustomLog;
use DateInterval;
use DateTimeInterface;
use Illuminate\Database\Connection;
use Throwable;

final class CacheInvalidator
{
    public function __construct(private readonly CacheManager $cache)
    {
    }

    public function forget(string $key, array $tags = []): bool
    {
        return $this->cache->forget($key, $tags);
    }

    public function forgetMany(array $keys, array $tags = []): bool
    {
        return $this->cache->forgetMany($keys, $tags);
    }

    public function invalidateTags(array $tags): bool
    {
        $tags = CacheTag::tags(...$tags);

        return $tags !== [] && $this->cache->flushTags($tags);
    }

    public function invalidateDatabaseTags(Connection $connection, array $tags, array $sharedOnlyTags = []): bool
    {
        return $this->invalidateDatabaseDependencies(
            $tags,
            $sharedOnlyTags,
            [
                'connection' => $connection->getName(),
                'database' => $connection->getDatabaseName(),
                'database_identity' => SqlCacheDependency::configuredIdentity($connection),
            ],
        );
    }

    /** @internal Used by both immediate delivery and durable replay. */
    public function invalidateDatabaseDependencies(array $tags, array $sharedOnlyTags, array $context): bool
    {
        $scopes = config('laravel-infrastructure.cache.shared', []);
        $sharedTags = CacheTag::merge($tags, $sharedOnlyTags);
        $context['tags'] = $sharedTags;
        $success = true;
        $attempted = DependencyVersions::enabled();
        try {
            DependencyVersions::advance($sharedTags);
        } catch (Throwable $e) {
            $success = false;
            CustomLog::error('Database cache dependency update failed.', $context + ['exception_class' => $e::class]);
        }

        if ($this->cache->supportsTags()) {
            $attempted = true;
            $success = $this->flush($this->cache, $tags, $context + ['scope' => 'local']) && $success;
        }
        $identities = SqlCacheDependency::databaseIdentities();
        $changed = [];
        foreach ($sharedTags as $tag) {
            $database = explode(':table:', $tag, 2)[0];
            $database = str_ends_with($database, ':unknown-read') ? substr($database, 0, -13) : $database;
            if (isset($identities[$database])) {
                $changed[$identities[$database]] = true;
            }
        }
        foreach ($scopes as $name => $scope) {
            if (array_intersect_key($changed, array_fill_keys($scope['databases'] ?? [], true)) !== []) {
                $attempted = true;
                try {
                    $success = $this->flush($this->cache->shared($name), $sharedTags, $context + ['scope' => $name]) && $success;
                } catch (Throwable $e) {
                    $success = false;
                    CustomLog::error('Shared cache invalidation failed.', $context + [
                        'scope' => $name,
                        'exception_class' => $e::class
                    ]);
                }
            }
        }

        if (! $attempted) {
            CustomLog::warning('Database cache invalidation has no configured taggable or dependency store.', $context);
        }

        return $attempted && $success;
    }

    private function flush(CacheManager $cache, array $tags, array $context): bool
    {
        if ($cache->flushTags($tags)) {
            return true;
        }
        CustomLog::error('Database cache tag invalidation failed.', $context);

        return false;
    }

    public function invalidateModel(string $tag, int|string $id): bool
    {
        return $this->invalidateTags(CacheTag::model($tag, $id));
    }

    public function invalidateScope(array $tags = []): bool
    {
        return $this->invalidateTags($tags);
    }

    /**
     * Invalidate dependent model or query tags after the owning SQL transaction
     * commits. Used for set-based UPDATE/DELETE/INSERT and pivot table writes
     * that intentionally bypass Eloquent events.
     *
     * No SELECT queries or per-row model hydration are performed.
     * Request memoization is cleared immediately to prevent stale reads inside
     * the same request. Rolled-back transactions do not flush shared caches.
     *
     * @param  list<string>  $tags
     */
    public function invalidateAfterCommit(array $tags, Connection $connection): void
    {
        $tags = CacheTag::tags(...$tags);
        if ($tags === []) {
            return;
        }

        RequestReadCache::clear();

        $callback = function () use ($tags): void {
            $this->invalidateTags($tags);
        };

        if ($connection->transactionLevel() > 0) {
            $connection->afterCommit($callback);

            return;
        }

        $callback();
    }

    public function refresh(
        string $key,
        DateInterval|DateTimeInterface|int|null $ttl,
        callable $callback,
        array $tags = [],
    ): mixed {
        return $this->cache->refresh($key, $ttl, $callback, $tags);
    }
}
