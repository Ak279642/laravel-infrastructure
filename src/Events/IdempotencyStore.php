<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Events;

use Illuminate\Database\Connection;
use InvalidArgumentException;
use LogicException;

final readonly class IdempotencyStore
{
    public function __construct(private Connection $connection)
    {
        EventSchema::assertOwned($connection);
    }

    /** Authenticate and authorize every request before calling. Handler may write only to this local connection. */
    public function run(string $principal, string $route, string $key, array $request, callable $handler): array
    {
        if ($this->connection->transactionLevel() !== 0) {
            throw new LogicException('IdempotencyStore owns its transaction boundary.');
        }
        foreach ([$principal, $route, $key] as $part) {
            if ($part === '' || strlen($part) > 256 || preg_match('/[\x00-\x1f\x7f]/', $part) === 1) {
                throw new InvalidArgumentException('Invalid idempotency scope or key.');
            }
        }
        $keyHash = hash('sha256', CanonicalJson::encode([$principal, $route, $key]));
        $encodedRequest = CanonicalJson::encode($request);
        if (strlen($encodedRequest) > 262144) {
            throw new InvalidArgumentException('Idempotency request exceeds 256 KiB.');
        }
        $requestHash = hash('sha256', $encodedRequest);

        return $this->connection->transaction(function () use ($keyHash, $requestHash, $handler): array {
            $inserted = $this->connection->table('idempotency_keys')->insertOrIgnore([
                'key_hash' => $keyHash,
                'request_hash' => $requestHash
            ]);
            $row = $this->connection->table('idempotency_keys')->where('key_hash', $keyHash)->lockForUpdate()->first();
            if ($row === null || ! hash_equals($row->request_hash, $requestHash)) {
                throw new EventConflictException('Idempotency key conflicts with a different request.');
            }
            if ($inserted === 0) {
                if ($row->completed_at === null || $row->response === null) {
                    throw new LogicException('Unexpected incomplete idempotency record.');
                }

                return json_decode($row->response, true, 512, JSON_THROW_ON_ERROR);
            }
            $result = $handler($this->connection);
            if (! is_array($result)) {
                throw new LogicException('Idempotency callback must return a JSON-compatible array.');
            }
            $encoded = CanonicalJson::encode($result);
            if (strlen($encoded) > 262144) {
                throw new InvalidArgumentException('Idempotency result exceeds 256 KiB.');
            }
            $this->connection->table('idempotency_keys')->where('key_hash', $keyHash)->update([
                'response' => $encoded,
                'completed_at' => time()
            ]);

            return json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
        });
    }
}
