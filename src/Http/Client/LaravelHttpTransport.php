<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Http\Client;

use Ak279642\LaravelInfrastructure\Contracts\HttpTransport;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;

final class LaravelHttpTransport implements HttpTransport
{
    public function __construct(private readonly Factory $http)
    {
    }

    public function send(TransportRequest $request): TransportResponse
    {
        $pending = $this->http
            ->withOptions([
            'allow_redirects' => false,
            'verify' => $request->verifyTls,
        ])
            ->withHeaders($request->headers)
            ->connectTimeout($request->connectTimeoutSeconds)
            ->timeout($request->timeoutSeconds);

        try {
            if ($request->form !== null) {
                $response = $pending->asForm()->send(
                    strtoupper($request->method),
                    $request->url,
                    [
                        'query' => $request->query,
                        'form_params' => $request->form,
                    ]
                );
            } elseif ($request->json !== null) {
                $response = $pending->asJson()->send(
                    strtoupper($request->method),
                    $request->url,
                    [
                        'query' => $request->query,
                        'json' => $request->json,
                    ]
                );
            } else {
                $response = $pending->send(
                    strtoupper($request->method),
                    $request->url,
                    [
                        'query' => $request->query,
                    ]
                );
            }
        } catch (ConnectionException $exception) {
            throw new TransportException($exception);
        }

        return new TransportResponse(
            statusCode: $response->status(),
            headers: $response->headers(),
            body: $response->body(),
        );
    }
}
