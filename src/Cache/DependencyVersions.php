<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Cache;

use Ak279642\LaravelInfrastructure\Logging\CustomLog;
use Illuminate\Cache\RedisStore;
use Illuminate\Redis\Connections\PhpRedisConnection;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Shared database generations, independent of application cache namespaces. */
final class DependencyVersions
{
    private const SNAPSHOT = <<<'LUA'
local result = {}
for i, key in ipairs(KEYS) do
    local value = redis.call('GET', key)
    if not value then
        if ARGV[1] == '' then return {} end
        value = ARGV[1]
        redis.call('SET', key, value)
    else
        redis.call('PERSIST', key)
    end
    result[i] = value
end
return result
LUA;

    private const ADVANCE = <<<'LUA'
for _, key in ipairs(KEYS) do
    redis.call('SET', key, ARGV[1])
end
return 1
LUA;

    private const FENCE = 'publication';

    public static function enabled(): bool
    {
        return config('laravel-infrastructure.cache.dependency_store') !== null;
    }

    public static function validateConfiguration(): void
    {
        if (! self::enabled()) {
            return;
        }
        $store = config('laravel-infrastructure.cache.dependency_store');
        $namespace = config('laravel-infrastructure.cache.dependency_namespace');
        if (
            ! is_string($store)
            || (config("cache.stores.{$store}")['driver'] ?? null) !== 'redis'
            || ! is_string($namespace)
            || trim($namespace) === ''
        ) {
            throw new InvalidArgumentException('Database dependency versions require a Redis cache store and a dependency namespace.');
        }
        if (! (bool) config('laravel-infrastructure.auto_invalidation.enabled', false)) {
            throw new InvalidArgumentException('Database dependency versions require automatic SQL invalidation.');
        }
    }

    /** @return list<string> */
    public static function tags(array $tags): array
    {
        $dependencies = array_values(array_filter($tags, static fn (string $tag): bool => str_starts_with($tag, 'infra:db')));
        sort($dependencies, SORT_STRING);

        return $dependencies;
    }

    public static function fence(): ?string
    {
        return self::snapshot([], true)[self::FENCE] ?? null;
    }

    /**
     * Capture a fill only if no invalidation crossed its SQL reads. Hits
     * compare dependency tokens only, so unrelated writes leave them valid.
     *
     * @return array<string, string>|null
     */
    public static function publication(array $tags, ?string $fence): ?array
    {
        if ($fence === null) {
            return null;
        }
        $snapshot = self::snapshot($tags, true);
        if (($snapshot[self::FENCE] ?? null) !== $fence) {
            return null;
        }
        unset($snapshot[self::FENCE]);

        return $snapshot;
    }

    public static function current(array $versions): bool
    {
        return $versions !== [] && self::snapshot(array_keys($versions), false) === $versions;
    }

    public static function advance(array $tags): void
    {
        if (! self::enabled() || ($tags = self::tags($tags)) === []) {
            return;
        }
        $store = self::store();
        $keys = self::keys($store, [self::FENCE, ...$tags]);
        if ((int) self::evaluate($store, self::ADVANCE, $keys, [self::token()]) !== 1) {
            throw new RuntimeException('Redis did not advance database cache dependencies.');
        }
    }

    /** @return array<string, string>|null */
    private static function snapshot(array $tags, bool $initialize): ?array
    {
        $names = $initialize ? [self::FENCE, ...self::tags($tags)] : $tags;
        try {
            $store = self::store();
            $keys = self::keys($store, $names);
            $values = self::evaluate($store, self::SNAPSHOT, $keys, [$initialize ? self::token() : '']);

            return is_array($values) && count($values) === count($names) ? array_combine($names, $values) : null;
        } catch (Throwable $e) {
            CustomLog::error('Database cache dependency validation failed.', ['exception_class' => $e::class]);

            return null;
        }
    }

    private static function store(): RedisStore
    {
        $store = app('cache')->store(config('laravel-infrastructure.cache.dependency_store'))->getStore();
        if (! $store instanceof RedisStore) {
            throw new RuntimeException('Database dependency versions require a Redis store.');
        }

        return $store;
    }

    private static function evaluate(RedisStore $store, string $script, array $keys, array $arguments): mixed
    {
        $connection = $store->connection();

        // Laravel's PhpRedis adapter rearranges EVAL's arguments for the extension.
        return $connection instanceof PhpRedisConnection
            ? $connection->eval($script, count($keys), ...[...$keys, ...$arguments])
            : $connection->command('eval', [$script, count($keys), ...$keys, ...$arguments]);
    }

    private static function keys(RedisStore $store, array $names): array
    {
        // The Redis client applies its own prefix. Add Laravel's cache store
        // prefix once, and colocate all version keys in the same cluster slot.
        $namespace = hash('sha256', config('laravel-infrastructure.cache.dependency_namespace'));
        $prefix = $store->getPrefix().'{infra-db-'.$namespace.'}:';

        return array_map(static fn (string $name): string => $prefix.hash('sha256', $name), $names);
    }

    private static function token(): string
    {
        return bin2hex(random_bytes(16));
    }
}
