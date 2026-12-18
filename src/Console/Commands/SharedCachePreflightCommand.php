<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Console\Commands;

use Ak279642\LaravelInfrastructure\Cache\CacheManager;
use Ak279642\LaravelInfrastructure\Cache\DependencyVersions;
use Ak279642\LaravelInfrastructure\Cache\SqlCacheDependency;
use Illuminate\Console\Command;
use Throwable;

/** Short-lived cross-process probe. Never changes business data or business cache tags. */
final class SharedCachePreflightCommand extends Command
{
    protected $signature = 'infrastructure:shared-cache-preflight
        {--verify= : Verify a challenge produced by another application}
        {--scope=default : Configured shared cache scope}';

    protected $description = 'Confirm that two applications share the same Redis cache scope and dependency-version keys';

    public function handle(CacheManager $cache): int
    {
        try {
            if (! DependencyVersions::enabled()) {
                $this->error('Dependency versioning is not enabled.');
                return self::FAILURE;
            }
            DependencyVersions::validateConfiguration();
            SqlCacheDependency::validateMappings();
            $shared = $cache->shared((string) $this->option('scope'));
            $challenge = $this->option('verify');
            if ($challenge !== null) {
                if (! is_string($challenge) || ! preg_match('/\A([a-f0-9]{32})\.([a-f0-9]{32})\z/', $challenge, $parts)) {
                    $this->error('Invalid challenge format.');
                    return self::FAILURE;
                }
                [, $id, $version] = $parts;
                $tag = $this->probeTag($id);
                if ($shared->get('deployment-probe:'.$id) !== $version || ! DependencyVersions::current([$tag => $version])) {
                    $this->error('Probe missing, expired, or configured against a different shared Redis namespace.');
                    return self::FAILURE;
                }
                $this->info('Shared cache and dependency version keys are reachable from both applications.');
                return self::SUCCESS;
            }
            $id = bin2hex(random_bytes(16));
            $tag = $this->probeTag($id);
            $versions = DependencyVersions::publication([$tag], DependencyVersions::fence());
            $version = $versions[$tag] ?? null;
            if (! is_string($version) || ! $shared->put('deployment-probe:'.$id, $version, 60)) {
                $this->error('Unable to create shared cache probe; retry when the cache is healthy.');
                return self::FAILURE;
            }
            $this->line($id.'.'.$version);
            $this->info('Run this command on the other application with --verify=<challenge> within 60 seconds.');
            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error('Shared cache preflight unavailable ('.$error::class.').');
            return self::FAILURE;
        }
    }

    private function probeTag(string $id): string
    {
        return SqlCacheDependency::forTable('deployment-probe', 'probe_'.$id)[1];
    }
}
