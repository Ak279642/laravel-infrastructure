<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Cache;

use Ak279642\LaravelInfrastructure\Contracts\EventTransport;
use Ak279642\LaravelInfrastructure\Events\DeliveryFailure;
use Ak279642\LaravelInfrastructure\Events\EventEnvelope;
use Ak279642\LaravelInfrastructure\Events\EventStore;
use Ak279642\LaravelInfrastructure\Events\OutboxPublisher;
use Ak279642\LaravelInfrastructure\Events\RetryPolicy;
use Illuminate\Database\Connection;
use InvalidArgumentException;

/** A separate local delivery stream in the existing transactional outbox. */
final class CacheInvalidationOutbox implements EventTransport
{
    private const DESTINATION = 'cache-dependencies';

    private const TYPE = 'infrastructure.cache.invalidate';

    public function __construct(private readonly CacheInvalidator $invalidator)
    {
    }

    public static function enabled(Connection $connection): bool
    {
        return (bool) config('laravel-infrastructure.auto_invalidation.durable', false)
            && $connection->getName() === config('laravel-infrastructure.database.service_connection');
    }

    /**
     * An empty allowlist preserves the original all-writes policy. Unknown
     * targets are protected conservatively even with a selective policy.
     *
     * @param list<string> $tables Physical SQL write targets
     */
    public static function covers(Connection $connection, array $tables): bool
    {
        if (! self::enabled($connection)) {
            return false;
        }
        $configured = config('laravel-infrastructure.auto_invalidation.durable_tables', []);
        if ($configured === [] || $tables === []) {
            return true;
        }
        $physical = array_map(
            static fn (string $table): string => SqlCacheDependency::normalizeTable(SqlCacheDependency::physicalTable($connection, $table)),
            $configured,
        );
        foreach ($tables as $table) {
            if (in_array(SqlCacheDependency::normalizeTable($table), $physical, true)) {
                return true;
            }
        }
        return false;
    }

    public static function validateConfiguration(): void
    {
        if (! (bool) config('laravel-infrastructure.auto_invalidation.durable', false)) {
            return;
        }
        $tables = config('laravel-infrastructure.auto_invalidation.durable_tables', []);
        if (! is_array($tables) || ! array_is_list($tables)) {
            throw new InvalidArgumentException('Durable cache tables must be a list.');
        }
        foreach ($tables as $table) {
            if (! is_string($table) || ! preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', $table) || strtolower($table) === 'outbox_events') {
                throw new InvalidArgumentException('Invalid durable cache table.');
            }
        }
        $owner = config('laravel-infrastructure.database.service_connection');
        $connections = (array) config('database.connections', []);
        if (
            ! (bool) config('laravel-infrastructure.auto_invalidation.enabled', false)
            || ! is_string($owner)
            || ! isset($connections[$owner])
            || in_array($owner, (array) config('laravel-infrastructure.database.reference_connections', []), true)
        ) {
            throw new InvalidArgumentException('Durable cache invalidation requires automatic SQL invalidation and a configured local service connection.');
        }
    }

    public function enqueue(Connection $connection, array $tags, array $shared, array $context): string
    {
        $source = $this->source($connection);
        $id = EventEnvelope::uuid();
        $this->store($connection)->enqueue(new EventEnvelope(
            eventId: $id,
            source: $source,
            type: self::TYPE,
            aggregateId: $source,
            aggregateVersion: 1,
            schemaVersion: 1,
            occurredAt: time(),
            payload: [
                'tags' => $tags,
                'shared' => $shared,
                'context' => $context
            ],
        ), self::DESTINATION);

        return $id;
    }

    public function acknowledge(Connection $connection, array $ids): void
    {
        $this->store($connection)->acknowledgePending($ids, self::DESTINATION);
    }

    public function deliver(string $destination, EventEnvelope $event): void
    {
        if ($destination !== self::DESTINATION || $event->type !== self::TYPE || $event->schemaVersion !== 1) {
            throw new DeliveryFailure('INVALID_CACHE_INVALIDATION_INTENT', false);
        }
        $payload = $event->payload;
        if (! $this->invalidator->invalidateDatabaseDependencies(
            $payload['tags'],
            $payload['shared'],
            $payload['context'] + ['event_id' => $event->eventId],
        )) {
            throw new DeliveryFailure('CACHE_INVALIDATION_UNAVAILABLE');
        }
    }

    public function publisher(Connection $connection, RetryPolicy $policy): OutboxPublisher
    {
        return new OutboxPublisher($this->store($connection), $this, $policy);
    }

    public function store(Connection $connection): EventStore
    {
        return new EventStore($connection, $this->source($connection));
    }

    private function source(Connection $connection): string
    {
        return 'cache-invalidation-'.substr(
            hash(
                'sha256',
                SqlCacheDependency::databaseTag($connection)
                .':'.config('laravel-infrastructure.cache.namespace', '')
            ),
            0,
            40
        );
    }
}
