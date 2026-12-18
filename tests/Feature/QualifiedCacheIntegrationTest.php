<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Tests\Feature;

use Ak279642\LaravelInfrastructure\Cache\CacheInvalidationOutbox;
use Ak279642\LaravelInfrastructure\Cache\CacheManager;
use Ak279642\LaravelInfrastructure\Cache\DependencyVersions;
use Ak279642\LaravelInfrastructure\Cache\SqlCacheDependency;
use Ak279642\LaravelInfrastructure\Database\Exceptions\ForeignServiceBoundaryException;
use Ak279642\LaravelInfrastructure\Database\Repositories\BaseRepository;
use Ak279642\LaravelInfrastructure\Events\EventSchema;
use Ak279642\LaravelInfrastructure\Events\RetryPolicy;
use Ak279642\LaravelInfrastructure\Models\ReferenceModel;
use Ak279642\LaravelInfrastructure\Tests\Support\RealDatabaseConfig;
use Ak279642\LaravelInfrastructure\Tests\TestCase;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use LogicException;
use PDOException;

final class QualifiedCacheIntegrationTest extends TestCase
{
    private bool $second = false;

    private string $namespace;

    protected function defineEnvironment($app): void
    {
        if (! RealDatabaseConfig::enabled() || getenv('INFRASTRUCTURE_REDIS_TEST') !== '1') {
            return;
        }
        $this->namespace ??= 'qualified-'.bin2hex(random_bytes(8));
        $app['config']->set('cache.default', 'array');
        $app['config']->set('cache.prefix', 'infra-tests:');
        $app['config']->set('cache.stores.versions', [
            'driver' => 'redis',
            'connection' => 'cache'
        ]);
        $app['config']->set('cache.stores.unavailable', [
            'driver' => 'redis',
            'connection' => 'unavailable'
        ]);
        $app['config']->set('database.redis.client', getenv('INFRASTRUCTURE_REDIS_CLIENT') ?: 'phpredis');
        $app['config']->set('database.redis.options.prefix', 'infra-tests-client:');
        $app['config']->set('database.redis.cache', [
            'host' => '127.0.0.1',
            'port' => (int) (getenv('INFRASTRUCTURE_REDIS_PORT') ?: 6379),
            'database' => 15,
        ]);
        $app['config']->set('database.redis.unavailable', [
            'host' => '127.0.0.1',
            'port' => 1,
            'timeout' => 0.2
        ]);
        $app['config']->set('laravel-infrastructure.cache.dependency_store', 'versions');
        $app['config']->set('laravel-infrastructure.cache.dependency_namespace', $this->namespace);
        $app['config']->set('laravel-infrastructure.auto_invalidation.enabled', true);
        $app['config']->set('laravel-infrastructure.database.migration_guard.enabled', true);

        $config = RealDatabaseConfig::connection();
        $name = $this->second ? 'application.secondary' : 'application.primary';
        $identity = $this->second ? 'integration:second' : 'integration:first';
        if ($config['driver'] === 'mysql') {
            $config['username'] = $this->second ? 'ci_second_app' : 'ci_first_app';
            $config['password'] = 'ci_app_password';
            $config['database'] = $this->second ? 'infrastructure_second_ci' : 'infrastructure_events_ci';
            $qualifier = $this->second ? 'infrastructure_events_ci' : 'infrastructure_second_ci';
        } else {
            $config['search_path'] = $this->second ? 'secondary' : 'public';
            $qualifier = $this->second ? 'public' : 'secondary';
        }
        $app['config']->set('app.name', $name);
        $app['config']->set('database.default', $name);
        $app['config']->set('database.connections', [$name => $config]);
        $app['config']->set('laravel-infrastructure.database.service_connection', $name);
        $app['config']->set('laravel-infrastructure.database.cache_identities', [$name => $identity]);
        $app['config']->set('laravel-infrastructure.database.cache_qualified_identities', [
            $name => [$qualifier => $this->second ? 'integration:first' : 'integration:second'],
        ]);
        $app['config']->set('laravel-infrastructure.cache.namespace', $this->namespace.':'.$name);
        $app['config']->set('laravel-infrastructure.cache.shared', [
            'directory' => [
                'store' => 'versions',
                'namespace' => $this->namespace.':directory',
                'databases' => ['integration:first', 'integration:second'],
            ],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (! RealDatabaseConfig::enabled() || getenv('INFRASTRUCTURE_REDIS_TEST') !== '1') {
            self::markTestSkipped('Requires disposable real databases and Redis.');
        }
    }

    public function test_two_applications_invalidate_foreign_repository_and_shared_results_in_both_directions(): void
    {
        $first = $this->app;
        $this->seedRecords('first');
        $second = $this->secondApplication($first);
        $this->using($second, fn () => $this->seedRecords('second'));

        $foreign = $this->foreignTable();
        $repository = new QualifiedRelationRepository(new QualifiedLocalRecord, app(CacheManager::class));
        $repository = $repository->filterQuery(fn ($query) => $query->with('related.profile'));
        $local = app(CacheManager::class);
        $shared = $local->shared('directory');
        $firstForeign = fn () => $repository->paginate(perPage: 1, page: 1)->items()[0]->related->name;
        $sharedRead = fn () => $shared->rememberObserved('both', 40, fn () => DB::table($foreign)->value('name'));
        $same = fn () => $local->rememberObserved('unrelated', 40, fn () => DB::table('independent_records')->value('name'));

        self::assertSame('second', $firstForeign());
        DB::enableQueryLog();
        self::assertSame('second', $firstForeign());
        self::assertSame([], DB::getQueryLog(), 'A repository cache hit issues no SQL.');
        self::assertSame('second', $sharedRead());
        self::assertSame('independent', $same());
        $tags = SqlCacheDependency::forTable(
            'integration:second',
            getenv('TEST_DB_DRIVER') === 'pgsql'
            ? 'secondary.qualified_records' : 'qualified_records'
        );
        self::assertTrue($shared->putWithDependencies('explicit', 'shared before', 40, $tags));
        $this->using($second, function () use ($tags): void {
            $shared = app(CacheManager::class)->shared('directory');
            self::assertSame('shared before', $shared->rememberWithDependencies('explicit', 40, fn () => 'unexpected', $tags));
        });
        $this->using($second, function (): void {
            $cache = app(CacheManager::class);
            $read = fn () => $cache->rememberObserved('reverse', 40, fn () => DB::table($this->foreignTable())->value('name'));
            self::assertSame('first', $read());
            $connection = DB::connection();
            $connection->transaction(fn () => $connection->table('qualified_records')->update(['name' => 'second committed']));
        });
        self::assertSame('second committed', $firstForeign());
        self::assertSame('second committed', $sharedRead());
        self::assertNull($shared->getWithDependencies('explicit', null, $tags));
        $manuallyTagged = [...$tags, 'projection:manual'];
        self::assertTrue($shared->putWithDependencies('manual', 'manual before', 40, $manuallyTagged));
        self::assertTrue($shared->flushTags(['projection:manual']));
        self::assertNull($shared->getWithDependencies('manual', null, $manuallyTagged));
        DB::flushQueryLog();
        self::assertSame('independent', $same());
        self::assertSame([], DB::getQueryLog(), 'An unrelated table remains a cache hit.');
        DB::transaction(fn () => DB::table('qualified_records')->update(['name' => 'first committed']));
        $this->using($second, function (): void {
            self::assertSame('first committed', app(CacheManager::class)->rememberObserved(
                'reverse',
                40,
                fn () => DB::table($this->foreignTable())->value('name'),
            ));
            self::assertNull(app(CacheManager::class)->get('unrelated'));
        });
    }

    public function test_qualified_relationships_and_foreign_writes_on_mysql(): void
    {
        if (getenv('TEST_DB_DRIVER') !== 'mysql') {
            self::markTestSkipped('Qualified Eloquent databases use MySQL.');
        }
        $first = $this->app;
        $this->seedRecords('first');
        $second = $this->secondApplication($first);
        $this->using($second, fn () => $this->seedRecords('second'));

        self::assertSame('second', QualifiedLocalRecord::with('related.profile')->first()->related->profile->name);
        self::assertSame(1, QualifiedLocalRecord::whereHas('related', fn ($query) => $query->where('status', 'active'))->count());
        self::assertSame(1, QualifiedLocalRecord::has('related')->count());
        self::assertSame(0, QualifiedLocalRecord::whereDoesntHave('related')->count());
        self::assertSame(1, QualifiedLocalRecord::whereRelation('related.profile', 'status', 'active')->count());
        $aggregate = QualifiedLocalRecord::withCount('related')->withExists('related')
            ->withSum('relatedMany', 'amount')->withAvg('relatedMany', 'amount')->with('relatedOne')->first();
        self::assertSame(1, (int) $aggregate->related_count);
        self::assertTrue($aggregate->related_exists);
        self::assertSame(7, (int) $aggregate->related_many_sum_amount);
        self::assertSame(7, (int) $aggregate->related_many_avg_amount);
        self::assertSame('second', $aggregate->relatedOne->name);
        self::assertSame('second', QualifiedForeignRecord::select('infrastructure_second_ci.qualified_records.name')->first()->name);

        foreach ([
            fn () => QualifiedForeignRecord::query()->update(['name' => 'blocked']),
            fn () => QualifiedForeignRecord::query()->delete(),
            fn () => QualifiedForeignRecord::query()->insert(['name' => 'blocked']),
            fn () => QualifiedForeignRecord::query()->truncate(),
            fn () => DB::table($this->foreignTable())->update(['name' => 'blocked']),
            fn () => DB::statement('alter table infrastructure_second_ci.qualified_records add forbidden int'),
        ] as $write) {
            try {
                $write();
                self::fail('The qualified write guard allowed a foreign mutation.');
            } catch (ForeignServiceBoundaryException) {
                self::assertSame('second', DB::table($this->foreignTable())->value('name'));
            }
        }

        DB::purge(DB::getDefaultConnection());
        try {
            DB::table($this->foreignTable())->delete();
            self::fail('A recreated connection lost its write guard.');
        } catch (ForeignServiceBoundaryException) {
            self::assertSame(1, DB::table($this->foreignTable())->count());
        }
        try {
            DB::connection()->getPdo()->exec("UPDATE infrastructure_second_ci.qualified_records SET name = 'blocked'");
            self::fail('Database privileges allowed a raw PDO foreign mutation.');
        } catch (PDOException $exception) {
            self::assertSame(1142, (int) $exception->errorInfo[1]);
        }

        self::assertSame(1, DB::table('infrastructure_events_ci.qualified_records')->update(['name' => 'local']));
    }

    public function test_invalidation_during_population_and_expired_versions_do_not_publish_stale_data(): void
    {
        $first = $this->app;
        $this->seedRecords('first');
        $second = $this->secondApplication($first);
        $this->using($second, fn () => $this->seedRecords('second'));
        $cache = app(CacheManager::class);
        $loader = fn () => DB::table($this->foreignTable())->value('name');

        self::assertSame('second', $cache->rememberObserved(
            'overlap',
            40,
            function () use ($second, $loader): string {
                $value = $loader();
                $this->using($second, fn () => DB::table('qualified_records')->update(['name' => 'raced']));

                return $value;
            }
        ));
        self::assertSame('raced', $cache->rememberObserved('overlap', 40, $loader));
        self::assertSame('raced', $cache->rememberObserved('nested-inner', 40, $loader));
        $outer = fn () => $cache->rememberObserved('nested-outer', 40, fn () => $cache->rememberObserved('nested-inner', 40, $loader));
        self::assertSame('raced', $outer());
        $this->using($second, fn () => DB::table('qualified_records')->update(['name' => 'nested changed']));
        self::assertSame('nested changed', $outer());

        $reads = 0;
        $expired = function () use (&$reads, $loader): string {
            $reads++;

            return $loader();
        };
        $cache->rememberObserved('expiry', 1, $expired);
        $cache->rememberObserved('expiry', 1, $expired);
        self::assertSame(1, $reads);
        $this->travel(2)->seconds();
        $cache->rememberObserved('expiry', 1, $expired);
        $this->travelBack();
        self::assertSame(2, $reads);
    }

    public function test_durable_outbox_replays_a_committed_invalidation_after_redis_failure(): void
    {
        $this->seedRecords('before');
        $connection = DB::connection();
        EventSchema::down($connection);
        EventSchema::up($connection);
        config()->set('laravel-infrastructure.auto_invalidation.durable', true);
        $outbox = app(CacheInvalidationOutbox::class);
        $cache = app(CacheManager::class);
        $read = fn () => $cache->rememberObserved('durable', 45, fn () => DB::table('qualified_records')->value('name'));
        self::assertSame('before', $read());

        $connection->beginTransaction();
        $connection->beginTransaction();
        $connection->table('qualified_records')->update(['name' => 'rolled back']);
        $connection->rollBack();
        $connection->table('qualified_records')->update(['name' => 'after']);
        self::assertSame(1, $connection->table('outbox_events')->count());
        config()->set('laravel-infrastructure.cache.dependency_store', 'unavailable');
        $connection->commit();
        self::assertSame('after', $read());
        self::assertSame(1, $outbox->store($connection)->statusCounts()['pending']);
        $publisher = $outbox->publisher($connection, new RetryPolicy(maxAttempts: 1));
        self::assertSame('rejected', $publisher->runOnce());
        self::assertSame(1, $outbox->store($connection)->statusCounts()['failed']);
        $failed = (int) $connection->table('outbox_events')->value('id');
        self::assertTrue($outbox->store($connection)->replayFailed($failed));
        config()->set('laravel-infrastructure.cache.dependency_store', 'versions');
        self::assertSame('delivered', $publisher->runOnce());
        self::assertSame('idle', $publisher->runOnce());
        self::assertSame('after', $read());
        self::assertSame(1, $outbox->store($connection)->statusCounts()['delivered']);
        self::assertNotNull(DependencyVersions::fence());
    }

    public function test_selective_durable_policy_preserves_other_writes_and_replays_protected_writes(): void
    {
        $this->seedRecords('before');
        $connection = DB::connection();
        EventSchema::down($connection);
        EventSchema::up($connection);
        config()->set('laravel-infrastructure.auto_invalidation.durable', true);
        config()->set('laravel-infrastructure.auto_invalidation.durable_tables', ['qualified_records']);
        $outbox = app(CacheInvalidationOutbox::class);

        $connection->table('independent_records')->update(['name' => 'ordinary']);
        self::assertSame(0, $connection->table('outbox_events')->count());
        try {
            $connection->table('qualified_records')->update(['name' => 'illegal']);
            self::fail('Protected write outside a transaction was allowed.');
        } catch (LogicException $error) {
            self::assertStringContainsString('requires an active local Laravel transaction', $error->getMessage());
        }
        self::assertSame('before', $connection->table('qualified_records')->value('name'));
        $connection->beginTransaction();
        $connection->table('independent_records')->update(['name' => 'ordinary first']);
        $connection->beginTransaction();
        $connection->table('qualified_records')->update(['name' => 'rolled back']);
        $connection->rollBack();
        self::assertSame(0, $connection->table('outbox_events')->count());
        $connection->table('qualified_records')->update(['name' => 'after']);
        self::assertSame(1, $connection->table('outbox_events')->count());
        config()->set('laravel-infrastructure.cache.dependency_store', 'unavailable');
        $connection->commit();
        self::assertSame(1, $outbox->store($connection)->statusCounts()['pending']);
        config()->set('laravel-infrastructure.cache.dependency_store', 'versions');
        self::assertSame('delivered', $outbox->publisher($connection, new RetryPolicy)->runOnce());
        self::assertSame('after', $connection->table('qualified_records')->value('name'));
    }

    public function test_independent_queries_and_the_fallback_without_dependency_validation(): void
    {
        $first = $this->app;
        $this->seedRecords('first');
        $second = $this->secondApplication($first);
        $this->using($second, fn () => $this->seedRecords('second'));
        $connections = config('database.connections');
        $connection = $connections[DB::getDefaultConnection()];
        if (getenv('TEST_DB_DRIVER') === 'pgsql') {
            $connection['search_path'] = 'secondary';
        } else {
            $connection['database'] = 'infrastructure_second_ci';
        }
        config()->set('database.connections', $connections + ['separate_reader' => $connection]);
        config()->set('laravel-infrastructure.database.reference_connections', ['separate_reader']);
        config()->set('laravel-infrastructure.database.cache_identities', config('laravel-infrastructure.database.cache_identities') + [
            'separate_reader' => 'integration:second',
        ]);

        $cache = app(CacheManager::class);
        $loads = 0;
        $loader = function () use (&$loads): string {
            $loads++;

            return DB::connection('separate_reader')->table('qualified_records')->value('name');
        };
        $read = fn () => $cache->rememberObserved('separate-read', 40, $loader);
        self::assertSame('second', $read());
        self::assertSame('second', $read());
        self::assertSame(1, $loads);
        $this->using($second, fn () => DB::table('qualified_records')->update(['name' => 'updated']));
        self::assertSame('updated', $read());
        config()->set('laravel-infrastructure.cache.dependency_store', null);
        self::assertSame('updated', $read());
        self::assertSame('updated', $read());
        self::assertSame(4, $loads);
    }

    private function seedRecords(string $name): void
    {
        $connection = DB::connection();
        foreach (['qualified_records', 'independent_records'] as $table) {
            $connection->statement("CREATE TABLE IF NOT EXISTS {$table} (id BIGINT PRIMARY KEY, related_id BIGINT, name VARCHAR(64), status VARCHAR(64), amount INTEGER)");
            $connection->table($table)->delete();
            $connection->table($table)->insert([
                'id' => 1,
                'related_id' => 1,
                'name' => $table === 'qualified_records' ? $name : 'independent',
                'status' => 'active',
                'amount' => 7,
            ]);
        }
    }

    private function foreignTable(): string
    {
        $qualified = config('laravel-infrastructure.database.cache_qualified_identities')[DB::getDefaultConnection()];

        return array_key_first($qualified).'.qualified_records';
    }

    private function secondApplication($first)
    {
        $this->second = true;
        try {
            return $this->createApplication();
        } finally {
            $this->second = false;
            $this->activate($first);
        }
    }

    private function using($application, callable $callback): mixed
    {
        $previous = Container::getInstance();
        $this->activate($application);
        try {
            return $callback();
        } finally {
            $this->activate($previous);
        }
    }

    private function activate($application): void
    {
        Container::setInstance($application);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($application);
        Model::setConnectionResolver($application['db']);
        Model::setEventDispatcher($application['events']);
    }
}

final class QualifiedRelationRepository extends BaseRepository {}

final class QualifiedLocalRecord extends Model
{
    protected $table = 'qualified_records';

    public function related()
    {
        return $this->belongsTo(QualifiedForeignRecord::class, 'related_id');
    }

    public function relatedOne()
    {
        return $this->hasOne(QualifiedForeignRecord::class, 'related_id');
    }

    public function relatedMany()
    {
        return $this->hasMany(QualifiedForeignRecord::class, 'related_id');
    }
}

final class QualifiedForeignRecord extends ReferenceModel
{
    public function getTable()
    {
        $map = config('laravel-infrastructure.database.cache_qualified_identities')[DB::getDefaultConnection()];

        return array_key_first($map).'.qualified_records';
    }

    public function profile()
    {
        return $this->belongsTo(self::class, 'related_id');
    }
}
