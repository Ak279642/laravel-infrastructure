<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Cache;

use Ak279642\LaravelInfrastructure\Logging\CustomLog;
use DateInterval;
use DateTimeInterface;
use Illuminate\Cache\Repository;
use Illuminate\Cache\TaggableStore;
use Illuminate\Cache\TaggedCache;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use stdClass;
use Throwable;
use UnexpectedValueException;

final class CacheManager
{
    private Repository $store;

    private bool $tagsSupported;

    private readonly string $scopePrefix;

    /** @var list<string>|null */
    private ?array $subscriptions = null;

    public function __construct(
        private readonly Factory $cache,
        private readonly ?string $storeName = null,
        ?string $namespace = null,
    ) {
        $namespace = trim($namespace ?? '');
        $this->scopePrefix = $namespace === '' ? '' : 'infra:scope:'.hash('sha256', $namespace).':';
        $this->store = $this->resolveStore();
        $this->tagsSupported = $this->resolveTagsSupport();
    }

    public function shared(string $name): self
    {
        $scopes = config('laravel-infrastructure.cache.shared', []);
        $scope = $scopes[$name] ?? null;
        if (
            ! is_array($scope)
            || ! is_string($scope['namespace'] ?? null)
            || trim($scope['namespace']) === ''
            || ! is_string($scope['store'] ?? null)
            || trim($scope['store']) === ''
        ) {
            throw new InvalidArgumentException("Shared cache [{$name}] requires a Laravel store and namespace.");
        }

        $databases = $scope['databases'] ?? [];
        if (! is_array($databases) || ! array_is_list($databases)) {
            throw new InvalidArgumentException("Shared cache [{$name}] requires a list of database identities.");
        }
        $manager = new self($this->cache, trim($scope['store']), $scope['namespace']);
        $manager->subscriptions = array_map(
            static fn (string $identity): string => SqlCacheDependency::forTable($identity, '_')[0],
            $databases,
        );

        return $manager;
    }

    public function captureDependencies(callable $callback): array
    {
        return app(SqlReadTracker::class)->capture($callback, $this->scopeIdentity());
    }

    public function rememberForRequest(string $key, callable $callback): mixed
    {
        $this->trackCacheRead([]);

        return RequestReadCache::remember($this->scopeIdentity().':'.$key, $callback);
    }

    public function get(
        string $key,
        mixed $default = null,
        array $tags = [],
        ?Connection $connection = null,
    ): mixed {
        $key = $this->normalizeKey($key);
        $tags = $this->readTags($tags, $connection);
        $store = $this->store($tags);

        $value = $store->get($key, $default);

        // A direct cache lookup inside a repository loader can hide database
        // dependencies not visible through QueryExecuted.
        $this->trackCacheRead($tags);

        return $value;
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    public function many(
        array $keys,
        array $tags = [],
    ): array {
        $tags = $this->readTags($tags);
        $normalizedKeys = array_combine($keys, array_map($this->normalizeKey(...), $keys));
        $values = $this->store($tags)->many(array_values($normalizedKeys));
        $this->trackCacheRead($tags);

        $result = [];
        foreach ($normalizedKeys as $key => $normalizedKey) {
            $result[$key] = $values[$normalizedKey] ?? null;
        }

        return $result;
    }

    public function put(
        string $key,
        mixed $value,
        DateInterval|DateTimeInterface|int|null $ttl = null,
        array $tags = [],
        ?Connection $connection = null,
    ): bool {
        $key = $this->normalizeKey($key);

        $result = $this->store($this->readTags($tags, $connection))->put(
            $key,
            $value,
            $ttl,
        );

        return $result;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function putMany(
        array $values,
        DateInterval|DateTimeInterface|int|null $ttl = null,
        array $tags = [],
    ): bool {
        $normalizedValues = [];

        foreach ($values as $key => $value) {
            $normalizedValues[$this->normalizeKey((string) $key)] = $value;
        }

        $result = $this->store($this->readTags($tags))->putMany(
            $normalizedValues,
            $ttl,
        );

        return $result;
    }

    public function forever(
        string $key,
        mixed $value,
        array $tags = [],
    ): bool {
        return $this->put(
            $key,
            $value,
            null,
            $tags,
        );
    }

    public function putForever(
        string $key,
        mixed $value,
        array $tags = [],
    ): bool {
        return $this->forever(
            $key,
            $value,
            $tags,
        );
    }

    public function remember(
        string $key,
        DateInterval|DateTimeInterface|int|null $ttl,
        callable $callback,
        array $tags = [],
    ): mixed {
        $key = $this->normalizeKey($key);

        $tags = $this->readTags($tags);
        $store = $this->store($tags);
        $this->trackCacheRead($tags);

        $missing = new stdClass;
        $cached = $store->get($key, $missing);

        if ($cached !== $missing) {
            return $cached;
        }

        $revision = $this->revision($tags);
        $observed = $this->captureDependencies($callback);
        if (! $observed['unsafe'] && $this->allowsObservedTags($observed['tags'], DB::connection(), false)) {
            $this->publish($revision, fn () => $store->put($key, $observed['value'], $ttl));
        }

        return $observed['value'];
    }

    public function rememberLocked(
        string $key,
        DateInterval|DateTimeInterface|int|null $ttl,
        callable $callback,
        array $tags = [],
        int $lockSeconds = 10,
        int $waitSeconds = 3,
        ?Connection $connection = null,
    ): mixed {
        $key = $this->normalizeKey($key);
        $tags = $this->readTags($tags, $connection);
        $store = $this->store($tags);
        $this->trackCacheRead($tags);

        $missing = new stdClass;
        $cached = $store->get($key, $missing);

        if ($cached !== $missing) {
            return $cached;
        }

        $populate = function () use ($store, $key, $missing, $ttl, $callback, $tags, $connection): mixed {
            $cached = $store->get($key, $missing);
            if ($cached !== $missing) {
                return $cached;
            }

            $revision = $this->revision($tags);
            $observed = $this->captureDependencies($callback);
            if (! $observed['unsafe'] && $this->allowsObservedTags($observed['tags'], $connection ?? DB::connection(), false)) {
                $this->publish($revision, fn () => $store->put($key, $observed['value'], $ttl));
            }

            return $observed['value'];
        };

        return $this->withPopulationLock(
            'cache-populate:'.hash('sha256', $key),
            $lockSeconds,
            $waitSeconds,
            $populate,
            function () use ($store, $key, $missing, $callback, $populate): mixed {
                if ($this->scopePrefix === '') {
                    return $populate();
                }

                $cached = $store->get($key, $missing);

                return $cached === $missing ? $callback() : $cached;
            },
        );
    }

    /**
     * Cache a repository read with dependencies discovered from its actual SQL.
     *
     * An untagged key stores the observed tag *index* (not the cached value).
     * A hit then uses the identical full Redis tag namespace as the miss.
     * The index has the same TTL as the value, so absent/expired metadata
     * forces recomputation instead of returning an untracked stale entry.
     *
     * The loader is executed at most once per caller, with normal lock retry.
     * No extra SQL is issued, only a small cache metadata lookup.
     *
     * @param  list<string>  $baseTags
     */
    public function rememberObserved(
        string $key,
        DateInterval|DateTimeInterface|int|null $ttl,
        callable $callback,
        array $baseTags = [],
        int $lockSeconds = 10,
        int $waitSeconds = 3,
        ?Connection $connection = null,
        array $ignoreObservedTags = [],
        ?Connection $rootConnection = null,
        ?string $rootTable = null,
        ?string $rootModelTag = null,
        ?array $preparationVersions = null,
        bool $explicitDependencies = false,
    ): mixed {
        $connection ??= $rootConnection ?? DB::connection();

        if (
            ! (bool) config('laravel-infrastructure.auto_invalidation.enabled', false)
            || ! $this->supportsTags()
            || $connection->transactionLevel() > 0
        ) {
            return $callback();
        }

        $baseTags = array_values(array_diff($this->readTags($baseTags, $connection), $ignoreObservedTags));
        if (! ObservedTablePolicy::permits($baseTags)) {
            return $callback();
        }
        sort($baseTags, SORT_STRING);
        $key = $explicitDependencies ? $this->explicitObservedKey($key, $baseTags, $connection) : $this->normalizeKey(CacheKey::make('infra:observed', [
            'key' => $key,
            'tags' => $baseTags,
            'database' => SqlCacheDependency::databaseTag($connection),
            'qualifiers' => config('laravel-infrastructure.database.cache_qualified_identities', [])[$connection->getName()] ?? [],
            'root' => $rootTable,
            'model' => $rootModelTag,
            'ignored' => CacheKey::unordered($ignoreObservedTags),
        ]));
        $metaKey = $this->dependencyIndex($key);
        $missing = new stdClass;

        $read = function () use ($key, $metaKey, $missing, $preparationVersions): mixed {
            if ($preparationVersions !== null && ! DependencyVersions::current($preparationVersions)) {
                return $missing;
            }

            return $this->readObservedEntry($key, $metaKey, $missing);
        };

        $cached = $read();
        if ($cached !== $missing) {
            return $cached;
        }

        $populate = function () use (
            $read,
            $missing,
            $callback,
            $baseTags,
            $key,
            $metaKey,
            $ttl,
            $connection,
            $ignoreObservedTags,
            $rootConnection,
            $rootTable,
            $rootModelTag,
            $preparationVersions
        ): mixed {
            $cached = $read();
            if ($cached !== $missing) {
                return $cached;
            }

            $fence = DependencyVersions::enabled() ? DependencyVersions::fence() : null;
            $revision = $this->readRevision();
            $observed = $this->captureDependencies($callback);
            // Targeted owner-partition reads can skip their root physical
            // table tag. Raw/bulk writes still invalidate their dedicated
            // untracked-write fallback. Other relation table tags remain.
            $observedTags = array_values(array_diff($observed['tags'], $ignoreObservedTags));
            $tags = CacheTag::merge($baseTags, $observedTags);

            // Infer real actor/owner predicates from the SELECTs actually
            // executed. Only a proven conjunction on *every* root read can
            // remove broad root dependencies. This covers ordinary Eloquent
            // global scopes without requiring app-side cache config.
            if (
                $rootConnection !== null
                && $rootTable !== null
                && $rootModelTag !== null
                && $ignoreObservedTags === []
            ) {
                $partitions = SqlBoundReadPartitions::tags(
                    $observed['queries'],
                    $rootConnection,
                    $rootTable,
                );
                $rootTag = SqlCacheDependency::tableTag($rootConnection, $rootTable);
                $nestedRoot = false;
                foreach ($observed['cachedDependencies'] as $dependency) {
                    if (
                        $dependency === SqlReadTracker::OPAQUE_CACHE_TAG
                        || $dependency === $rootModelTag
                        || $dependency === $rootTag
                        || str_starts_with($dependency, $rootTag.':')
                    ) {
                        $nestedRoot = true;
                        break;
                    }
                }
                if ($partitions !== [] && ! $nestedRoot) {
                    $tags = CacheTag::merge(
                        array_values(array_diff($tags, [
                            $rootModelTag,
                            SqlCacheDependency::tableTag($rootConnection, $rootTable),
                        ])),
                        $partitions,
                        [SqlCacheDependency::untrackedTableTag($rootConnection, $rootTable)],
                    );
                }
            }

            if ($tags === []) {
                // No SQL dependencies were observed; treat it as opaque.
                $tags[] = SqlCacheDependency::unknownReadTag($connection);
                $tags[] = SqlCacheDependency::databaseTag($connection);
            }
            sort($tags, SORT_STRING);

            // Propagate nested cache dependencies to callers even when the
            // nested result did not execute SQL because it was already cached.
            $dependencies = CacheTag::merge($baseTags, $observed['tags'], $tags);
            if (
                ! $observed['unsafe']
                && $this->allowsObservedTags($observed['tags'], $connection, DependencyVersions::enabled())
                && ($preparationVersions === null || DependencyVersions::current($preparationVersions))
            ) {
                $versions = $this->versionsForPublication($dependencies, $connection, $fence);
                if ($versions !== null) {
                    $this->publishObserved($revision, fn () => $this->writeObservedEntry($key, $metaKey, $observed['value'], $tags, $ttl, $versions));
                }
            }

            return $observed['value'];
        };

        return $this->withPopulationLock(
            'cache-observe:'.hash('sha256', $key),
            $lockSeconds,
            $waitSeconds,
            $populate,
            static function () use ($read, $missing, $callback): mixed {
                $cached = $read();

                return $cached === $missing ? $callback() : $cached;
            },
            true,
        );
    }

    /**
     * Populate multiple dependent cache entries with a single loader call for
     * all misses. Avoids per-entity SQL and exposes one consistent read API.
     *
     * The loader receives missing IDs and returns an ID-keyed value array.
     * The tag resolver is pure metadata, never a database lookup.
     *
     * @param  list<int|string>  $ids
     * @param  callable(list<int|string>): array<int|string,mixed>  $loader
     * @param  callable(int|string): list<string>  $tagsForId
     * @return array<int|string,mixed>
     */
    public function rememberBatch(
        string $keyPrefix,
        array $ids,
        int $ttl,
        callable $loader,
        ?callable $tagsForId = null,
        ?Connection $connection = null,
    ): array {
        if ($ttl < 1) {
            throw new InvalidArgumentException('Cache TTL must be positive.');
        }

        $unique = [];
        foreach ($ids as $id) {
            if (! is_int($id) && (! is_string($id) || $id === '')) {
                throw new InvalidArgumentException('Cache batch IDs must be integers or nonempty strings.');
            }
            $unique[(string) $id] = $id;
        }
        if ($unique === []) {
            return [];
        }

        if ($tagsForId === null || DependencyVersions::enabled()) {
            return $this->rememberObservedBatch($keyPrefix, array_values($unique), $ttl, $loader, $connection, $tagsForId);
        }

        $values = [];
        $missing = [];
        $marker = new stdClass;

        foreach ($unique as $id) {
            $value = $this->getWithDependencies(
                $keyPrefix.':'.$id,
                $marker,
                $tagsForId($id),
                $connection,
            );
            if ($value === $marker) {
                $missing[] = $id;
            } else {
                $values[$id] = $value;
            }
        }

        if ($missing !== []) {
            $revision = $this->revision();
            $observed = $this->captureDependencies(fn () => $loader($missing));
            $loaded = $observed['value'];
            if (! is_array($loaded)) {
                throw new UnexpectedValueException('Batch cache loader must return an ID-keyed array.');
            }

            foreach ($missing as $id) {
                $values[$id] = $loaded[$id] ?? null;
            }

            if (! $observed['unsafe'] && $this->allowsObservedTags($observed['tags'], $connection ?? DB::connection(), false)) {
                $this->publish($revision, function () use ($missing, $keyPrefix, $values, $ttl, $tagsForId, $connection): void {
                    foreach ($missing as $id) {
                        $this->putWithDependencies($keyPrefix.':'.$id, $values[$id], $ttl, $tagsForId($id), $connection);
                    }
                });
            }
        }

        $ordered = [];
        foreach ($unique as $id) {
            $ordered[$id] = $values[$id];
        }

        return $ordered;
    }

    /**
     * Discover batch SQL dependencies once for all misses. Existing entries
     * are looked up using their persisted physical-table tag index, so callers
     * no longer have to maintain arrays of related model cache tags.
     *
     * @param  list<int|string>  $ids
     * @return array<int|string,mixed>
     */
    private function rememberObservedBatch(
        string $keyPrefix,
        array $ids,
        int $ttl,
        callable $loader,
        ?Connection $connection,
        ?callable $tagsForId = null,
    ): array {
        $connection ??= DB::connection();
        $canCache = (bool) config('laravel-infrastructure.auto_invalidation.enabled', false)
            && $this->supportsTags()
            && $connection->transactionLevel() === 0;

        $results = [];
        $missing = [];
        if ($tagsForId === null) {
            $keyPrefix = CacheKey::make('infra:observed-batch', [
                'key' => $keyPrefix,
                'database' => SqlCacheDependency::databaseTag($connection),
                'qualifiers' => config('laravel-infrastructure.database.cache_qualified_identities', [])[$connection->getName()] ?? [],
            ]);
        }

        $marker = new stdClass;
        foreach ($ids as $id) {
            $batchKey = $keyPrefix.':'.$id;
            $key = $tagsForId === null ? $this->normalizeKey($batchKey)
                : $this->explicitObservedKey($batchKey, $this->readTags($tagsForId($id), $connection), $connection);
            $meta = $this->dependencyIndex($key);
            $value = $canCache ? $this->readObservedEntry($key, $meta, $marker) : $marker;
            if ($value === $marker) {
                $missing[] = $id;
            } else {
                $results[$id] = $value;
            }
        }

        if ($missing !== []) {
            $fence = $canCache && DependencyVersions::enabled() ? DependencyVersions::fence() : null;
            $revision = $canCache ? $this->readRevision() : null;
            $observed = $canCache
                ? $this->captureDependencies(fn () => $loader($missing))
                : [
                'value' => $loader($missing),
                'tags' => [],
                'unsafe' => true
            ];

            $loaded = $observed['value'];
            if (! is_array($loaded)) {
                throw new UnexpectedValueException('Batch cache loader must return an ID-keyed array.');
            }

            $tags = CacheTag::tags(...$observed['tags']);
            if ($tags === [] && $tagsForId === null) {
                $tags = [
                    SqlCacheDependency::databaseTag($connection),
                    SqlCacheDependency::unknownReadTag($connection),
                ];
            }
            sort($tags, SORT_STRING);

            foreach ($missing as $id) {
                $results[$id] = $loaded[$id] ?? null;
            }

            if (
                $canCache
                && ! $observed['unsafe']
                && $this->allowsObservedTags($observed['tags'], $connection, DependencyVersions::enabled())
            ) {
                $explicit = [];
                foreach ($missing as $id) {
                    $explicit[$id] = $tagsForId === null ? [] : $this->readTags($tagsForId($id), $connection);
                }
                $versions = $this->versionsForPublication(CacheTag::merge($tags, ...array_values($explicit)), $connection, $fence);
                if ($versions !== null) {
                    $this->publishObserved($revision, function () use ($missing, $keyPrefix, $tags, $results, $ttl, $versions, $explicit, $connection, $tagsForId): void {
                        foreach ($missing as $id) {
                            $batchKey = $keyPrefix.':'.$id;
                            $key = $tagsForId === null ? $this->normalizeKey($batchKey)
                                : $this->explicitObservedKey($batchKey, $explicit[$id], $connection);
                            $meta = $this->dependencyIndex($key);
                            $entryTags = CacheTag::merge($tags, $explicit[$id]);
                            $entryVersions = array_intersect_key($versions, array_fill_keys(
                                CacheTag::merge(DependencyVersions::tags($entryTags), $this->scopeTags($entryTags)),
                                true,
                            ));
                            if (! DependencyVersions::enabled() || $entryVersions !== []) {
                                $this->writeObservedEntry($key, $meta, $results[$id], $entryTags, $ttl, $entryVersions);
                            }
                        }
                    });
                }
            }
        }

        $ordered = [];
        foreach ($ids as $id) {
            $ordered[$id] = $results[$id];
        }

        return $ordered;
    }

    /**
     * Dependency-safe non-computing read for callers that calculate multiple
     * cache misses in a single database query.
     *
     * A non-taggable store or an open transaction is always a cache miss.
     */
    public function getWithDependencies(
        string $key,
        mixed $default,
        array $tags,
        ?Connection $connection = null,
    ): mixed {
        $tags = CacheTag::tags(...$tags);
        if ($tags === []) {
            throw new InvalidArgumentException('Dependency-aware caching requires at least one tag.');
        }

        if (
            ! $this->supportsTags()
            || ($connection !== null && $connection->transactionLevel() > 0)
        ) {
            return $default;
        }

        if (DependencyVersions::enabled()) {
            $connection ??= DB::connection();
            if ($connection->transactionLevel() > 0) {
                return $default;
            }
            $key = $this->explicitObservedKey($key, $this->readTags($tags, $connection), $connection);
            $missing = new stdClass;
            $value = $this->readObservedEntry($key, $this->dependencyIndex($key), $missing);

            return $value === $missing ? $default : $value;
        }

        return $this->get($key, $default, $tags, $connection);
    }

    /**
     * Dependency-safe non-computing write for batching cache misses.
     * Returns false instead of publishing uncommitted/unsafe entries.
     */
    public function putWithDependencies(
        string $key,
        mixed $value,
        int $ttl,
        array $tags,
        ?Connection $connection = null,
    ): bool {
        $tags = CacheTag::tags(...$tags);
        if ($tags === []) {
            throw new InvalidArgumentException('Dependency-aware caching requires at least one tag.');
        }
        if ($ttl < 1) {
            throw new InvalidArgumentException('Cache TTL must be positive.');
        }

        if (
            ! $this->supportsTags()
            || ($connection !== null && $connection->transactionLevel() > 0)
        ) {
            return false;
        }

        if (DependencyVersions::enabled()) {
            $connection ??= DB::connection();
            if ($connection->transactionLevel() > 0) {
                return false;
            }
            $tags = $this->readTags($tags, $connection);
            $versions = $this->versionsForPublication($tags, $connection, DependencyVersions::fence());
            if ($versions === null) {
                return false;
            }
            $key = $this->explicitObservedKey($key, $tags, $connection);
            try {
                return $this->writeObservedEntry($key, $this->dependencyIndex($key), $value, $tags, $ttl, $versions);
            } catch (Throwable $e) {
                CustomLog::error('Explicit dependency cache publication failed.', ['exception_class' => $e::class]);

                return false;
            }
        }

        return $this->put($key, $value, $ttl, $tags, $connection);
    }

    /**
     * Cache a raw-query or aggregate result only when its dependent model tags
     * can actually be invalidated. This is intentionally stricter than the
     * low-level remember() helper, which also supports untagged ephemeral keys.
     *
     * @param  list<string>  $tags
     */
    public function rememberWithDependencies(
        string $key,
        int $ttl,
        callable $callback,
        array $tags,
        ?Connection $connection = null,
    ): mixed {
        $tags = CacheTag::tags(...$tags);
        if ($tags === []) {
            throw new InvalidArgumentException('Dependency-aware caching requires at least one tag.');
        }
        if ($ttl < 1) {
            throw new InvalidArgumentException('Cache TTL must be positive.');
        }

        // Tagless drivers cannot safely invalidate these records. Never
        // publish uncommitted transaction reads to the shared cache.
        if (
            ! $this->supportsTags()
            || ($connection !== null && $connection->transactionLevel() > 0)
        ) {
            return $callback();
        }

        return DependencyVersions::enabled()
            ? $this->rememberObserved($key, $ttl, $callback, $tags, connection: $connection, explicitDependencies: true)
            : $this->rememberLocked($key, $ttl, $callback, $tags, connection: $connection);
    }

    public function rememberForever(
        string $key,
        callable $callback,
        array $tags = [],
    ): mixed {
        return $this->remember(
            $key,
            null,
            $callback,
            $tags,
        );
    }

    public function pull(
        string $key,
        mixed $default = null,
        array $tags = [],
    ): mixed {
        $key = $this->normalizeKey($key);

        $tags = $this->readTags($tags);
        $this->trackCacheRead($tags);
        $value = $this->store($tags)->pull(
            $key,
            $default,
        );

        return $value;
    }

    public function add(
        string $key,
        mixed $value,
        DateInterval|DateTimeInterface|int|null $ttl = null,
        array $tags = [],
    ): bool {
        $key = $this->normalizeKey($key);

        $result = $this->store($this->readTags($tags))->add(
            $key,
            $value,
            $ttl,
        );

        return $result;
    }

    public function increment(
        string $key,
        int $amount = 1,
        array $tags = [],
    ): int|bool {
        $key = $this->normalizeKey($key);

        return $this->store($this->readTags($tags))->increment(
            $key,
            $amount,
        );
    }

    public function decrement(
        string $key,
        int $amount = 1,
        array $tags = [],
    ): int|bool {
        $key = $this->normalizeKey($key);

        return $this->store($this->readTags($tags))->decrement(
            $key,
            $amount,
        );
    }

    public function has(
        string $key,
        array $tags = [],
    ): bool {
        $key = $this->normalizeKey($key);

        $tags = $this->readTags($tags);
        $this->trackCacheRead($tags);
        $result = $this->store($tags)->has($key);

        return $result;
    }

    public function missing(
        string $key,
        array $tags = [],
    ): bool {
        return ! $this->has($key, $tags);
    }

    public function forget(
        string $key,
        array $tags = [],
    ): bool {
        $key = $this->normalizeKey($key);

        $result = $this->store($this->readTags($tags))->forget($key);

        return $result;
    }

    public function forgetMany(
        array $keys,
        array $tags = [],
    ): bool {
        $success = true;

        foreach ($keys as $key) {
            if (! $this->forget($key, $tags)) {
                $success = false;
            }
        }

        return $success;
    }

    public function refresh(
        string $key,
        DateInterval|DateTimeInterface|int|null $ttl,
        callable $callback,
        array $tags = [],
    ): mixed {
        $this->forget($key, $tags);

        return $this->remember(
            $key,
            $ttl,
            $callback,
            $tags,
        );
    }

    public function lock(
        string $name,
        int $seconds = 0,
        ?string $owner = null,
    ): ?Lock {
        $store = $this->store->getStore();

        if ($store instanceof LockProvider) {
            return $store->lock(
                $this->scopePrefix.$name,
                $seconds,
                $owner,
            );
        }

        return null;
    }

    public function flushTags(array $tags): bool
    {
        if (! $this->supportsTags()) {
            return false;
        }

        $normalizedTags = CacheTag::tags(...$tags);

        if ($normalizedTags === []) {
            return false;
        }

        $versioned = true;
        if (DependencyVersions::enabled()) {
            try {
                DependencyVersions::advance($this->scopeTags($normalizedTags));
            } catch (Throwable $e) {
                $versioned = false;
                CustomLog::error('Scoped cache dependency update failed.', [
                    'tags' => $normalizedTags,
                    'exception_class' => $e::class,
                ]);
            }
        }
        try {
            if ($this->scopePrefix !== '') {
                $lock = $this->lock('cache-publication', 30);
                $advance = fn (): bool => $this->store->forever($this->scopePrefix.'revision', bin2hex(random_bytes(16)));
                if (! ($lock === null ? $advance() : $lock->block(3, $advance))) {
                    return false;
                }
            }

            return $this->store($normalizedTags)->flush() && $versioned;
        } catch (Throwable $e) {
            CustomLog::error('Cache tag invalidation failed.', [
                'tags' => $normalizedTags,
                'exception_class' => $e::class,
            ]);

            return false;
        }
    }

    public function flushAll(): bool
    {
        if ($this->scopePrefix !== '' || DependencyVersions::enabled() || config('laravel-infrastructure.cache.shared', []) !== []) {
            return false;
        }

        $result = $this->store->flush();

        return $result;
    }

    public function supportsTags(): bool
    {
        return $this->tagsSupported;
    }

    public function getStore(): Store
    {
        return $this->store->getStore();
    }

    private function normalizeKey(string $key): string
    {
        return $this->scopePrefix.'_'.ltrim($key, '_');
    }

    private function resolveStore(): Repository
    {
        $storeName = trim($this->storeName ?? '');
        $store = $this->cache->store($storeName === '' ? null : $storeName);

        if (! $store instanceof Repository) {
            throw new LogicException(
                'Laravel infrastructure requires Illuminate\\Cache\\Repository.',
            );
        }

        return $store;
    }

    private function resolveTagsSupport(): bool
    {
        return $this->store->getStore() instanceof TaggableStore;
    }

    private function readTags(array $tags, ?Connection $connection = null): array
    {
        $tags = CacheTag::tags(...$tags);
        if (
            $tags !== []
            && (bool) config('laravel-infrastructure.auto_invalidation.enabled', false)
        ) {
            $tags = CacheTag::withReadDependencies($tags, $connection ?? DB::connection());
        }

        return $tags;
    }

    private function store(array $tags): Repository|TaggedCache
    {
        if ($tags === [] || ! $this->tagsSupported) {
            return $this->store;
        }

        sort($tags, SORT_STRING);

        return $this->store->tags(array_map(fn (string $tag): string => $this->scopePrefix.$tag, $tags));
    }

    private function trackCacheRead(array $tags, bool $versioned = false): void
    {
        app(SqlReadTracker::class)->dependOnCached(
            $tags === [] || ! $this->supportsTags() || (DependencyVersions::enabled() && ! $versioned)
                ? [SqlReadTracker::OPAQUE_CACHE_TAG] : $tags,
            $this->scopeIdentity(),
        );
    }

    /** @internal */
    public function allowsObservedTags(array $tags, Connection $connection, bool $versioned): bool
    {
        if (! ObservedTablePolicy::permits($tags)) {
            return false;
        }
        $root = null;
        foreach ($tags as $tag) {
            if ($tag === SqlReadTracker::OPAQUE_CACHE_TAG) {
                return false;
            }
            if (! $this->isDatabaseDependency($tag)) {
                continue;
            }
            if ($this->subscriptions !== null && ! in_array($tag, $this->subscriptions, true)) {
                return false;
            }
            $root ??= SqlCacheDependency::databaseTag($connection);
            if ($tag !== $root && (! $versioned || ! str_starts_with($tag, 'infra:db:shared:'))) {
                return false;
            }
        }

        return true;
    }

    private function versionsForPublication(array $tags, Connection $connection, ?string $fence): ?array
    {
        if (! DependencyVersions::enabled()) {
            return [];
        }
        if (! $this->allowsObservedTags($tags, $connection, true)) {
            return null;
        }

        if (DependencyVersions::tags($tags) === []) {
            return null;
        }
        $versions = DependencyVersions::publication(CacheTag::merge($tags, $this->scopeTags($tags)), $fence);

        return $versions === [] ? null : $versions;
    }

    private function explicitObservedKey(string $key, array $tags, Connection $connection): string
    {
        return $this->normalizeKey(CacheKey::make('infra:explicit-dependencies', [
            'key' => $key,
            'tags' => CacheKey::unordered($tags),
            'database' => $this->subscriptions === null ? SqlCacheDependency::databaseTag($connection) : null,
        ]));
    }

    private function scopeTags(array $tags): array
    {
        $scope = $this->scopePrefix !== '' ? $this->scopePrefix : (string) config('app.name');

        return array_map(static fn (string $tag): string => 'infra:db:scope:'.hash('sha256', $scope."\0".$tag), $tags);
    }

    private function dependencyIndex(string $key): string
    {
        return '_infra:read-deps:v5:'.hash('sha256', $key);
    }

    private function isDatabaseDependency(string $tag): bool
    {
        return str_starts_with($tag, 'infra:db') && ! str_starts_with($tag, 'infra:db:scope:')
            && ! str_contains($tag, ':table:') && ! str_ends_with($tag, ':unknown-read');
    }

    private function readObservedEntry(string $key, string $metaKey, object $missing): mixed
    {
        try {
            $tags = $this->store->get($metaKey);
            if (! is_array($tags) || ! array_is_list($tags)) {
                return $missing;
            }
            $store = DependencyVersions::enabled() ? $this->store : $this->store($tags);
            $entry = $store->get($key);
            if (! is_array($entry) || ! array_key_exists('value', $entry)) {
                return $missing;
            }
            $versions = $entry['versions'] ?? [];
            if (DependencyVersions::enabled() !== ($versions !== [])) {
                return $missing;
            }
            if ($versions !== []) {
                if (! DependencyVersions::current($versions)) {
                    return $missing;
                }
                $tags = CacheTag::merge($tags, array_filter(
                    array_keys($versions),
                    static fn (string $tag): bool => ! str_starts_with($tag, 'infra:db:scope:'),
                ));
                foreach ($tags as $tag) {
                    if (
                        $this->subscriptions !== null
                        && $this->isDatabaseDependency($tag)
                        && ! in_array($tag, $this->subscriptions, true)
                    ) {
                        return $missing;
                    }
                }
            }
            if (! ObservedTablePolicy::permits($tags)) {
                return $missing;
            }
            $this->trackCacheRead($tags, true);

            return $entry['value'];
        } catch (Throwable $e) {
            CustomLog::error('Observed cache read failed.', ['exception_class' => $e::class]);

            return $missing;
        }
    }

    private function writeObservedEntry(
        string $key,
        string $metaKey,
        mixed $value,
        array $tags,
        DateInterval|DateTimeInterface|int|null $ttl,
        array $versions,
    ): bool {
        if (! ObservedTablePolicy::permits(CacheTag::merge($tags, array_keys($versions)))) {
            return false;
        }
        $store = $versions !== [] ? $this->store : $this->store($tags);

        return $store->put($key, [
            'value' => $value,
            'versions' => $versions
        ], $ttl)
            && $this->store->put($metaKey, $tags, $ttl);
    }

    private function readRevision(): ?string
    {
        try {
            return $this->revision();
        } catch (Throwable $e) {
            CustomLog::error('Observed cache revision read failed.', ['exception_class' => $e::class]);

            return null;
        }
    }

    private function publishObserved(?string $revision, callable $write): void
    {
        if ($this->scopePrefix !== '' && $revision === null) {
            return;
        }
        try {
            $this->publish($revision, $write);
        } catch (Throwable $e) {
            CustomLog::error('Observed cache publication failed.', ['exception_class' => $e::class]);
        }
    }

    private function scopeIdentity(): string
    {
        return spl_object_id($this->store->getStore()).':'.$this->scopePrefix;
    }

    private function withPopulationLock(
        string $name,
        int $lockSeconds,
        int $waitSeconds,
        callable $populate,
        callable $onTimeout,
        bool $fallBackOnFailure = false,
    ): mixed {
        try {
            $lock = $this->lock($name, max(1, $lockSeconds));
            $lock?->block(max(0, $waitSeconds));
        } catch (LockTimeoutException) {
            return $onTimeout();
        } catch (Throwable $e) {
            if (! $fallBackOnFailure) {
                throw $e;
            }
            CustomLog::error('Observed cache lock acquisition failed.', ['exception_class' => $e::class]);

            return $onTimeout();
        }

        try {
            return $populate();
        } finally {
            try {
                $lock?->release();
            } catch (Throwable $e) {
                if (! $fallBackOnFailure) {
                    throw $e;
                }
                CustomLog::error('Observed cache lock release failed.', ['exception_class' => $e::class]);
            }
        }
    }

    private function revision(?array $tags = null): ?string
    {
        return $this->scopePrefix !== '' && $this->supportsTags() && $tags !== []
            ? $this->store->get($this->scopePrefix.'revision', '')
            : null;
    }

    private function publish(?string $revision, callable $write): void
    {
        if ($revision === null) {
            $write();

            return;
        }

        $lock = $this->lock('cache-publication', 30);
        if ($lock === null) {
            return;
        }

        try {
            $lock->block(3, function () use ($revision, $write): void {
                if ($revision === $this->revision()) {
                    $write();
                }
            });
        } catch (LockTimeoutException) {
            return;
        }
    }
}
