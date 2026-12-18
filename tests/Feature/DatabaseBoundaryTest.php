<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Tests\Feature;

use Ak279642\LaravelInfrastructure\Database\Exceptions\ForeignServiceBoundaryException;
use Ak279642\LaravelInfrastructure\Database\Exceptions\ReadOnlyConnectionException;
use Ak279642\LaravelInfrastructure\Database\Exceptions\ReadOnlyReferenceModelException;
use Ak279642\LaravelInfrastructure\Database\MigrationConnectionGuard;
use Ak279642\LaravelInfrastructure\Database\ReadOnlyConnectionGuard;
use Ak279642\LaravelInfrastructure\Database\ServiceConnectionRegistry;
use Ak279642\LaravelInfrastructure\Models\Concerns\GuardsForeignOwnedModel;
use Ak279642\LaravelInfrastructure\Models\ReferenceModel;
use Ak279642\LaravelInfrastructure\Tests\TestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

final class DatabaseBoundaryTest extends TestCase
{
    private function configureConnection(string $name): void
    {
        // Laravel DatabaseManager expects literal keys, not nested dot paths.
        $connections = config('database.connections', []);
        $connections[$name] = [
            'driver' => 'sqlite',
            'database' => ':memory:'
        ];
        config()->set('database.connections', $connections);
    }

    public function test_service_connection_registry_uses_configured_connection_names(): void
    {
        $this->configureConnection('example.core');
        config()->set('laravel-infrastructure.database.service_connections', ['core' => 'example.core']);

        $registry = $this->app->make(ServiceConnectionRegistry::class);

        self::assertSame('example.core', $registry->nameFor('core'));
        self::assertTrue($registry->isConfigured('core'));
        self::assertFalse($registry->isConfigured('buyback'));
        self::assertSame('accessories', $registry->nameFor('accessories'));
    }

    public function test_service_connection_registry_rejects_invalid_service_names(): void
    {
        $registry = $this->app->make(ServiceConnectionRegistry::class);

        $this->expectException(InvalidArgumentException::class);
        $registry->nameFor('../core');
    }

    public function test_service_connection_registry_reports_missing_services(): void
    {
        $registry = $this->app->make(ServiceConnectionRegistry::class);

        $this->expectException(RuntimeException::class);
        $registry->assertConfigured(['core', 'buyback']);
    }

    public function test_migration_guard_classifies_schema_changes_and_indirect_execution(): void
    {
        foreach ([
            'CREATE TABLE users (id BIGINT)',
            '/* migration */ ALTER TABLE users ADD name VARCHAR(100)',
            'DROP TABLE users',
            'TRUNCATE TABLE users',
            'RENAME TABLE old_users TO users',
            'GRANT SELECT ON core.* TO app',
            'CALL perform_schema_change()',
            'DO $$ BEGIN EXECUTE \'ALTER TABLE users ADD name text\'; END $$',
            '/*!50000 DROP TABLE users */',
        ] as $query) {
            self::assertTrue(
                MigrationConnectionGuard::requiresOwnedConnection($query),
                "Expected query to be classified as schema-changing: {$query}",
            );
        }

        self::assertFalse(MigrationConnectionGuard::requiresOwnedConnection('SELECT * FROM users'));
        self::assertFalse(MigrationConnectionGuard::requiresOwnedConnection('UPDATE users SET active = 1'));
    }

    public function test_migration_guard_blocks_foreign_schema_changes_before_execution(): void
    {
        $this->configureConnection('example.buyback');
        $this->configureConnection('example.core');
        config()->set('laravel-infrastructure.database.service_connection', 'example.buyback');
        config()->set('laravel-infrastructure.database.owned_connections', ['example.buyback']);
        config()->set('laravel-infrastructure.database.migration_guard.enabled', true);

        $database = $this->app->make(DatabaseManager::class);
        $guard = new MigrationConnectionGuard($database);
        $guard->register();

        $this->expectException(ForeignServiceBoundaryException::class);
        $database->connection('example.core')->pretend(
            static fn (Connection $connection) => $connection->statement('CREATE TABLE users (id INTEGER)'),
        );
    }

    public function test_migration_guard_allows_ddl_on_owned_connection(): void
    {
        $this->configureConnection('example.buyback');
        config()->set('laravel-infrastructure.database.service_connection', 'example.buyback');
        config()->set('laravel-infrastructure.database.owned_connections', ['example.buyback']);
        config()->set('laravel-infrastructure.database.migration_guard.enabled', true);

        $database = $this->app->make(DatabaseManager::class);
        (new MigrationConnectionGuard($database))->register();

        $queries = $database->connection('example.buyback')->pretend(
            static fn (Connection $connection) => $connection->statement('CREATE TABLE users (id INTEGER)'),
        );

        self::assertCount(1, $queries);
    }

    public function test_read_only_guard_blocks_mutations_before_execution(): void
    {
        $this->configureConnection('example.core');
        config()->set('laravel-infrastructure.database.reference_connections', ['example.core']);

        $database = $this->app->make(DatabaseManager::class);
        (new ReadOnlyConnectionGuard($database))->register();

        $this->expectException(ReadOnlyConnectionException::class);
        $database->connection('example.core')->pretend(
            static fn (Connection $connection) => $connection->statement('UPDATE users SET active = 0'),
        );
    }

    public function test_read_only_guard_allows_selects_before_execution(): void
    {
        $this->configureConnection('example.core');
        config()->set('laravel-infrastructure.database.reference_connections', ['example.core']);

        $database = $this->app->make(DatabaseManager::class);
        (new ReadOnlyConnectionGuard($database))->register();

        $queries = $database->connection('example.core')->pretend(
            static fn (Connection $connection) => $connection->select('SELECT 1'),
        );

        self::assertCount(1, $queries);
    }

    public function test_read_only_guard_allows_selects_and_read_only_ctes(): void
    {
        foreach ([
            'SELECT * FROM users',
            '/* lookup */ SELECT id FROM users',
            'WITH active_users AS (SELECT id FROM users WHERE active = 1) SELECT * FROM active_users',
            'SHOW TABLES',
            'DESCRIBE users',
            'PRAGMA table_info(users)',
            "SELECT 'a;b' FROM users",
        ] as $query) {
            self::assertTrue(
                ReadOnlyConnectionGuard::isReadOnlyStatement($query),
                "Expected a read-only statement to be permitted: {$query}",
            );
        }
    }

    public function test_read_only_guard_rejects_mutations_and_select_into(): void
    {
        foreach ([
            'INSERT INTO users (id) VALUES (1)',
            'UPDATE users SET active = 0',
            'DELETE FROM users',
            'REPLACE INTO users (id) VALUES (1)',
            'CREATE TABLE copied_users AS SELECT * FROM users',
            'SELECT * INTO copied_users FROM users',
            'SELECT * FROM users FOR UPDATE',
            'SELECT * FROM users LOCK IN SHARE MODE',
            'PRAGMA foreign_keys = OFF',
            'WITH active_users AS (SELECT id FROM users) UPDATE users SET active = 0',
            'WITH active_users AS (SELECT id FROM users) DELETE FROM users',
            'SELECT 1; SELECT 2',
            'WITH removed AS (DELETE FROM users RETURNING id) SELECT * FROM removed',
            'EXPLAIN (ANALYZE TRUE) DELETE FROM users',
            'EXPLAIN ANALYZE SELECT * FROM users',
            'SELECT * FROM users FOR NO KEY UPDATE',
            'SELECT * FROM users FOR KEY SHARE',
            '/*!50000 SELECT * FROM users */',
            '/*M!100100 DELETE FROM users */',
            'SELECT 1; -- first query
 SELECT 2',
        ] as $query) {
            self::assertFalse(
                ReadOnlyConnectionGuard::isReadOnlyStatement($query),
                "Expected query to be blocked on a read-only connection: {$query}",
            );
        }
    }

    public function test_recreated_reference_connection_keeps_the_provider_guard(): void
    {
        $this->configureConnection('example.core');
        config()->set('laravel-infrastructure.database.reference_connections', ['example.core']);
        $database = $this->app->make(DatabaseManager::class);
        $first = $database->connection('example.core');
        $database->purge('example.core');
        $second = $database->connection('example.core');
        self::assertNotSame($first, $second);
        $this->expectException(ReadOnlyConnectionException::class);
        $second->pretend(static fn (Connection $connection) => $connection->statement('DELETE FROM users'));
    }

    public function test_reference_model_uses_only_an_explicitly_guarded_reference_connection(): void
    {
        config()->set('laravel-infrastructure.database.reference_connection', 'example.core');
        config()->set('laravel-infrastructure.database.reference_connections', ['example.core']);

        $model = new class extends ReferenceModel
        {
            protected $table = 'users';
        };

        self::assertSame('example.core', $model->getConnectionName());

        config()->set('laravel-infrastructure.database.reference_connections', []);

        $this->expectException(LogicException::class);
        $model->getConnectionName();
    }

    public function test_reference_model_rejects_model_instance_writes(): void
    {
        config()->set('laravel-infrastructure.database.reference_connection', 'example.core');
        config()->set('laravel-infrastructure.database.reference_connections', ['example.core']);

        $model = new class extends ReferenceModel
        {
            protected $table = 'users';
        };

        $this->expectException(ReadOnlyReferenceModelException::class);
        $model->save();
    }

    public function test_qualified_guard_registers_already_established_connections_and_blocks_foreign_locks(): void
    {
        $this->configureConnection('example.buyback');
        $database = $this->app->make(DatabaseManager::class);
        $connection = $database->connection('example.buyback');
        config()->set('laravel-infrastructure.database.qualified_write_guard', true);
        config()->set('laravel-infrastructure.database.migration_guard.enabled', false);
        (new MigrationConnectionGuard($database))->register();

        self::assertCount(1, $connection->pretend(static fn (Connection $db) => $db->select('SELECT * FROM main.customers FOR UPDATE')));
        foreach ([
            'SELECT * FROM central.customers FOR UPDATE',
            'SELECT * FROM central.customers LOCK IN SHARE MODE',
            'SELECT * FROM main.orders JOIN central.customers ON orders.customer_id = customers.id FOR UPDATE',
            'UPDATE central.customers SET active = 0',
        ] as $statement) {
            try {
                $connection->pretend(static fn (Connection $db) => $db->statement($statement));
                self::fail('Foreign locking read or mutation was allowed: '.$statement);
            } catch (ForeignServiceBoundaryException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_conditional_reference_guard_rejects_instance_writes_before_events(): void
    {
        $model = new class extends Model
        {
            use GuardsForeignOwnedModel;

            protected $table = 'central.customers';

            protected function isForeignOwnedReference(): bool
            {
                return true;
            }
        };
        foreach ([
            fn () => $model->save(),
            fn () => $model->delete()
        ] as $operation) {
            try {
                $operation();
                self::fail('Foreign-owned model accepted a write.');
            } catch (ReadOnlyReferenceModelException) {
                self::assertTrue(true);
            }
        }
    }
}
