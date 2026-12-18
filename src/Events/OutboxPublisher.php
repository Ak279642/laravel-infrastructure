<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Events;

use Ak279642\LaravelInfrastructure\Contracts\EventTransport;
use Throwable;

final readonly class OutboxPublisher
{
    public function __construct(
        private EventStore $store,
        private EventTransport $transport,
        private RetryPolicy $policy = new RetryPolicy
    ) {}

    /** One bounded delivery per invocation. A scheduler/queue worker invokes this after commit. */
    public function runOnce(): string
    {
        $claim = $this->store->claim($this->policy);
        if ($claim === null) {
            return 'idle';
        }
        try {
            $this->transport->deliver($claim->destination, $claim->event);
        } catch (DeliveryFailure $failure) {
            return $this->store->reject($claim, $this->policy, $failure) ? 'rejected' : 'lease_lost';
        } catch (Throwable $failure) {
            // Unexpected failures are not swallowed. Persist a sanitized code, then surface the exception.
            $this->store->reject($claim, $this->policy, new DeliveryFailure('UNEXPECTED_DELIVERY_FAILURE'));
            throw $failure;
        }

        // If the receiver committed but acknowledgement fails, the lease expires and the same ID is retried.
        return $this->store->acknowledge($claim) ? 'delivered' : 'lease_lost';
    }
}
