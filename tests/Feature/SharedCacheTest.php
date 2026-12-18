<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Tests\Feature;

use Ak279642\LaravelInfrastructure\Cache\CacheManager;
use Ak279642\LaravelInfrastructure\Cache\ExternalWriteInvalidator;
use Ak279642\LaravelInfrastructure\Cache\SqlCacheDependency;
use Ak279642\LaravelInfrastructure\Tests\TestCase;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class SharedCacheTest extends TestCase
{
    private string $namespace;

    protected function defineEnvironment($app): void
    {
        $this->namespace = 'test-'.bin2hex(random_bytes(8));
        $store = getenv('INFRASTRUCTURE_REDIS_TEST') === '1' ? 'redis' : 'array';
        $app['config']->set('cache.default', $store);
        $app['config']->set('cache.stores.redis', [
            'driver' => 'redis',
            'connection' => 'cache'
        ]);
        $app['config']->set('database.redis.client', getenv('INFRASTRUCTURE_REDIS_CLIENT') ?: 'phpredis');
        $app['config']->set('database.redis.cache', [
            'host' => '127.0.0.1',
            'port' => (int) (getenv('INFRASTRUCTURE_REDIS_PORT') ?: 6379),
            'database' => 15
        ]);
        $app['config']->set('database.default', 'independent');
        foreach (['core_writer', 'core_reader', 'independent'] as $name) {
            $app['config']->set('database.connections.'.$name, [
                'driver' => 'sqlite',
                'database' => ':memory:'
            ]);
        }
        $app['config']->set('laravel-infrastructure.auto_invalidation.enabled', true);
        $app['config']->set('laravel-infrastructure.database.cache_identities', [
            'core_writer' => 'production:core',
            'core_reader' => 'production:core',
            'independent' => 'production:independent',
        ]);
        $app['config']->set('laravel-infrastructure.cache.namespace', $this->namespace.':buyback');
        $app['config']->set('laravel-infrastructure.cache.shared', [
            'core' => [
                'store' => $store,
                'namespace' => $this->namespace.':core',
                'databases' => ['production:core']
            ],
            'independent' => [
                'store' => $store,
                'namespace' => $this->namespace.':independent',
                'databases' => ['production:independent']
            ],
        ]);
    }

    public function test_observed_policy_rejects_sensitive_dependencies_on_fills_and_existing_hits(): void
    {
        $connection = DB::connection('core_writer');
        $connection->getSchemaBuilder()->create('customers', fn (Blueprint $table) => $table->id());
        $connection->table('customers')->insert(['id' => 1]);
        $cache = app(CacheManager::class);
        $tags = SqlCacheDependency::forTable('production:core', 'customers');
        $loads = 0;
        $load = function () use ($connection, &$loads): int {
            $loads++;
            return $connection->table('customers')->count();
        };
        $read = fn () => $cache->rememberObserved('policy-existing-hit', 60, $load, $tags, connection: $connection);

        self::assertSame(1, $read());
        self::assertSame(1, $read());
        self::assertSame(1, $loads);
        config()->set('laravel-infrastructure.cache.non_cacheable_shared_tables', ['production:core' => ['customers']]);
        self::assertSame(1, $read());
        self::assertSame(1, $read());
        self::assertSame(3, $loads);

        // No explicit table tag: the loader's observed SQL must still prevent publication.
        $implicit = fn () => $cache->rememberObserved('policy-implicit-dependency', 60, $load, [], connection: $connection);
        self::assertSame(1, $implicit());
        self::assertSame(1, $implicit());
        self::assertSame(5, $loads);
    }

    public function test_projects_share_core_values_and_locks_only_when_using_the_same_scope(): void
    {
        $buyback = app(CacheManager::class);
        $accessories = new CacheManager(app(Factory::class), namespace: $this->namespace.':accessories');
        $core = $buyback->shared('core');
        $core->putMany([
            'user:42' => 'core',
            'staff:42' => 'staff'
        ], 60, ['identity', 'directory']);
        $buyback->put('user:42', 'buyback', 60, ['directory', 'identity']);
        $accessories->put('user:42', 'accessories', 60, ['identity', 'directory']);

        self::assertSame(
            [
                'user:42' => 'core',
                'staff:42' => 'staff',
                'missing' => null
            ],
            $accessories->shared('core')
            ->many(['user:42', 'staff:42', 'missing'], ['directory', 'identity'])
        );
        self::assertSame('buyback', $buyback->get('user:42', tags: ['identity', 'directory']));
        self::assertFalse($core->flushAll());
        self::assertTrue($core->flushTags(['identity']));
        self::assertNull($core->get('user:42', tags: ['identity', 'directory']));
        self::assertSame('accessories', $accessories->get('user:42', tags: ['directory', 'identity']));

        $coreLock = $core->lock('user:42', 5);
        $alsoCore = $accessories->shared('core')->lock('user:42', 5);
        $localLock = $accessories->lock('user:42', 5);
        self::assertTrue($coreLock->get());
        try {
            self::assertFalse($alsoCore->get());
            self::assertTrue($localLock->get());
        } finally {
            $coreLock->release();
            $localLock->release();
        }
    }

    public function test_committed_core_writes_invalidate_shared_entries_across_aliases(): void
    {
        $writer = DB::connection('core_writer');
        $reader = DB::connection('core_reader');
        $writer->getSchemaBuilder()->create('users', fn (Blueprint $table) => $table->id());
        $independent = DB::connection('independent');
        $independent->getSchemaBuilder()->create('users', fn (Blueprint $table) => $table->id());
        $cache = app(CacheManager::class);
        $core = $cache->shared('core');
        $other = $cache->shared('independent');
        $tags = SqlCacheDependency::forTable('production:core', 'users');

        self::assertContains(SqlCacheDependency::tableTag($reader, 'users'), $tags);
        self::assertNotContains(SqlCacheDependency::tableTag($independent, 'users'), $tags);
        $core->put('users', 'core before', 60, $tags);
        $other->put('users', 'independent', 60, SqlCacheDependency::forTable('production:independent', 'users'));

        $writer->beginTransaction();
        $writer->table('users')->insert(['id' => 1]);
        self::assertSame('core before', $core->get('users', tags: $tags));
        $writer->rollBack();
        self::assertSame('core before', $core->get('users', tags: $tags));

        $writer->transaction(fn () => $writer->table('users')->insert(['id' => 1]));
        self::assertNull($core->get('users', tags: $tags));
        $independentTags = SqlCacheDependency::forTable('production:independent', 'users');
        self::assertSame('independent', $other->get('users', tags: $independentTags));

        $core->put('users', 'core after', 60, $tags);
        self::assertTrue(app(ExternalWriteInvalidator::class)->invalidateTables(['users'], $reader));
        self::assertNull($core->get('users', tags: $tags));
        self::assertSame('independent', $other->get('users', tags: $independentTags));
    }

    public function test_invalidation_during_a_shared_load_prevents_stale_publication(): void
    {
        $core = app(CacheManager::class)->shared('core');
        $tags = SqlCacheDependency::forTable('production:core', 'users');

        self::assertSame('before', $core->rememberWithDependencies(
            'users',
            60,
            function () use ($core, $tags): string {
                self::assertTrue($core->flushTags($tags));

                return 'before';
            },
            $tags
        ));
        self::assertSame('after', $core->rememberWithDependencies('users', 60, fn () => 'after', $tags));
        self::assertSame('after', $core->rememberWithDependencies('users', 60, fn () => 'unexpected', $tags));
    }

    public function test_nested_shared_reads_are_not_persisted_in_the_local_cache(): void
    {
        $cache = app(CacheManager::class);
        $core = $cache->shared('core');
        $tags = SqlCacheDependency::forTable('production:core', 'users');
        $core->put('users', 'before', 60, $tags);
        $read = fn () => $cache->rememberObserved('users', 60, fn () => $core->get('users', tags: $tags));

        self::assertSame('before', $read());
        $core->put('users', 'after', 60, $tags);
        self::assertSame('after', $read());
    }

    public function test_observed_negative_results_are_cached_and_bound_to_the_base_tags(): void
    {
        $core = app(CacheManager::class)->shared('core');
        $tags = SqlCacheDependency::forTable('production:core', 'users');
        self::assertNull($core->rememberObserved('missing', 60, fn () => null, $tags));
        self::assertNull($core->rememberObserved('missing', 60, fn () => 'unexpected', $tags));
        self::assertSame('different', $core->rememberObserved('missing', 60, fn () => 'different', ['other']));
        self::assertTrue($core->flushTags($tags));
        self::assertSame('now present', $core->rememberObserved('missing', 60, fn () => 'now present', $tags));
    }

    public function test_request_only_reads_are_never_published_by_a_nested_cache_loader(): void
    {
        $scope = app(CacheManager::class)->shared('core');
        $tags = SqlCacheDependency::forTable('production:core', 'users');

        self::assertSame('first request', $scope->rememberWithDependencies(
            'user',
            60,
            fn () => $scope->rememberForRequest('principal', fn () => 'first request'),
            $tags,
        ));

        self::assertSame('second request', $scope->rememberWithDependencies(
            'user',
            60,
            fn () => 'second request',
            $tags,
        ));
    }

    public function test_unknown_shared_scope_does_not_fall_back_to_the_local_cache(): void
    {
        $this->expectException(InvalidArgumentException::class);
        app(CacheManager::class)->shared('typo');
    }
}
