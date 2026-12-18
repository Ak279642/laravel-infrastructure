<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Contracts;

use Ak279642\LaravelInfrastructure\Http\Client\TransportRequest;
use Ak279642\LaravelInfrastructure\Http\Client\TransportResponse;

interface HttpTransport
{
    public function send(TransportRequest $request): TransportResponse;
}
