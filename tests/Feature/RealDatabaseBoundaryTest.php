<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Tests\Feature;

use Ak279642\LaravelInfrastructure\Database\Exceptions\ReadOnlyConnectionException;
use Ak279642\LaravelInfrastructure\Tests\Support\RealDatabaseConfig;
use Ak279642\LaravelInfrastructure\Tests\TestCase;
use Illuminate\Database\Connection;
use PDOException;

final class RealDatabaseBoundaryTest extends TestCase
{
    private function reference(): Connection
    {
        if (! RealDatabaseConfig::enabled()) {
            self::markTestSkipped('Requires explicitly provisioned disposable MySQL/PostgreSQL CI databases.');
        }
        $name = 'example.core';
        config()->set('database.connections', array_merge(config('database.connections'), [$name => RealDatabaseConfig::connection(true)]));
        config()->set('laravel-infrastructure.database.reference_connections', [$name]);

        return $this->app['db']->connection($name);
    }

    public function test_database_credentials_deny_raw_pdo_mutations_even_without_package_guard(): void
    {
        $connection = $this->reference();
        $pdo = $connection->getPdo();
        self::assertSame('reference', $pdo->query('SELECT label FROM reference_records WHERE id = 1')->fetchColumn());
        foreach ([
            "INSERT INTO reference_records (id, label) VALUES (2, 'write')",
            "UPDATE reference_records SET label = 'write' WHERE id = 1",
            'DELETE FROM reference_records WHERE id = 1',
            'CREATE TABLE unauthorized_ci_table (id BIGINT)',
        ] as $sql) {
            try {
                $pdo->exec($sql);
                self::fail('Read-only database credentials allowed a prohibited statement.');
            } catch (PDOException $exception) {
                // PostgreSQL insufficient_privilege; MySQL syntax/access violation (1142 command denied).
                self::assertContains((string) $exception->getCode(), ['42501', '42000']);
                if ($connection->getDriverName() === 'mysql') {
                    self::assertContains((int) ($exception->errorInfo[1] ?? 0), [1044, 1142]);
                }
            }
        }
        self::assertSame('reference', $pdo->query('SELECT label FROM reference_records WHERE id = 1')->fetchColumn());
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM reference_records')->fetchColumn());
    }

    public function test_recreated_real_connection_denies_mutations_at_laravel_boundary(): void
    {
        $connection = $this->reference();
        self::assertSame('reference', $connection->table('reference_records')->where('id', 1)->value('label'));
        $database = $this->app['db'];
        $database->purge('example.core');
        $recreated = $database->connection('example.core');
        self::assertNotSame($connection, $recreated);
        $this->expectException(ReadOnlyConnectionException::class);
        $recreated->table('reference_records')->where('id', 1)->update(['label' => 'write']);
    }
}
