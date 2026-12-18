<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Http\Middleware;

use Ak279642\LaravelInfrastructure\Authorization\WorkforceAuthorizer;
use Ak279642\LaravelInfrastructure\Contracts\ResourceContextResolver;
use Ak279642\LaravelInfrastructure\Contracts\WorkforcePrincipalResolver;
use Ak279642\LaravelInfrastructure\Http\Responses\ApiResponse;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class WorkforcePermissionMiddleware
{
    public function __construct(
        private readonly WorkforceAuthorizer $authorizer,
        private readonly Container $container,
    ) {}

    /** Route metadata must be static/trusted; never use a request-selected permission or domain. */
    public function handle(Request $request, Closure $next, string $domain, string $permission, ?string $resourceType = null): Response
    {
        try {
            $principal = $this->container->make(WorkforcePrincipalResolver::class)->resolve($request);
            if ($principal === null || ! $this->authorizer->authenticated($principal)) {
                return ApiResponse::error('Unauthenticated.', 401, errorCode: 'INVALID_WORKFORCE_PRINCIPAL');
            }

            $resource = null;
            if ($resourceType !== null) {
                $resource = $this->container->make(ResourceContextResolver::class)->resolve($request, $domain, $resourceType);
                if ($resource === null || $resource->resourceType !== $resourceType) {
                    return ApiResponse::error('Forbidden.', 403, errorCode: 'WORKFORCE_PERMISSION_DENIED');
                }
            }
            if (! $this->authorizer->allows($principal, $domain, $permission, $resource)) {
                return ApiResponse::error('Forbidden.', 403, errorCode: 'WORKFORCE_PERMISSION_DENIED');
            }
        } catch (Throwable $exception) {
            // Fail closed. No state, credentials or internal exception details in the response.
            return ApiResponse::error('Authorization unavailable.', 503, errorCode: 'AUTHORIZATION_UNAVAILABLE');
        }

        return $next($request);
    }
}
