<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Tests\Feature;

use Ak279642\LaravelInfrastructure\Cache\CacheManager;
use Ak279642\LaravelInfrastructure\Cache\CacheTtl;
use Ak279642\LaravelInfrastructure\Database\Repositories\BaseRepository;
use Ak279642\LaravelInfrastructure\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

final class RepositoryCacheLifetimeTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]);
        $app['config']->set('cache.default', 'array');
        if (getenv('INFRASTRUCTURE_REDIS_TEST') !== '1') {
            return;
        }
        $app['config']->set('cache.stores.versions', ['driver' => 'redis', 'connection' => 'cache']);
        $app['config']->set('database.redis.client', getenv('INFRASTRUCTURE_REDIS_CLIENT') ?: 'predis');
        $app['config']->set('database.redis.options.prefix', '');
        $app['config']->set('database.redis.cache', ['host' => '127.0.0.1', 'port' => 6379, 'database' => 15]);
        $app['config']->set('laravel-infrastructure.cache.dependency_store', 'versions');
        $app['config']->set('laravel-infrastructure.cache.dependency_namespace', 'repository-lifetime-'.bin2hex(random_bytes(12)));
        $app['config']->set('laravel-infrastructure.cache.dependency_max_ttl', 60);
        $app['config']->set('laravel-infrastructure.auto_invalidation.enabled', true);
    }

    public function test_repository_ttl_survives_the_old_cap_and_writes_still_invalidate(): void
    {
        if (getenv('INFRASTRUCTURE_REDIS_TEST') !== '1') {
            self::markTestSkipped('Requires Redis for dependency version validation.');
        }
        Schema::create('repository_lifetime_records', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        DB::table('repository_lifetime_records')->insert(['id' => 1, 'name' => 'Original']);
        $repository = new LifetimeRepository(new LifetimeRecord, app(CacheManager::class));

        self::assertSame('Original', $repository->name());
        $this->travel(61)->seconds();
        self::assertSame('Original', $repository->name());
        self::assertSame(1, $repository->loads);

        $store = Cache::store('versions')->getStore();
        $pattern = $store->getPrefix().'{infra-db-'.hash('sha256', config('laravel-infrastructure.cache.dependency_namespace')).'}:*';
        $keys = $store->connection()->keys($pattern);
        self::assertNotEmpty($keys);
        foreach ($keys as $key) {
            self::assertSame(1, $store->connection()->expire($key, 1));
        }
        self::assertSame('Original', $repository->name());
        sleep(2);
        self::assertSame('Original', $repository->name());
        self::assertSame(1, $repository->loads);

        DB::table('repository_lifetime_records')->where('id', 1)->update(['name' => 'Updated']);
        self::assertSame('Updated', $repository->name());
        self::assertSame(2, $repository->loads);

        $this->travel(CacheTtl::HOUR + 1)->seconds();
        self::assertSame('Updated', $repository->name());
        self::assertSame(3, $repository->loads);
        $this->travelBack();
    }
}

final class LifetimeRepository extends BaseRepository
{
    protected ?int $cacheTtl = CacheTtl::HOUR;

    public int $loads = 0;

    public function name(): string
    {
        return $this->cacheRemember('name', function (): string {
            $this->loads++;

            return $this->query()->whereKey(1)->value('name');
        });
    }
}

final class LifetimeRecord extends Model
{
    protected $table = 'repository_lifetime_records';

    public $timestamps = false;
}
