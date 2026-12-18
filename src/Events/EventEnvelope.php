<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Events;

use InvalidArgumentException;

final readonly class EventEnvelope
{
    public function __construct(
        public string $eventId,
        public string $source,
        public string $type,
        public string $aggregateId,
        public int $aggregateVersion,
        public int $schemaVersion,
        public int $occurredAt,
        public array $payload,
        public ?string $correlationId = null,
    ) {
        if (
            preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $eventId) !== 1
            || ! self::validService($source)
            || preg_match('/^[a-z][a-z0-9_.-]{0,119}$/D', $type) !== 1
            || preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $aggregateId) !== 1
            || $aggregateVersion < 1
            || $schemaVersion < 1
            || $occurredAt < 1
            || ($correlationId !== null && preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $correlationId) !== 1)
        ) {
            throw new InvalidArgumentException('Invalid event envelope.');
        }
        if (strlen($this->encode()) > 262144) {
            throw new InvalidArgumentException('Event envelope exceeds 256 KiB.');
        }
    }

    public static function validService(string $service): bool
    {
        return preg_match('/^[a-z][a-z0-9_-]{0,63}$/D', $service) === 1;
    }

    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 15) | 64);
        $bytes[8] = chr((ord($bytes[8]) & 63) | 128);
        $hex = bin2hex($bytes);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
    }

    public function toArray(): array
    {
        return [
            'event_id' => $this->eventId,
            'source' => $this->source,
            'type' => $this->type,
            'aggregate_id' => $this->aggregateId,
            'aggregate_version' => $this->aggregateVersion,
            'schema_version' => $this->schemaVersion,
            'occurred_at' => $this->occurredAt,
            'payload' => $this->payload,
            'correlation_id' => $this->correlationId,
        ];
    }

    public static function fromArray(array $value): self
    {
        foreach (['event_id', 'source', 'type', 'aggregate_id'] as $key) {
            if (! is_string($value[$key] ?? null)) {
                throw new InvalidArgumentException('Invalid event field: '.$key);
            }
        }
        foreach (['aggregate_version', 'schema_version', 'occurred_at'] as $key) {
            if (! is_int($value[$key] ?? null)) {
                throw new InvalidArgumentException('Invalid event field: '.$key);
            }
        }
        if (! is_array($value['payload'] ?? null) || (isset($value['correlation_id']) && ! is_string($value['correlation_id']))) {
            throw new InvalidArgumentException('Invalid event payload or correlation ID.');
        }

        return new self(
            $value['event_id'],
            $value['source'],
            $value['type'],
            $value['aggregate_id'],
            $value['aggregate_version'],
            $value['schema_version'],
            $value['occurred_at'],
            $value['payload'],
            $value['correlation_id'] ?? null
        );
    }

    public function encode(): string
    {
        return CanonicalJson::encode($this->toArray());
    }

    public function fingerprint(): string
    {
        return hash('sha256', $this->encode());
    }
}
