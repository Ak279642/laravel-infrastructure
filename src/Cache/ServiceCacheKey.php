<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Cache;

use InvalidArgumentException;

/** Opt-in service namespacing; existing repository cache keys remain unchanged. */
final class ServiceCacheKey
{
    public static function make(string $namespace, string $key): string
    {
        if (preg_match('/^[a-z0-9_-]+(?::[a-z0-9_-]+)*$/D', $namespace) !== 1 || trim($key) === '') {
            throw new InvalidArgumentException('A valid service namespace and non-empty cache key are required.');
        }

        return $namespace.':'.$key;
    }

    /** Use only with an independently verified current version, never a JWT version alone. */
    public static function authorization(
        string $namespace,
        string $issuer,
        string $audience,
        string $principalType,
        string $principalId,
        string $domain,
        int $version,
        string $projection
    ): string
    {
        if ($version < 0 || in_array('', [
            $issuer,
            $audience,
            $principalType,
            $principalId,
            $domain,
            $projection
        ], true)) {
            throw new InvalidArgumentException('Authorization cache identity and version are required.');
        }

        return self::make($namespace, 'authz:v'.$version.':'.hash('sha256', json_encode([
            $issuer,
            $audience,
            $principalType,
            $principalId,
            $domain,
            $projection,
        ], JSON_THROW_ON_ERROR)));
    }
}
