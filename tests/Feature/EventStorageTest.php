<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Tests\Feature;

use Ak279642\LaravelInfrastructure\Contracts\EventTransport;
use Ak279642\LaravelInfrastructure\Events\DeliveryFailure;
use Ak279642\LaravelInfrastructure\Events\EventConflictException;
use Ak279642\LaravelInfrastructure\Events\EventEnvelope;
use Ak279642\LaravelInfrastructure\Events\EventSchema;
use Ak279642\LaravelInfrastructure\Events\EventStore;
use Ak279642\LaravelInfrastructure\Events\IdempotencyStore;
use Ak279642\LaravelInfrastructure\Events\OutboxPublisher;
use Ak279642\LaravelInfrastructure\Events\RetryPolicy;
use Ak279642\LaravelInfrastructure\Tests\Support\RealDatabaseConfig;
use Ak279642\LaravelInfrastructure\Tests\TestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

final class EventStorageTest extends TestCase
{
    private Connection $db;

    private EventStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        $name = 'example.buyback';
        config()->set('laravel-infrastructure.database.service_connections', ['buyback' => $name]);
        // Literal dot-notation connection keys, not nested config paths.
        $connection = RealDatabaseConfig::enabled()
            ? RealDatabaseConfig::connection()
            : [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => ''
        ];
        config()->set('database.connections', array_merge(config('database.connections'), [$name => $connection]));
        config()->set('laravel-infrastructure.database.service_connection', $name);
        config()->set('laravel-infrastructure.events.service', 'buyback');
        $this->db = $this->app['db']->connection($name);
        if (RealDatabaseConfig::enabled()) {
            // Only the explicitly opted-in disposable infrastructure_events_ci database.
            EventSchema::down($this->db);
            $this->db->getSchemaBuilder()->dropIfExists('local_effects');
        }
        EventSchema::up($this->db);
        $this->db->getSchemaBuilder()->create('local_effects', fn (Blueprint $table) => $table->increments('id'));
        $this->store = $this->app->make(EventStore::class);
    }

    private function event(string $source = 'buyback', array $payload = ['version' => 1], ?string $id = null): EventEnvelope
    {
        return new EventEnvelope($id ?? EventEnvelope::uuid(), $source, 'identity.changed', '123', 1, 1, 1700000000, $payload);
    }

    public function test_enqueue_is_atomic_and_requires_local_transaction(): void
    {
        $event = $this->event();
        try {
            $this->db->transaction(function () use ($event): void {
                $this->db->table('local_effects')->insert(['id' => 1]);
                $this->store->enqueue($event, 'core');
                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException $e) {
            self::assertSame('rollback', $e->getMessage());
        }
        self::assertSame(0, $this->db->table('local_effects')->count());
        self::assertSame(0, $this->db->table('outbox_events')->count());
        $this->expectException(LogicException::class);
        $this->store->enqueue($event, 'core');
    }

    public function test_event_inbox_rolls_back_failed_handlers_and_rejects_duplicate_or_conflicting_deliveries(): void
    {
        $event = $this->event('core');
        try {
            $this->store->receive(
                'core',
                $event,
                function (EventEnvelope $event, Connection $db): void {
                    $db->table('local_effects')->insert(['id' => 1]);
                    throw new RuntimeException('rollback');
                }
            );
        } catch (RuntimeException $e) {
            self::assertSame('rollback', $e->getMessage());
        }
        self::assertSame(0, $this->db->table('inbox_events')->count());
        self::assertSame(0, $this->db->table('local_effects')->count());
        $handler = fn (EventEnvelope $event, Connection $db) => $db->table('local_effects')->insert(['id' => 1]);
        self::assertTrue($this->store->receive('core', $event, $handler));
        self::assertFalse($this->store->receive('core', $event, $handler));
        self::assertSame(1, $this->db->table('local_effects')->count());
        $this->expectException(EventConflictException::class);
        $this->store->receive('core', $this->event('core', ['different' => true], $event->eventId), $handler);
    }

    public function test_event_outbox_rejects_expired_worker_acknowledgement_and_replays_failed_events(): void
    {
        $event = $this->event();
        $this->db->transaction(function () use ($event): void {
            $this->store->enqueue($event, 'core');
            $this->store->enqueue($event, 'core');
        });
        self::assertSame(1, $this->db->table('outbox_events')->count());
        $policy = new RetryPolicy(2, 1, 2, 30);
        $first = $this->store->claim($policy);
        self::assertNotNull($first);
        self::assertNull($this->store->claim($policy));
        $this->db->table('outbox_events')->update(['lease_until' => time() - 1]);
        $second = $this->store->claim($policy);
        self::assertNotNull($second);
        self::assertFalse($this->store->acknowledge($first));
        self::assertTrue($this->store->reject($second, $policy, new DeliveryFailure('REMOTE_UNAVAILABLE')));
        self::assertSame(1, $this->store->statusCounts()['failed']);
        self::assertTrue($this->store->replayFailed($second->id));
        $third = $this->store->claim($policy);
        self::assertNotNull($third);
        self::assertSame($event->eventId, $third->event->eventId);
        self::assertTrue($this->store->acknowledge($third));
        self::assertSame(1, $this->store->statusCounts()['delivered']);
    }

    public function test_event_health_reports_failed_deliveries_without_exposing_payloads_and_preserves_replay_identity(): void
    {
        $event = $this->event();
        $this->db->transaction(fn () => $this->store->enqueue($event, 'core'));
        $this->db->table('outbox_events')->update(['created_at' => time() - 120]);
        self::assertGreaterThanOrEqual(120, $this->store->health()['oldest_undelivered_seconds']);
        $policy = new RetryPolicy(1, 1, 1, 30);
        $claim = $this->store->claim($policy);
        self::assertNotNull($claim);
        $this->db->table('outbox_events')->update(['lease_until' => time() - 1]);
        self::assertSame(1, $this->store->health()['expired_leases']);
        self::assertNull($this->store->claim($policy));
        $health = $this->store->health();
        self::assertSame(1, $health['failed']);
        self::assertSame(0, $health['expired_leases']);
        $failed = $this->store->failedDeliveries();
        self::assertCount(1, $failed);
        self::assertSame($event->eventId, $failed[0]['event_id']);
        self::assertArrayNotHasKey('envelope', $failed[0]);
        self::assertTrue($this->store->replayFailed($claim->id));
        $retry = $this->store->claim($policy);
        self::assertNotNull($retry);
        self::assertSame($event->fingerprint(), $retry->event->fingerprint());
        self::assertTrue($this->store->acknowledge($retry));
        self::assertSame(0, $this->store->health()['oldest_undelivered_seconds']);
        self::assertSame([], $this->store->failedDeliveries());
        self::assertSame(1, $this->db->table('outbox_events')->count());
        $this->store->receive('core', $this->event('core'), static fn () => null);
        self::assertSame(0, $this->store->health()['incomplete_inbox']);
        self::assertSame(1, $this->db->table('inbox_events')->count());
    }

    public function test_retention_prunes_only_delivered_payloads_and_keeps_deduplication(): void
    {
        EventSchema::addPayloadRetention($this->db);
        $old = $this->event();
        $pending = $this->event();
        $recent = $this->event();
        $failed = $this->event();
        $this->db->transaction(function () use ($old, $pending, $recent, $failed): void {
            foreach ([$old, $pending, $recent, $failed] as $event) {
                $this->store->enqueue($event, 'core');
            }
        });
        $this->store->acknowledgePending([$old->eventId, $recent->eventId], 'core');
        $this->db->table('outbox_events')->where('event_id', $old->eventId)
            ->update(['delivered_at' => time() - 100 * 86400]);
        $this->db->table('outbox_events')->where('event_id', $failed->eventId)
            ->update([
            'status' => 'failed',
            'failed_at' => time() - 100 * 86400
        ]);
        $incoming = $this->event('core');
        self::assertTrue($this->store->receive('core', $incoming, static fn () => null));

        self::assertSame(1, $this->store->pruneDeliveredPayloads(90, 1));
        self::assertSame($old->encode(), $this->db->table('outbox_events')->where('event_id', $old->eventId)->value('envelope'));
        self::assertSame(1, $this->store->pruneDeliveredPayloads(90, 1, true));
        self::assertSame(0, $this->store->pruneDeliveredPayloads(90, 1, true));
        $row = $this->db->table('outbox_events')->where('event_id', $old->eventId)->first();
        self::assertSame('{}', $row->envelope);
        self::assertSame($old->fingerprint(), $row->fingerprint);
        self::assertSame('delivered', $row->status);
        self::assertNotNull($row->payload_pruned_at);
        foreach ([$pending, $recent, $failed] as $event) {
            self::assertSame($event->encode(), $this->db->table('outbox_events')->where('event_id', $event->eventId)->value('envelope'));
        }
        $this->db->transaction(fn () => $this->store->enqueue($old, 'core'));
        self::assertSame(4, $this->db->table('outbox_events')->count());
        self::assertFalse($this->store->replayFailed((int) $row->id));
        self::assertFalse($this->store->receive(
            'core',
            $incoming,
            static function (): void {
                throw new RuntimeException('Duplicate must not apply again');
            }
        ));
        $this->expectException(EventConflictException::class);
        $this->db->transaction(fn () => $this->store->enqueue($this->event('buyback', ['changed' => true], $old->eventId), 'core'));
    }

    public function test_retention_rollback_cannot_discard_pruning_marker(): void
    {
        EventSchema::addPayloadRetention($this->db);
        $event = $this->event();
        $this->db->transaction(fn () => $this->store->enqueue($event, 'core'));
        $this->store->acknowledgePending([$event->eventId], 'core');
        $this->db->table('outbox_events')->update(['delivered_at' => time() - 100 * 86400]);
        self::assertSame(1, $this->store->pruneDeliveredPayloads(90, 10, true));
        $this->expectException(LogicException::class);
        EventSchema::removePayloadRetention($this->db);
    }

    public function test_retention_rejects_unsafe_bounds(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->store->pruneDeliveredPayloads(0, 500, true);
    }

    public function test_event_inbox_rejects_sender_mismatch_before_running_handler(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->store->receive(
            'other',
            $this->event('core'),
            static function (): void {
                throw new RuntimeException('Handler must not run');
            }
        );
    }

    public function test_event_outbox_marks_abandoned_final_delivery_attempt_as_failed(): void
    {
        $this->db->transaction(fn () => $this->store->enqueue($this->event(), 'core'));
        $policy = new RetryPolicy(1, 1, 1, 10);
        self::assertNotNull($this->store->claim($policy));
        $this->db->table('outbox_events')->update(['lease_until' => time() - 1]);
        self::assertNull($this->store->claim($policy));
        self::assertSame(1, $this->store->statusCounts()['failed']);
    }

    public function test_foreign_connection_is_rejected_before_migration(): void
    {
        config()->set('laravel-infrastructure.database.service_connection', 'example.core');
        $this->expectException(LogicException::class);
        EventSchema::up($this->db);
    }

    public function test_publisher_performs_transport_outside_transaction(): void
    {
        $this->db->transaction(fn () => $this->store->enqueue($this->event(), 'core'));
        $transport = new class($this->db) implements EventTransport
        {
            public function __construct(private Connection $db)
            {
            }

            public function deliver(string $destination, EventEnvelope $event): void
            {
                if ($this->db->transactionLevel() !== 0) {
                    throw new LogicException('Transport inside transaction');
                }
            }
        };
        self::assertSame('delivered', (new OutboxPublisher($this->store, $transport))->runOnce());
    }

    public function test_request_idempotency_replays_result_and_rejects_changed_input(): void
    {
        EventSchema::createIdempotencyKeys($this->db);
        $store = $this->app->make(IdempotencyStore::class);
        $handler = function (Connection $db): array {
            $db->table('local_effects')->insert(['id' => 1]);

            return [
                'status' => 201,
                'body' => ['id' => 1]
            ];
        };
        $first = $store->run('staff:42', 'POST /v1/example', 'key', ['x' => 1], $handler);
        self::assertSame($first, $store->run('staff:42', 'POST /v1/example', 'key', ['x' => 1], $handler));
        self::assertSame(1, $this->db->table('local_effects')->count());
        $this->expectException(EventConflictException::class);
        $store->run('staff:42', 'POST /v1/example', 'key', ['x' => 2], $handler);
    }

    public function test_idempotency_storage_is_not_created_by_default_and_inbox_uses_its_natural_key(): void
    {
        self::assertFalse($this->db->getSchemaBuilder()->hasTable('idempotency_keys'));
        self::assertFalse($this->db->getSchemaBuilder()->hasColumn('inbox_events', 'id'));
        self::assertTrue($this->db->getSchemaBuilder()->hasIndex('inbox_events', ['source', 'event_id'], 'primary'));
    }
}
