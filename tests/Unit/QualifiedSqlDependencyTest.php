<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Tests\Unit;

use Ak279642\LaravelInfrastructure\Cache\SqlCacheDependency;
use Ak279642\LaravelInfrastructure\Tests\TestCase;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use InvalidArgumentException;

final class QualifiedSqlDependencyTest extends TestCase
{
    public function test_quoted_tables_aliases_and_nested_ctes_are_distinguished(): void
    {
        $sql = <<<'SQL'
WITH RECURSIVE tree AS (
    SELECT id FROM "identity"."users"
    UNION ALL SELECT child.id FROM "identity"."user links" AS child JOIN tree AS parent ON child.parent_id = parent.id
), ignored AS (
    SELECT id FROM "archive"."users" WHERE label = 'from pretend.join_me'
)
SELECT count(*) FROM "orders" AS o JOIN tree AS alias ON alias.id = o.id
WHERE NOT EXISTS (SELECT 1 FROM "billing"."receipts" AS r WHERE r.id = o.id)
UNION SELECT count(*) FROM "billing"."old.orders"
SQL;
        self::assertSame([
            'identity.users',
            'identity."user links"',
            'archive.users',
            'orders',
            'billing.receipts',
            'billing."old.orders"',
        ], SqlCacheDependency::readTables($sql));
        self::assertSame(['physical.entries'], SqlCacheDependency::readTables(
            'with entries as (select * from physical.entries) select * from entries',
        ));
        self::assertSame([], SqlCacheDependency::readTables('select * from dispatch_database_function()'));
        self::assertSame([], SqlCacheDependency::readTables('select * from orders; select * from other'));
    }

    public function test_mysql_qualification_resolves_against_a_physical_database_mapping(): void
    {
        $local = new MySqlConnection(null, 'orders_db', '', [
            'driver' => 'mysql',
            'name' => 'orders.client'
        ]);
        config()->set('laravel-infrastructure.database.cache_identities', ['orders.client' => 'production:orders']);
        config()->set('laravel-infrastructure.database.cache_qualified_identities', [
            'orders.client' => ['directory_db' => 'production:directory'],
        ]);

        self::assertSame(
            SqlCacheDependency::forTable('production:orders', 'orders')[1],
            SqlCacheDependency::tableTag($local, '`orders_db` . `orders`'),
        );
        self::assertSame(
            SqlCacheDependency::forTable('production:directory', 'users')[1],
            SqlCacheDependency::tableTag($local, '`directory_db`.`users`'),
        );
        self::assertNull(SqlCacheDependency::resolve($local, 'missing_db.users'));
        self::assertSame(['directory_db.users'], SqlCacheDependency::writeTables('UPDATE directory_db.users AS u SET name = ?'));
        self::assertSame(['directory_db.users'], SqlCacheDependency::writeTables('TRUNCATE TABLE directory_db.users'));
    }

    public function test_connection_aliases_resolve_to_the_same_identity_and_conflicts_are_rejected(): void
    {
        $details = [
            'driver' => 'mysql',
            'host' => 'mysql.internal',
            'port' => 3306,
            'database' => 'directory_db'
        ];
        config()->set('database.connections', [
            'main' => $details,
            'alias' => $details
        ]);
        config()->set('laravel-infrastructure.database.cache_identities', ['main' => 'production:directory']);
        $connection = new MySqlConnection(null, 'directory_db', '', $details + ['name' => 'alias']);
        self::assertSame('production:directory', SqlCacheDependency::configuredIdentity($connection));

        config()->set('laravel-infrastructure.database.cache_identities', [
            'main' => 'production:directory',
            'alias' => 'staging:directory',
        ]);
        $this->expectException(InvalidArgumentException::class);
        SqlCacheDependency::configuredIdentity($connection);
    }

    public function test_postgresql_schema_resolution_preserves_schema_and_rejects_ambiguous_search_paths(): void
    {
        $details = [
            'driver' => 'pgsql',
            'name' => 'pg-reader'
        ];
        $one = new PostgresConnection(null, 'db', 'prefix_', $details + ['search_path' => 'people']);
        $many = new PostgresConnection(null, 'db', '', $details + ['search_path' => ['people', 'billing']]);
        config()->set('laravel-infrastructure.database.cache_identities', ['pg-reader' => 'production:pg']);
        config()->set('laravel-infrastructure.database.cache_qualified_identities', [
            'pg-reader' => [
                'billing' => 'production:billing',
                'people' => 'production:pg'
            ],
        ]);

        self::assertSame(SqlCacheDependency::tableTag($one, 'people.users'), SqlCacheDependency::tableTag($one, 'users'));
        self::assertSame('people.prefix_users', SqlCacheDependency::physicalTable($one, 'people.users'));
        self::assertSame(SqlCacheDependency::forTable('production:billing', 'billing.users')[1], SqlCacheDependency::tableTag($one, 'billing.users'));
        self::assertNull(SqlCacheDependency::resolve($many, 'users'));
        self::assertNotNull(SqlCacheDependency::resolve($many, 'people.users'));
        self::assertNull(SqlCacheDependency::resolve($many, 'anotherdb.people.users'));
    }
}
