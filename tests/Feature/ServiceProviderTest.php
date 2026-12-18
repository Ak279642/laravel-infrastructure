<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Tests\Feature;

use Ak279642\LaravelInfrastructure\Cache\CacheInvalidator;
use Ak279642\LaravelInfrastructure\Cache\CacheManager;
use Ak279642\LaravelInfrastructure\Contracts\HttpTransport;
use Ak279642\LaravelInfrastructure\Contracts\ServiceAccessTokenProvider;
use Ak279642\LaravelInfrastructure\Contracts\TransactionManager;
use Ak279642\LaravelInfrastructure\Database\MigrationConnectionGuard;
use Ak279642\LaravelInfrastructure\Database\ReadOnlyConnectionGuard;
use Ak279642\LaravelInfrastructure\Database\Schema\SchemaRegistry;
use Ak279642\LaravelInfrastructure\Database\ServiceConnectionRegistry;
use Ak279642\LaravelInfrastructure\Exceptions\ApiExceptionRenderer;
use Ak279642\LaravelInfrastructure\Files\FileStorage;
use Ak279642\LaravelInfrastructure\Http\Client\LaravelHttpTransport;
use Ak279642\LaravelInfrastructure\Http\Middleware\ServiceTokenMiddleware;
use Ak279642\LaravelInfrastructure\Integration\Core\CoreApiClient;
use Ak279642\LaravelInfrastructure\Integration\Core\CoreClient;
use Ak279642\LaravelInfrastructure\Integration\Core\CoreIdentityClient;
use Ak279642\LaravelInfrastructure\Observers\CacheObserver;
use Ak279642\LaravelInfrastructure\Services\ClientCredentialsServiceTokenProvider;
use Ak279642\LaravelInfrastructure\Services\ServiceTokenIssuer;
use Ak279642\LaravelInfrastructure\Services\ServiceTokenVerifier;
use Ak279642\LaravelInfrastructure\Slugs\SlugGenerator;
use Ak279642\LaravelInfrastructure\Tests\TestCase;
use Ak279642\LaravelInfrastructure\Validation\ValidationContext;
use Illuminate\Routing\Router;

final class ServiceProviderTest extends TestCase
{
    public function test_package_uses_laravel_default_cache_store(): void
    {
        self::assertNull(config('laravel-infrastructure.cache.store'));
        self::assertSame(
            $this->app['cache']->store()->getStore(),
            $this->app->make(CacheManager::class)->getStore(),
        );
    }

    public function test_service_provider_registers_required_infrastructure_services(): void
    {
        self::assertInstanceOf(
            CacheManager::class,
            $this->app->make(CacheManager::class),
        );

        self::assertInstanceOf(
            TransactionManager::class,
            $this->app->make(TransactionManager::class),
        );

        self::assertInstanceOf(
            FileStorage::class,
            $this->app->make(FileStorage::class),
        );

        self::assertInstanceOf(
            SlugGenerator::class,
            $this->app->make(SlugGenerator::class),
        );

        self::assertInstanceOf(
            ValidationContext::class,
            $this->app->make(ValidationContext::class),
        );

        self::assertInstanceOf(
            ServiceTokenIssuer::class,
            $this->app->make(ServiceTokenIssuer::class),
        );

        self::assertInstanceOf(
            ServiceTokenVerifier::class,
            $this->app->make(ServiceTokenVerifier::class),
        );

        self::assertInstanceOf(HttpTransport::class, $this->app->make(HttpTransport::class));
        self::assertInstanceOf(LaravelHttpTransport::class, $this->app->make(HttpTransport::class));
        self::assertInstanceOf(ServiceAccessTokenProvider::class, $this->app->make(ServiceAccessTokenProvider::class));
        self::assertInstanceOf(ClientCredentialsServiceTokenProvider::class, $this->app->make(ServiceAccessTokenProvider::class));
        self::assertInstanceOf(CoreApiClient::class, $this->app->make(CoreApiClient::class));
        self::assertInstanceOf(CoreIdentityClient::class, $this->app->make(CoreIdentityClient::class));
        self::assertInstanceOf(CoreClient::class, $this->app->make(CoreClient::class));

        self::assertInstanceOf(
            ServiceConnectionRegistry::class,
            $this->app->make(ServiceConnectionRegistry::class),
        );
        self::assertInstanceOf(
            MigrationConnectionGuard::class,
            $this->app->make(MigrationConnectionGuard::class),
        );
        self::assertInstanceOf(
            ReadOnlyConnectionGuard::class,
            $this->app->make(ReadOnlyConnectionGuard::class),
        );

        self::assertSame(
            ServiceTokenMiddleware::class,
            $this->app->make(Router::class)->getMiddleware()['infrastructure.service-token'],
        );
    }

    public function test_singletons_are_stable_and_request_context_is_scoped(): void
    {
        foreach ([
            CacheManager::class,
            CacheInvalidator::class,
            CacheObserver::class,
            SchemaRegistry::class,
            FileStorage::class,
            SlugGenerator::class,
            ApiExceptionRenderer::class,
        ] as $service) {
            self::assertSame(
                $this->app->make($service),
                $this->app->make($service),
                "Expected [{$service}] to be a singleton.",
            );
        }

        $firstContext = $this->app->make(ValidationContext::class);

        self::assertSame(
            $firstContext,
            $this->app->make(ValidationContext::class),
        );

        $this->app->forgetScopedInstances();

        self::assertNotSame(
            $firstContext,
            $this->app->make(ValidationContext::class),
        );
    }

    public function test_transaction_manager_remains_transient_and_stateless(): void
    {
        self::assertNotSame(
            $this->app->make(TransactionManager::class),
            $this->app->make(TransactionManager::class),
        );
    }
}
