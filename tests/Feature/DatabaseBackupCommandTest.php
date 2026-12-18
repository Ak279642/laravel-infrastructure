<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Tests\Feature;

use Ak279642\LaravelInfrastructure\Console\Commands\DatabaseBackupCommand;
use Ak279642\LaravelInfrastructure\Tests\TestCase;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;

final class DatabaseBackupCommandTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
    }

    public function test_backup_command_is_registered(): void
    {
        $this->artisan(
            'infrastructure:database-backup',
            ['--help' => true],
        )->assertSuccessful();
    }

    public function test_backup_command_fails_cleanly_for_unsupported_driver(): void
    {
        $this->artisan('infrastructure:database-backup')
            ->expectsOutputToContain(
            'Database backup driver [sqlite] is not supported.',
        )
            ->assertFailed();
    }

    public function test_backup_command_resolves_literal_dot_connection_name(): void
    {
        $connections = config('database.connections', []);
        $connections['example.buyback'] = [
            'driver' => 'sqlite',
            'database' => ':memory:'
        ];
        config()->set('database.connections', $connections);
        $this->artisan('infrastructure:database-backup', ['--connection' => 'example.buyback'])
            ->expectsOutputToContain('Database backup driver [sqlite] is not supported.')
            ->assertFailed();
    }

    public function test_backup_pruning_does_not_delete_other_service_files(): void
    {
        $disk = Storage::fake('local');
        foreach ([
            'example.buyback-buyback_db-2026-01-01_00-00-00.sql',
            'example.buyback-buyback_db-2026-01-02_00-00-00.sql',
            'example.core-core_db-2026-01-01_00-00-00.sql',
            'manual.sql'
        ] as $name) {
            $disk->put('backups/'.$name, 'test');
        }
        $method = new ReflectionMethod(DatabaseBackupCommand::class, 'pruneOldBackups');
        $deleted = $method->invoke(new DatabaseBackupCommand, 'local', 'backups', 1, 'example.buyback-buyback_db-');
        self::assertSame(1, $deleted);
        $disk->assertExists('backups/example.core-core_db-2026-01-01_00-00-00.sql');
        $disk->assertExists('backups/manual.sql');
    }

    public function test_backup_command_rejects_missing_connection(): void
    {
        $this->artisan(
            'infrastructure:database-backup',
            ['--connection' => 'missing'],
        )
            ->expectsOutputToContain(
            'Database connection [missing] is not configured.',
        )
            ->assertFailed();
    }
}
