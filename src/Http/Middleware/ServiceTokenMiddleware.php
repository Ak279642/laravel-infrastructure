<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Http\Middleware;

use Ak279642\LaravelInfrastructure\Authorization\AuthorizationUnavailableException;
use Ak279642\LaravelInfrastructure\Authorization\ServiceClientAuthorizer;
use Ak279642\LaravelInfrastructure\Exceptions\AccessForbiddenException;
use Ak279642\LaravelInfrastructure\Exceptions\ServiceUnavailableException;
use Ak279642\LaravelInfrastructure\Exceptions\UnauthorizedException;
use Ak279642\LaravelInfrastructure\Services\InvalidServiceTokenException;
use Ak279642\LaravelInfrastructure\Services\ServiceTokenClaims;
use Ak279642\LaravelInfrastructure\Services\ServiceTokenVerifier;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ServiceTokenMiddleware
{
    public function __construct(
        private readonly ServiceTokenVerifier $verifier,
        private readonly ?ServiceClientAuthorizer $authorizer = null,
    ) {}

    public function handle(Request $request, Closure $next, string ...$requiredScopes): Response
    {
        $attribute = ServiceTokenClaims::requestAttribute();
        $request->attributes->remove($attribute);
        $token = $request->bearerToken();

        if (! is_string($token) || $token === '') {
            throw new UnauthorizedException('Unauthenticated.');
        }

        try {
            $principal = $this->verifier->verify($token);
            ($this->authorizer ?? new ServiceClientAuthorizer)->validate($principal);
        } catch (AuthorizationUnavailableException $exception) {
            throw new ServiceUnavailableException('Authorization state is unavailable.', previous: $exception);
        } catch (InvalidServiceTokenException $exception) {
            throw new UnauthorizedException('Unauthenticated.', $exception);
        }

        $requiredScopes = array_values(array_filter(
            array_map('trim', $requiredScopes),
            static fn (string $scope): bool => $scope !== '',
        ));

        if (! $principal->hasScopes($requiredScopes)) {
            throw new AccessForbiddenException('Service token does not include a required permission.');
        }

        $request->attributes->set($attribute, $principal);

        return $next($request);
    }
}
