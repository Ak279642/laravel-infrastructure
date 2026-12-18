<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Tests\Feature;

use Ak279642\LaravelInfrastructure\Authorization\PermissionGrant;
use Ak279642\LaravelInfrastructure\Authorization\ResourceContext;
use Ak279642\LaravelInfrastructure\Authorization\WorkforceAccessState;
use Ak279642\LaravelInfrastructure\Authorization\WorkforcePrincipal;
use Ak279642\LaravelInfrastructure\Contracts\ResourceContextResolver;
use Ak279642\LaravelInfrastructure\Contracts\WorkforceAccessStateProvider;
use Ak279642\LaravelInfrastructure\Contracts\WorkforcePrincipalResolver;
use Ak279642\LaravelInfrastructure\Tests\TestCase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use RuntimeException;

final class WorkforcePermissionMiddlewareTest extends TestCase
{
    public function test_route_enforces_current_domain_and_record_scope(): void
    {
        config()->set('laravel-infrastructure.workforce_auth.issuer', 'core');
        config()->set('laravel-infrastructure.workforce_auth.audience', 'admin');
        $principal = new class implements WorkforcePrincipalResolver
        {
            public ?WorkforcePrincipal $value = null;

            public function resolve(Request $request): ?WorkforcePrincipal
            {
                return $this->value;
            }
        };
        $provider = new class implements WorkforceAccessStateProvider
        {
            public int $version = 7;

            public bool $fail = false;

            public function current(WorkforcePrincipal $principal, string $domain): ?WorkforceAccessState
            {
                if ($this->fail) {
                    throw new RuntimeException('provider unavailable');
                }
                if ($domain !== 'buyback') {
                    return null;
                }

                return new WorkforceAccessState(
                    'staff1',
                    'session1',
                    'admin',
                    'buyback',
                    true,
                    true,
                    true,
                    $this->version,
                    [new PermissionGrant('leads.read', 'self')]
                );
            }
        };
        $resource = new class implements ResourceContextResolver
        {
            public function resolve(Request $request, string $domain, string $resourceType): ?ResourceContext
            {
                return match ($request->route('lead')) {
                    'mine' => new ResourceContext('buyback', 'lead', 'mine', 'staff1'),
                    'other' => new ResourceContext('buyback', 'lead', 'other', 'staff2'),
                    default => null,
                };
            }
        };
        $this->app->instance(WorkforcePrincipalResolver::class, $principal);
        $this->app->instance(WorkforceAccessStateProvider::class, $provider);
        $this->app->instance(ResourceContextResolver::class, $resource);
        Route::get('/authz-test/{lead}', fn () => response()->json(['ok' => true]))
            ->middleware('infrastructure.workforce-permission:buyback,leads.read,lead');
        $this->getJson('/authz-test/mine')->assertStatus(401);
        $principal->value = new WorkforcePrincipal('core', 'staff1', 'session1', 'admin', time() + 60, 7);
        $this->getJson('/authz-test/mine')->assertOk();
        $this->getJson('/authz-test/other?ownerStaffId=staff1')->assertStatus(403);
        $this->getJson('/authz-test/unknown')->assertStatus(403);
        $provider->version = 8;
        $this->getJson('/authz-test/mine')->assertStatus(403);
        $provider->fail = true;
        $this->getJson('/authz-test/mine')->assertStatus(503)->assertJsonPath('error_code', 'AUTHORIZATION_UNAVAILABLE');
    }
}
