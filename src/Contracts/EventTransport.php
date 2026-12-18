<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Contracts;

use Ak279642\LaravelInfrastructure\Events\EventEnvelope;

interface EventTransport
{
    /** Return only after a durable receiver acknowledgement; throw DeliveryFailure otherwise. */
    public function deliver(string $destination, EventEnvelope $event): void;
}
