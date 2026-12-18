<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Tests\Support;

use Ak279642\LaravelInfrastructure\Contracts\HttpTransport;
use Ak279642\LaravelInfrastructure\Http\Client\TransportRequest;
use Ak279642\LaravelInfrastructure\Http\Client\TransportResponse;
use RuntimeException;

final class FakeHttpTransport implements HttpTransport
{
    /** @var list<TransportRequest> */
    public array $requests = [];

    /** @var list<TransportResponse> */
    public array $responses = [];

    public function send(TransportRequest $request): TransportResponse
    {
        $this->requests[] = $request;
        $response = array_shift($this->responses);

        if (! $response instanceof TransportResponse) {
            throw new RuntimeException('Fake HTTP transport has no queued response.');
        }

        return $response;
    }
}
