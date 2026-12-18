<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Events;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use LogicException;

/** Called explicitly by the owning application's migrations. Never auto-migrates. */
final class EventSchema
{
    public static function assertOwned(Connection $connection): void
    {
        $owner = config('laravel-infrastructure.database.service_connection');
        if (
            ! is_string($owner)
            || $owner === ''
            || $connection->getName() !== $owner
            || in_array($owner, (array) config('laravel-infrastructure.database.reference_connections', []), true)
        ) {
            throw new LogicException('Event storage requires the configured local service-owned connection.');
        }
    }

    public static function up(Connection $connection, bool $withIdempotency = false): void
    {
        self::assertOwned($connection);
        $schema = $connection->getSchemaBuilder();
        $schema->create('outbox_events', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('source', 64);
            $table->string('destination', 64);
            $table->string('event_id', 36);
            $table->char('fingerprint', 64);
            $table->longText('envelope');
            $table->string('status', 16);
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedBigInteger('available_at');
            $table->unsignedBigInteger('lease_until')->nullable();
            $table->string('lease_token', 36)->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->unsignedBigInteger('created_at');
            $table->unsignedBigInteger('delivered_at')->nullable();
            $table->unsignedBigInteger('failed_at')->nullable();
            $table->unique(['source', 'event_id', 'destination'], 'outbox_delivery_unique');
            $table->index(['status', 'available_at', 'id'], 'outbox_ready_index');
            $table->index(['status', 'lease_until', 'id'], 'outbox_lease_index');
        });
        $schema->create('inbox_events', function (Blueprint $table): void {
            $table->string('source', 64);
            $table->string('event_id', 36);
            $table->char('fingerprint', 64);
            $table->unsignedBigInteger('processed_at')->nullable();
            $table->primary(['source', 'event_id'], 'inbox_event_primary');
        });
        if ($withIdempotency) {
            self::createIdempotencyKeys($connection);
        }
    }

    public static function createIdempotencyKeys(Connection $connection): void
    {
        self::assertOwned($connection);
        $connection->getSchemaBuilder()->create('idempotency_keys', function (Blueprint $table): void {
            $table->char('key_hash', 64)->primary();
            $table->char('request_hash', 64);
            $table->longText('response')->nullable();
            $table->unsignedBigInteger('completed_at')->nullable();
        });
    }

    /** Opt-in migration for existing outboxes; payload pruning is irreversible. */
    public static function addPayloadRetention(Connection $connection): void
    {
        self::assertOwned($connection);
        $connection->getSchemaBuilder()->table('outbox_events', function (Blueprint $table): void {
            $table->unsignedBigInteger('payload_pruned_at')->nullable();
            $table->index([
                'source',
                'status',
                'payload_pruned_at',
                'delivered_at',
                'id'
            ], 'outbox_retention_index');
        });
    }

    /** Dropping the marker after pruning would conceal missing payloads. */
    public static function removePayloadRetention(Connection $connection): void
    {
        self::assertOwned($connection);
        if ($connection->table('outbox_events')->whereNotNull('payload_pruned_at')->exists()) {
            throw new LogicException('Pruned event payloads cannot be restored by a migration rollback. Restore a verified backup instead.');
        }
        $connection->getSchemaBuilder()->table('outbox_events', function (Blueprint $table): void {
            $table->dropIndex('outbox_retention_index');
            $table->dropColumn('payload_pruned_at');
        });
    }

    public static function down(Connection $connection): void
    {
        self::assertOwned($connection);
        $schema = $connection->getSchemaBuilder();
        $schema->dropIfExists('idempotency_keys');
        $schema->dropIfExists('inbox_events');
        $schema->dropIfExists('outbox_events');
    }
}
