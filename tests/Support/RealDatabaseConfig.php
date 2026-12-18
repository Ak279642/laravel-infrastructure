<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Tests\Support;

use LogicException;

/** Explicitly enabled for disposable CI databases only. Never use production credentials. */
final class RealDatabaseConfig
{
    public static function enabled(): bool
    {
        return getenv('INFRASTRUCTURE_TEST_REAL_DB') === '1';
    }

    public static function connection(bool $reference = false): array
    {
        if (! self::enabled()) {
            throw new LogicException('Real database testing requires explicit opt-in.');
        }

        $driver = getenv('TEST_DB_DRIVER');
        $database = $reference ? 'infrastructure_reference_ci' : 'infrastructure_events_ci';
        $base = match ($driver) {
            'mysql' => [
                'driver' => 'mysql',
                'port' => 3306,
                'username' => 'root',
                'password' => 'root',
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'strict' => true
            ],
            'pgsql' => [
                'driver' => 'pgsql',
                'port' => 5432,
                'username' => 'postgres',
                'password' => 'postgres',
                'charset' => 'utf8',
                'schema' => 'public',
                'sslmode' => 'prefer'
            ],
            default => throw new LogicException('Expected mysql or pgsql in TEST_DB_DRIVER.'),
        };
        if ($reference) {
            $base['username'] = 'ci_reference';
            $base['password'] = 'ci_reference_password';
        }
        $base['port'] = (int) (getenv('TEST_DB_PORT') ?: $base['port']);

        return $base + [
            'host' => '127.0.0.1',
            'database' => $database,
            'prefix' => ''
        ];
    }
}
