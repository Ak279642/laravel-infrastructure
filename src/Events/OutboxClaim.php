<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Events;

final readonly class OutboxClaim
{
    public function __construct(
        public int $id,
        public string $destination,
        public EventEnvelope $event,
        public string $leaseToken,
        public int $attempt,
    ) {}
}
