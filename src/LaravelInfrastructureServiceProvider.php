<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure;

use Ak279642\LaravelInfrastructure\Authorization\ServiceClientAuthorizer;
use Ak279642\LaravelInfrastructure\Authorization\WorkforceAuthorizer;
use Ak279642\LaravelInfrastructure\Cache\AutomaticQueryInvalidator;
use Ak279642\LaravelInfrastructure\Cache\CacheInvalidationOutbox;
use Ak279642\LaravelInfrastructure\Cache\CacheInvalidator;
use Ak279642\LaravelInfrastructure\Cache\CacheManager;
use Ak279642\LaravelInfrastructure\Cache\DependencyVersions;
use Ak279642\LaravelInfrastructure\Cache\ExternalWriteInvalidator;
use Ak279642\LaravelInfrastructure\Cache\ObservedTablePolicy;
use Ak279642\LaravelInfrastructure\Cache\SqlCacheDependency;
use Ak279642\LaravelInfrastructure\Cache\SqlReadTracker;
use Ak279642\LaravelInfrastructure\Cache\TargetedEloquentWrites;
use Ak279642\LaravelInfrastructure\Console\Commands\DatabaseBackupCommand;
use Ak279642\LaravelInfrastructure\Console\Commands\InvalidateExternalCacheCommand;
use Ak279642\LaravelInfrastructure\Console\Commands\MediaRenameCommand;
use Ak279642\LaravelInfrastructure\Console\Commands\PruneDeliveredEventPayloadsCommand;
use Ak279642\LaravelInfrastructure\Console\Commands\ReplayCacheInvalidationCommand;
use Ak279642\LaravelInfrastructure\Console\Commands\SharedCachePreflightCommand;
use Ak279642\LaravelInfrastructure\Console\Commands\StorageAuditCommand;
use Ak279642\LaravelInfrastructure\Contracts\HttpTransport;
use Ak279642\LaravelInfrastructure\Contracts\ServiceAccessTokenProvider;
use Ak279642\LaravelInfrastructure\Contracts\ServiceClientStateProvider;
use Ak279642\LaravelInfrastructure\Contracts\TransactionManager;
use Ak279642\LaravelInfrastructure\Contracts\WorkforceAccessStateProvider;
use Ak279642\LaravelInfrastructure\Database\MigrationConnectionGuard;
use Ak279642\LaravelInfrastructure\Database\ReadOnlyConnectionGuard;
use Ak279642\LaravelInfrastructure\Database\Schema\SchemaRegistry;
use Ak279642\LaravelInfrastructure\Database\ServiceConnectionRegistry;
use Ak279642\LaravelInfrastructure\Events\EventStore;
use Ak279642\LaravelInfrastructure\Events\IdempotencyStore;
use Ak279642\LaravelInfrastructure\Events\RetryPolicy;
use Ak279642\LaravelInfrastructure\Exceptions\ApiExceptionRenderer;
use Ak279642\LaravelInfrastructure\Files\FileStorage;
use Ak279642\LaravelInfrastructure\Files\ImageProcessor;
use Ak279642\LaravelInfrastructure\Files\MediaUrl;
use Ak279642\LaravelInfrastructure\Files\PendingFileUploads;
use Ak279642\LaravelInfrastructure\Http\Client\LaravelHttpTransport;
use Ak279642\LaravelInfrastructure\Http\Controllers\MediaController;
use Ak279642\LaravelInfrastructure\Http\Middleware\RejectSensitivePaths;
use Ak279642\LaravelInfrastructure\Http\Middleware\SecurityHeaders;
use Ak279642\LaravelInfrastructure\Http\Middleware\ServiceTokenMiddleware;
use Ak279642\LaravelInfrastructure\Http\Middleware\WorkforcePermissionMiddleware;
use Ak279642\LaravelInfrastructure\Integration\Core\CoreApiClient;
use Ak279642\LaravelInfrastructure\Integration\Core\CoreClient;
use Ak279642\LaravelInfrastructure\Integration\Core\CoreIdentityClient;
use Ak279642\LaravelInfrastructure\Observers\CacheObserver;
use Ak279642\LaravelInfrastructure\Services\ClientCredentialsServiceTokenProvider;
use Ak279642\LaravelInfrastructure\Services\ServiceTokenIssuer;
use Ak279642\LaravelInfrastructure\Services\ServiceTokenVerifier;
use Ak279642\LaravelInfrastructure\Slugs\SlugGenerator;
use Ak279642\LaravelInfrastructure\Transactions\LaravelTransactionManager;
use Ak279642\LaravelInfrastructure\Validation\ValidationContext;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Debug\ExceptionHandler as ExceptionHandlerContract;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Throwable;

final class LaravelInfrastructureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/laravel-infrastructure.php', 'laravel-infrastructure');

        $this->app->singleton(CacheManager::class, function ($app): CacheManager {
            return new CacheManager(
                $app->make(CacheFactory::class),
                $app['config']->get('laravel-infrastructure.cache.store'),
                $app['config']->get('laravel-infrastructure.cache.namespace'),
            );
        });

        $this->app->singleton(CacheInvalidator::class, fn ($app): CacheInvalidator => new CacheInvalidator(
            $app->make(CacheManager::class),
        ));

        $this->app->singleton(AutomaticQueryInvalidator::class);
        $this->app->singleton(ExternalWriteInvalidator::class);
        $this->app->scoped(SqlReadTracker::class);
        $this->app->scoped(TargetedEloquentWrites::class);

        $this->app->singleton(CacheObserver::class, fn ($app): CacheObserver => new CacheObserver(
            $app->make(CacheInvalidator::class),
        ));

        $this->app->singleton(
            ServiceConnectionRegistry::class,
            fn ($app): ServiceConnectionRegistry => new ServiceConnectionRegistry(
                $app->make(DatabaseManager::class),
            ),
        );
        $this->app->singleton(
            MigrationConnectionGuard::class,
            fn ($app): MigrationConnectionGuard => new MigrationConnectionGuard(
                $app->make(DatabaseManager::class),
            ),
        );
        $this->app->singleton(
            ReadOnlyConnectionGuard::class,
            fn ($app): ReadOnlyConnectionGuard => new ReadOnlyConnectionGuard(
                $app->make(DatabaseManager::class),
            ),
        );
        $this->app->singleton(ServiceTokenIssuer::class, function ($app): ServiceTokenIssuer {
            $configuration = $app['config'];
            $privateKey = $configuration->get('laravel-infrastructure.service_auth.private_key');
            $privateKeyPath = $configuration->get('laravel-infrastructure.service_auth.private_key_path');

            if (
                (! is_string($privateKey) || $privateKey === '')
                && is_string($privateKeyPath)
                && $privateKeyPath !== ''
            ) {
                $loadedKey = @file_get_contents($privateKeyPath);
                $privateKey = is_string($loadedKey) ? $loadedKey : '';
            }

            return new ServiceTokenIssuer(
                (string) $configuration->get('laravel-infrastructure.service_auth.issuer', ''),
                (string) $configuration->get('laravel-infrastructure.service_auth.active_key_id', ''),
                is_string($privateKey) ? $privateKey : '',
                (int) $configuration->get('laravel-infrastructure.service_auth.max_ttl_seconds', 300),
            );
        });
        $this->app->singleton(ServiceTokenVerifier::class, fn ($app): ServiceTokenVerifier => new ServiceTokenVerifier(
            (string) $app['config']->get('laravel-infrastructure.service_auth.issuer', ''),
            (string) $app['config']->get('laravel-infrastructure.service_auth.audience', ''),
            (array) $app['config']->get('laravel-infrastructure.service_auth.public_keys', []),
            (int) $app['config']->get('laravel-infrastructure.service_auth.leeway_seconds', 30),
            (int) $app['config']->get('laravel-infrastructure.service_auth.max_ttl_seconds', 300),
        ));

        // Resolve host adapters lazily; no default allow-all provider exists.
        $this->app->scoped(ServiceClientAuthorizer::class, fn ($app): ServiceClientAuthorizer => new ServiceClientAuthorizer(
            $app->bound(ServiceClientStateProvider::class) ? $app->make(ServiceClientStateProvider::class) : null,
        ));
        $this->app->scoped(WorkforceAuthorizer::class, fn ($app): WorkforceAuthorizer => new WorkforceAuthorizer(
            (string) $app['config']->get('laravel-infrastructure.workforce_auth.issuer', ''),
            (string) $app['config']->get('laravel-infrastructure.workforce_auth.audience', ''),
            $app->bound(WorkforceAccessStateProvider::class) ? $app->make(WorkforceAccessStateProvider::class) : null,
        ));

        $this->app->singleton(HttpTransport::class, fn ($app): HttpTransport => new LaravelHttpTransport(
            $app->make(Factory::class),
        ));
        $this->app->singleton(ServiceAccessTokenProvider::class, function ($app): ServiceAccessTokenProvider {
            $configuration = $app['config']->get('laravel-infrastructure.core_client', []);
            $baseUrl = rtrim((string) ($configuration['base_url'] ?? ''), '/');
            $tokenPath = '/'.ltrim((string) ($configuration['token_path'] ?? '/internal/v1/service-tokens'), '/');
            $cacheFactory = $app->make(CacheFactory::class);
            $cacheStore = is_string($configuration['cache_store'] ?? null) && $configuration['cache_store'] !== ''
                ? $cacheFactory->store($configuration['cache_store'])
                : $cacheFactory->store();
            $projectNamespace = trim((string) $app['config']->get('laravel-infrastructure.cache.namespace'));
            $tokenNamespace = 'infrastructure:service-token:v2';
            if ($projectNamespace !== '') {
                $tokenNamespace .= ':'.hash('sha256', $projectNamespace);
            }

            return new ClientCredentialsServiceTokenProvider(
                $app->make(HttpTransport::class),
                $cacheStore,
                $baseUrl !== '' ? $baseUrl.$tokenPath : '',
                (string) ($configuration['client_id'] ?? ''),
                (string) ($configuration['client_secret'] ?? ''),
                (int) ($configuration['token_timeout_seconds'] ?? 5),
                (int) ($configuration['token_connect_timeout_seconds'] ?? 2),
                (int) ($configuration['token_clock_skew_seconds'] ?? 15),
                (int) ($configuration['token_max_ttl_seconds'] ?? 300),
                (string) $app['config']->get('laravel-infrastructure.logging.correlation_header', 'X-Request-ID'),
                $configuration['cache_namespace'] ?? $tokenNamespace,
            );
        });
        $this->app->singleton(CoreApiClient::class, function ($app): CoreApiClient {
            $configuration = $app['config']->get('laravel-infrastructure.core_client', []);

            return new CoreApiClient(
                $app->make(HttpTransport::class),
                $app->make(ServiceAccessTokenProvider::class),
                (string) ($configuration['base_url'] ?? ''),
                (string) ($configuration['audience'] ?? ''),
                (array) ($configuration['allowed_scopes'] ?? []),
                (int) ($configuration['timeout_seconds'] ?? 8),
                (int) ($configuration['connect_timeout_seconds'] ?? 3),
                (int) ($configuration['max_attempts'] ?? 2),
                (int) ($configuration['retry_delay_ms'] ?? 100),
                (string) $app['config']->get('laravel-infrastructure.logging.correlation_header', 'X-Request-ID'),
            );
        });
        $this->app->singleton(CoreIdentityClient::class);
        $this->app->singleton(CoreClient::class);

        // Event storage is lazy and opt-in; no schema is created at package boot.
        $this->app->singleton(EventStore::class, function ($app): EventStore {
            $service = (string) $app['config']->get('laravel-infrastructure.events.service', '');
            $registry = $app->make(ServiceConnectionRegistry::class);

            return new EventStore($registry->connection($service), $service);
        });
        $this->app->singleton(IdempotencyStore::class, function ($app): IdempotencyStore {
            $service = (string) $app['config']->get('laravel-infrastructure.events.service', '');

            return new IdempotencyStore($app->make(ServiceConnectionRegistry::class)->connection($service));
        });
        $this->app->singleton(RetryPolicy::class, fn ($app): RetryPolicy => new RetryPolicy(
            (int) $app['config']->get('laravel-infrastructure.events.max_attempts', 8),
            (int) $app['config']->get('laravel-infrastructure.events.base_delay_seconds', 5),
            (int) $app['config']->get('laravel-infrastructure.events.max_delay_seconds', 900),
            (int) $app['config']->get('laravel-infrastructure.events.lease_seconds', 120),
        ));

        $this->app->singleton(SchemaRegistry::class);
        $this->app->singleton(FileStorage::class, fn ($app): FileStorage => new FileStorage(
            $app->make(FilesystemFactory::class),
        ));
        $this->app->singleton(ImageProcessor::class, fn ($app): ImageProcessor => new ImageProcessor(
            $app->make(FileStorage::class),
        ));
        $this->app->scoped(PendingFileUploads::class, fn ($app): PendingFileUploads => new PendingFileUploads(
            $app->make(FilesystemFactory::class),
        ));
        $this->app->singleton(SlugGenerator::class, fn ($app): SlugGenerator => new SlugGenerator(
            $app->make(CacheManager::class),
            $app->make(SchemaRegistry::class),
        ));

        $this->app->scoped(ValidationContext::class, fn (): ValidationContext => new ValidationContext);

        $this->app->bind(TransactionManager::class, LaravelTransactionManager::class);
        $this->app->singleton(ApiExceptionRenderer::class);
    }

    public function boot(): void
    {
        SqlCacheDependency::validateMappings();
        DependencyVersions::validateConfiguration();
        CacheInvalidationOutbox::validateConfiguration();
        ObservedTablePolicy::validateConfiguration();
        $migrationGuard = $this->app->make(MigrationConnectionGuard::class);
        $readOnlyGuard = $this->app->make(ReadOnlyConnectionGuard::class);
        $events = $this->app->make(EventDispatcher::class);
        // DB::purge(), read/write aliases and dynamically created connections
        // must not lose the pre-execution guards installed at boot.
        $events->listen(ConnectionEstablished::class, static function (ConnectionEstablished $event) use ($migrationGuard, $readOnlyGuard): void {
            $migrationGuard->registerConnection($event->connection);
            if (in_array($event->connection->getName(), $readOnlyGuard->referenceConnections(), true)) {
                $readOnlyGuard->registerConnection($event->connection);
            }
        });
        $migrationGuard->register();
        $readOnlyGuard->register();

        $this->publishes([
            __DIR__.'/../config/laravel-infrastructure.php' => config_path('laravel-infrastructure.php'),
        ], 'laravel-infrastructure-config');

        if ((bool) config('laravel-infrastructure.auto_invalidation.enabled', false)) {
            $watcher = $this->app->make(AutomaticQueryInvalidator::class);
            $events->listen(ConnectionEstablished::class, static fn (ConnectionEstablished $event) => $watcher->registerConnection($event->connection));
            foreach ($this->app->make(DatabaseManager::class)->getConnections() as $connection) {
                $watcher->registerConnection($connection);
            }
            $events->listen(QueryExecuted::class, [$watcher, 'onQuery']);
            $events->listen(QueryExecuted::class, static function (QueryExecuted $event): void {
                app(SqlReadTracker::class)->observe($event);
            });
            $events->listen(TransactionRolledBack::class, [$watcher, 'onRollback']);
            $events->listen(TransactionBeginning::class, [$watcher, 'onBegin']);
            $events->listen(TransactionCommitted::class, [$watcher, 'onCommit']);
        }

        $events->listen(
            TransactionRolledBack::class,
            function (TransactionRolledBack $event): void {
                app(PendingFileUploads::class)->rolledBack(
                    (string) $event->connection->getName(),
                    $event->connection->transactionLevel(),
                );
            },
        );

        $events->listen(
            TransactionCommitted::class,
            function (TransactionCommitted $event): void {
                if ($event->connection->transactionLevel() !== 0) {
                    return;
                }

                app(PendingFileUploads::class)->committed(
                    (string) $event->connection->getName(),
                );
            },
        );

        $router = $this->app->make(Router::class);
        $router->aliasMiddleware(
            'infrastructure.security-headers',
            SecurityHeaders::class,
        );
        $router->aliasMiddleware(
            'infrastructure.reject-sensitive-paths',
            RejectSensitivePaths::class,
        );
        $router->aliasMiddleware(
            'infrastructure.service-token',
            ServiceTokenMiddleware::class,
        );
        $router->aliasMiddleware('infrastructure.workforce-permission', WorkforcePermissionMiddleware::class);

        if ((bool) config('laravel-infrastructure.assets.enabled', true)) {
            $aliases = MediaUrl::aliases();
            $aliasPattern = implode('|', array_map(
                static fn (string $alias): string => preg_quote($alias, '#'),
                array_keys($aliases),
            ));

            // Private assets use the host application's session guards. Only the
            // protected route needs web middleware; public assets stay stateless.
            // Applications may choose another prefix/name without replacing this route.
            $privatePath = trim((string) config('laravel-infrastructure.assets.private_route_path', '_infrastructure/files'), '/');
            $privateName = (string) config('laravel-infrastructure.assets.private_route_name', 'laravel-infrastructure.assets.private');
            if (
                preg_match('#^[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*$#D', $privatePath) !== 1
                || preg_match('/^[A-Za-z0-9_.-]+$/D', $privateName) !== 1
            ) {
                throw new InvalidArgumentException('Invalid private media route configuration.');
            }

            $router->get($privatePath.'/{token}', [MediaController::class, 'privateFile'])
                ->middleware('web')
                ->where('token', '[A-Za-z0-9_-]+')
                ->name($privateName);

            $router->get('_infrastructure/media/missing', [MediaController::class, 'missing'])
                ->name('laravel-infrastructure.assets.missing');

            if ($aliasPattern !== '') {
                $router->get('{alias}/{path}', [MediaController::class, 'publicFile'])
                    ->where('alias', '(?:'.$aliasPattern.')')
                    ->where('path', '.*')
                    ->name('laravel-infrastructure.assets.public');
            }
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                DatabaseBackupCommand::class,
                InvalidateExternalCacheCommand::class,
                ReplayCacheInvalidationCommand::class,
                SharedCachePreflightCommand::class,
                StorageAuditCommand::class,
                MediaRenameCommand::class,
                PruneDeliveredEventPayloadsCommand::class,
            ]);
        }

        if (! (bool) config('laravel-infrastructure.responses.exception_renderer_enabled', true)) {
            return;
        }

        $handler = $this->app->make(ExceptionHandlerContract::class);

        $renderer = $this->app->make(ApiExceptionRenderer::class);

        $handler->reportable(
            function (Throwable $exception) use ($renderer): bool {
                if (! app()->bound('request')) {
                    return true;
                }

                $request = request();

                if (! $renderer->shouldRender($request)) {
                    return true;
                }

                $renderer->report($exception, $request);

                // The package has either logged the exception through the
                // redacted structured logger or intentionally suppressed a
                // low-signal client error.
                return false;
            },
        );

        $handler->renderable(
            function (Throwable $exception, Request $request) use ($renderer) {
                if (! $renderer->shouldRender($request)) {
                    return null;
                }

                return $renderer->render($exception, $request);
            },
        );
    }
}
