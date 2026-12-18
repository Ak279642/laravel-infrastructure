<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Events;

use Illuminate\Database\Connection;
use InvalidArgumentException;
use JsonException;
use LogicException;
use RuntimeException;
use TypeError;

final class EventStore
{
    public function __construct(private readonly Connection $connection, private readonly string $service)
    {
        EventSchema::assertOwned($connection);
        if (! EventEnvelope::validService($service)) {
            throw new InvalidArgumentException('Invalid local event service.');
        }
    }

    /** Must run inside the same connection's business transaction. */
    public function enqueue(EventEnvelope $event, string $destination): void
    {
        if ($this->connection->transactionLevel() < 1) {
            throw new LogicException('Outbox enqueue requires an active local transaction.');
        }
        if ($event->source !== $this->service || ! EventEnvelope::validService($destination) || $destination === $this->service) {
            throw new InvalidArgumentException('Invalid local event source or destination.');
        }
        $now = time();
        $key = [
            'source' => $event->source,
            'event_id' => $event->eventId,
            'destination' => $destination
        ];
        $this->connection->table('outbox_events')->insertOrIgnore($key + [
            'fingerprint' => $event->fingerprint(),
            'envelope' => $event->encode(),
            'status' => 'pending',
            'attempts' => 0,
            'available_at' => $now,
            'created_at' => $now,
        ]);
        $row = $this->connection->table('outbox_events')->where($key)->lockForUpdate()->first();
        if ($row === null || ! hash_equals($row->fingerprint, $event->fingerprint())) {
            throw new EventConflictException('Outbox event ID conflicts with stored content.');
        }
    }

    /** The callback must perform only local transactional writes; true means applied, false means duplicate. */
    public function receive(string $authenticatedSource, EventEnvelope $event, callable $handler): bool
    {
        $this->assertOutsideTransaction();
        if ($authenticatedSource !== $event->source || $event->source === $this->service) {
            throw new InvalidArgumentException('Event source does not match authenticated service.');
        }

        return $this->connection->transaction(function () use ($event, $handler): bool {
            $key = [
                'source' => $event->source,
                'event_id' => $event->eventId
            ];
            $inserted = $this->connection->table('inbox_events')->insertOrIgnore($key + [
                'fingerprint' => $event->fingerprint(),
                'processed_at' => null,
            ]);
            $row = $this->connection->table('inbox_events')->where($key)->lockForUpdate()->first();
            if ($row === null || ! hash_equals($row->fingerprint, $event->fingerprint())) {
                throw new EventConflictException('Inbox event ID conflicts with stored content.');
            }
            if ($inserted === 0) {
                if ($row->processed_at === null) {
                    throw new LogicException('Unexpected incomplete inbox record.');
                }

                return false;
            }
            $handler($event, $this->connection);
            $this->connection->table('inbox_events')->where($key)->update(['processed_at' => time()]);

            return true;
        });
    }

    /** Claim one ready event and commit the lease BEFORE performing any external I/O. */
    public function claim(RetryPolicy $policy): ?OutboxClaim
    {
        $this->assertOutsideTransaction();

        return $this->connection->transaction(function () use ($policy): ?OutboxClaim {
            $now = time();
            // Recover abandoned final attempts; no unbounded scan while holding locks.
            $row = $this->connection->table('outbox_events')
                ->where('source', $this->service)
                ->where(function ($query) use ($now): void {
                $query->where(function ($q) use ($now): void {
                    $q->where('status', 'pending')->where('available_at', '<=', $now);
                })->orWhere(function ($q) use ($now): void {
                    $q->where('status', 'processing')->where('lease_until', '<=', $now);
                });
            })->orderBy('id')->lockForUpdate()->first();
            if ($row === null) {
                return null;
            }
            $record = $this->connection->table('outbox_events')->where('id', $row->id);
            if ((int) $row->attempts >= $policy->maxAttempts) {
                $record->update([
                    'status' => 'failed',
                    'failed_at' => $now,
                    'lease_until' => null,
                    'lease_token' => null,
                    'last_error_code' => 'ATTEMPTS_EXHAUSTED'
                ]);

                return null;
            }
            try {
                $event = EventEnvelope::fromArray(json_decode($row->envelope, true, 512, JSON_THROW_ON_ERROR));
                if (
                    $event->source !== $this->service
                    || $event->eventId !== $row->event_id
                    || ! hash_equals($row->fingerprint, $event->fingerprint())
                    || ! EventEnvelope::validService($row->destination)
                    || $row->destination === $this->service
                ) {
                    throw new RuntimeException('Stored event integrity check failed.');
                }
            } catch (JsonException|InvalidArgumentException|RuntimeException|TypeError) {
                $record->update([
                    'status' => 'failed',
                    'failed_at' => $now,
                    'lease_until' => null,
                    'lease_token' => null,
                    'last_error_code' => 'INVALID_ENVELOPE'
                ]);

                return null;
            }
            $token = EventEnvelope::uuid();
            $attempt = (int) $row->attempts + 1;
            $record->update([
                'status' => 'processing',
                'attempts' => $attempt,
                'lease_token' => $token,
                'lease_until' => $now + $policy->leaseSeconds
            ]);

            return new OutboxClaim((int) $row->id, $row->destination, $event, $token, $attempt);
        });
    }

    public function acknowledge(OutboxClaim $claim): bool
    {
        $this->assertOutsideTransaction();

        return $this->settle($claim, [
            'status' => 'delivered',
            'delivered_at' => time(),
            'last_error_code' => null
        ]);
    }

    /** Settle intents already delivered synchronously, without stealing another worker's lease. */
    public function acknowledgePending(array $eventIds, string $destination): void
    {
        $this->assertOutsideTransaction();
        foreach (array_chunk($eventIds, 100) as $ids) {
            $this->connection->table('outbox_events')
                ->where('source', $this->service)->where('destination', $destination)
                ->whereIn('event_id', $ids)->where('status', 'pending')->where('attempts', 0)
                ->update([
                'status' => 'delivered',
                'delivered_at' => time()
            ]);
        }
    }

    public function reject(OutboxClaim $claim, RetryPolicy $policy, DeliveryFailure $failure): bool
    {
        $this->assertOutsideTransaction();
        $terminal = ! $failure->retryable || $claim->attempt >= $policy->maxAttempts;
        $now = time();

        return $this->settle($claim, [
            'status' => $terminal ? 'failed' : 'pending',
            'available_at' => $terminal ? $now : $now + $policy->delay($claim->attempt),
            'failed_at' => $terminal ? $now : null,
            'last_error_code' => $failure->failureCode,
        ]);
    }

    /** Operator-controlled replay of a failed record; retains event ID and payload. */
    public function replayFailed(int $id): bool
    {
        $this->assertOutsideTransaction();

        return $this->connection->table('outbox_events')->where('id', $id)->where('source', $this->service)->where('status', 'failed')->update([
            'status' => 'pending',
            'attempts' => 0,
            'available_at' => time(),
            'failed_at' => null,
            'last_error_code' => null,
            'lease_token' => null,
            'lease_until' => null,
        ]) === 1;
    }

    /** Bounded status counts, with no event payloads or credentials. */
    public function statusCounts(): array
    {
        $counts = [
            'pending' => 0,
            'processing' => 0,
            'delivered' => 0,
            'failed' => 0
        ];
        foreach ($this->connection->table('outbox_events')->where('source', $this->service)->useWritePdo()->selectRaw('status, COUNT(*) AS total')->groupBy('status')->get() as $row) {
            $counts[$row->status] = (int) $row->total;
        }

        return $counts;
    }

    /** Operational diagnostics without exposing event contents; no event or dedupe deletion. */
    public function health(): array
    {
        $now = time();
        $outbox = $this->connection->table('outbox_events')->where('source', $this->service)->useWritePdo();
        $oldest = (clone $outbox)->whereIn('status', ['pending', 'processing', 'failed'])->min('created_at');
        return $this->statusCounts() + [
            'oldest_undelivered_seconds' => $oldest === null ? 0 : max(0, $now - (int) $oldest),
            'expired_leases' => (clone $outbox)->where('status', 'processing')->where('lease_until', '<=', $now)->count(),
            'incomplete_inbox' => $this->connection->table('inbox_events')->useWritePdo()->whereNull('processed_at')->count(),
        ];
    }

    /** Failed delivery metadata only; the original envelope is preserved for reviewed replay. */
    public function failedDeliveries(int $limit = 20): array
    {
        return $this->connection->table('outbox_events')->where('source', $this->service)->useWritePdo()
            ->where('status', 'failed')->orderBy('id')->limit(max(1, min(100, $limit)))
            ->get([
            'id',
            'event_id',
            'destination',
            'attempts',
            'last_error_code',
            'failed_at'
        ])
            ->map(fn ($row): array => (array) $row)->all();
    }

    /**
     * Bounded, opt-in retention. Keep the delivered row and original fingerprint forever:
     * enqueue of the same event must remain a no-op, including after payload pruning.
     * Never remove inbox or idempotency records, or payloads eligible for replay.
     */
    public function pruneDeliveredPayloads(int $days = 90, int $limit = 500, bool $execute = false): int
    {
        $this->assertOutsideTransaction();
        if ($days < 30 || $days > 36500 || $limit < 1 || $limit > 1000) {
            throw new InvalidArgumentException('Invalid event payload retention bounds.');
        }
        $now = time();
        $eligible = $this->connection->table('outbox_events')->useWritePdo()
            ->where('source', $this->service)->where('status', 'delivered')
            ->whereNull('payload_pruned_at')->whereNotNull('delivered_at')
            ->where('delivered_at', '<=', $now - $days * 86400)
            ->whereNull('lease_token')->whereNull('lease_until');
        if (! $execute) {
            return $eligible->orderBy('delivered_at')->orderBy('id')->limit($limit)->pluck('id')->count();
        }

        return $this->connection->transaction(function () use ($eligible, $limit, $now): int {
            $ids = (clone $eligible)->orderBy('delivered_at')->orderBy('id')->limit($limit)->lockForUpdate()->pluck('id');
            if ($ids->isEmpty()) {
                return 0;
            }

            return (clone $eligible)->whereIn('id', $ids)->update([
                'envelope' => '{}',
                'payload_pruned_at' => $now,
            ]);
        });
    }

    public function assertOutsideTransaction(): void
    {
        if ($this->connection->transactionLevel() !== 0) {
            throw new LogicException('Event delivery and receiving require their own transaction boundary.');
        }
    }

    private function settle(OutboxClaim $claim, array $values): bool
    {
        return $this->connection->table('outbox_events')->where('id', $claim->id)->where('source', $this->service)
            ->where('status', 'processing')->where('lease_token', $claim->leaseToken)->update($values + [
            'lease_token' => null,
            'lease_until' => null
        ]) === 1;
    }
}
