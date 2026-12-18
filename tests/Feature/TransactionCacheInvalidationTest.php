<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Tests\Feature;

use Ak279642\LaravelInfrastructure\Cache\CacheManager;
use Ak279642\LaravelInfrastructure\Cache\SqlCacheDependency;
use Ak279642\LaravelInfrastructure\Tests\TestCase;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PDOException;
use WeakReference;

final class TransactionCacheInvalidationTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('laravel-infrastructure.auto_invalidation.enabled', true);
        foreach (['left', 'right'] as $name) {
            $app['config']->set('database.connections.'.$name, [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'foreign_key_constraints' => true,
            ]);
        }
    }

    public function test_autocommit_and_outer_commit_invalidate_multiple_tables(): void
    {
        $connection = $this->connection();
        $connection->table('alpha')->insert(['id' => 1]);
        $this->assertCached($connection, null, 'beta');
        $this->prime($connection);
        $connection->beginTransaction();
        $connection->table('alpha')->insert(['id' => 2]);
        $connection->table('alpha')->insert(['id' => 3]);
        $connection->table('beta')->insert(['id' => 1]);
        $this->assertCached($connection, 'alpha', 'beta');
        $connection->commit();
        $this->assertCached($connection, null, null);
    }

    public function test_full_rollback_preserves_existing_cache_entries(): void
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        $connection->table('alpha')->insert(['id' => 1]);
        $connection->rollBack();
        $this->assertCached($connection, 'alpha', 'beta');
        self::assertSame(0, $connection->table('alpha')->count());
    }

    public function test_nested_commit_follows_the_outer_transaction_outcome(): void
    {
        $connection = $this->connection();
        foreach ([false, true] as $commit) {
            $connection->beginTransaction();
            $connection->table('alpha')->insert(['id' => 1]);
            $connection->transaction(fn () => $connection->table('beta')->insert(['id' => 1]));
            $this->assertCached($connection, 'alpha', 'beta');
            $commit ? $connection->commit() : $connection->rollBack();
            $this->assertCached($connection, $commit ? null : 'alpha', $commit ? null : 'beta');
        }
    }

    public function test_rolling_back_the_first_nested_write_preserves_a_later_outer_write(): void
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        $connection->beginTransaction();
        $connection->table('alpha')->insert(['id' => 1]);
        $connection->rollBack();
        $connection->table('beta')->insert(['id' => 1]);
        $connection->commit();
        $this->assertCached($connection, 'alpha', null);
    }

    public function test_rolling_back_to_an_earlier_savepoint_discards_all_later_changes(): void
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        $connection->table('alpha')->insert(['id' => 1]);
        $connection->beginTransaction();
        $connection->beginTransaction();
        $connection->table('beta')->insert(['id' => 1]);
        $connection->commit();
        $connection->rollBack(1);
        $connection->commit();
        $this->assertCached($connection, null, 'beta');
    }

    public function test_connections_and_recreated_connections_have_independent_state(): void
    {
        $left = $this->connection('left');
        $right = $this->connection('right');
        $left->beginTransaction();
        $right->beginTransaction();
        $left->table('alpha')->insert(['id' => 1]);
        $right->table('beta')->insert(['id' => 1]);
        $right->commit();
        $this->assertCached($right, 'alpha', null);
        $this->assertCached($left, 'alpha', 'beta');
        $pdo = WeakReference::create($left->getPdo());
        DB::purge('left');
        self::assertNull($pdo->get(), 'Pending invalidation must release a disconnected PDO.');
        $rebuilt = $this->connection('left');
        self::assertNotSame($left, $rebuilt);
        $rebuilt->transaction(fn () => $rebuilt->table('beta')->insert(['id' => 2]));
        $this->assertCached($rebuilt, 'alpha', null);
        self::assertSame(0, $rebuilt->table('alpha')->count());
    }

    public function test_failed_commit_does_not_flush_or_leak_state_into_the_next_transaction(): void
    {
        $connection = $this->connection();
        $connection->statement('CREATE TABLE child (parent_id INT REFERENCES alpha(id) DEFERRABLE INITIALLY DEFERRED)');
        $this->prime($connection);
        $cache = app(CacheManager::class);
        $child = SqlCacheDependency::tableTag($connection, 'child');
        $cache->put('child', 'saved', 60, [$child]);
        try {
            $connection->transaction(fn () => $connection->table('child')->insert(['parent_id' => 42]));
            self::fail('The deferred constraint should fail at commit.');
        } catch (PDOException) {
            $connection->getPdo()->rollBack();
        }
        self::assertSame('saved', $cache->get('child', tags: [$child]));
        $connection->transaction(fn () => $connection->table('beta')->insert(['id' => 5]));
        $this->assertCached($connection, 'alpha', null);
        self::assertSame('saved', $cache->get('child', tags: [$child]));
    }

    private function connection(string $name = 'left'): Connection
    {
        $connection = DB::connection($name);
        $connection->statement('CREATE TABLE alpha (id INT PRIMARY KEY)');
        $connection->statement('CREATE TABLE beta (id INT PRIMARY KEY)');
        $this->prime($connection);

        return $connection;
    }

    private function prime(Connection $connection): void
    {
        foreach (['alpha', 'beta'] as $table) {
            app(CacheManager::class)->put('state', $table, 60, [SqlCacheDependency::tableTag($connection, $table)]);
        }
    }

    private function assertCached(Connection $connection, ?string $alpha, ?string $beta): void
    {
        foreach ([
            'alpha' => $alpha,
            'beta' => $beta
        ] as $table => $value) {
            self::assertSame($value, app(CacheManager::class)->get('state', tags: [SqlCacheDependency::tableTag($connection, $table)]));
        }
    }
}
