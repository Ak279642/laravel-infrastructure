<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use RuntimeException;

final class ServiceConnectionRegistry
{
    public function __construct(private readonly DatabaseManager $database)
    {
    }

    public function nameFor(string $service): string
    {
        $service = strtolower(trim($service));

        if (preg_match('/^[a-z][a-z0-9_-]*$/D', $service) !== 1) {
            throw new InvalidArgumentException('Invalid service name.');
        }

        $configured = config("laravel-infrastructure.database.service_connections.{$service}");
        $name = is_string($configured) ? trim($configured) : ($configured ?? $service);
        if (! is_string($name) || preg_match('/^[A-Za-z0-9_.-]+$/D', $name) !== 1) {
            throw new InvalidArgumentException("Invalid database connection name configured for service [{$service}].");
        }

        return $name;
    }

    public function isConfigured(string $service): bool
    {
        $connections = (array) config('database.connections', []);
        $connection = $connections[$this->nameFor($service)] ?? null;

        return is_array($connection)
            && is_string($connection['driver'] ?? null)
            && $connection['driver'] !== '';
    }

    public function connection(string $service): Connection
    {
        $name = $this->nameFor($service);

        if (! $this->isConfigured($service)) {
            throw new RuntimeException(
                "service [{$service}] requires database connection [{$name}], but it is not configured.",
            );
        }

        return $this->database->connection($name);
    }

    /**
     * @param  list<string>  $services
     */
    public function assertConfigured(array $services): void
    {
        $missing = [];

        foreach ($services as $service) {
            if (! is_string($service) || trim($service) === '' || ! $this->isConfigured($service)) {
                $missing[] = is_string($service) ? $service : '[invalid]';
            }
        }

        if ($missing !== []) {
            throw new RuntimeException(
                'Missing database connections for services: '.implode(', ', array_unique($missing)).'.',
            );
        }
    }
}
