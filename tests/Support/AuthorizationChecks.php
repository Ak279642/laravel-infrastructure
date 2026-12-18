<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Tests\Support;

use Ak279642\LaravelInfrastructure\Authorization\AuthorizationUnavailableException;
use Ak279642\LaravelInfrastructure\Authorization\PermissionGrant;
use Ak279642\LaravelInfrastructure\Authorization\ResourceContext;
use Ak279642\LaravelInfrastructure\Authorization\ServiceClientAuthorizer;
use Ak279642\LaravelInfrastructure\Authorization\ServiceClientState;
use Ak279642\LaravelInfrastructure\Authorization\WorkforceAccessState;
use Ak279642\LaravelInfrastructure\Authorization\WorkforceAuthorizer;
use Ak279642\LaravelInfrastructure\Authorization\WorkforcePrincipal;
use Ak279642\LaravelInfrastructure\Cache\ServiceCacheKey;
use Ak279642\LaravelInfrastructure\Contracts\ServiceClientStateProvider;
use Ak279642\LaravelInfrastructure\Contracts\WorkforceAccessStateProvider;
use Ak279642\LaravelInfrastructure\Services\InvalidServiceTokenException;
use Ak279642\LaravelInfrastructure\Services\ServiceTokenClaims;
use Ak279642\LaravelInfrastructure\Services\ServiceTokenIssuer;
use Ak279642\LaravelInfrastructure\Services\ServiceTokenVerifier;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Shared deterministic checks: executable with or without PHPUnit/Laravel. */
final class AuthorizationChecks
{
    public static function run(callable $check): void
    {
        $client = new class implements ServiceClientStateProvider
        {
            public ?ServiceClientState $state = null;

            public bool $fail = false;

            public ?string $seenJti = null;

            public function current(string $clientId, string $audience, ?string $tokenId = null): ?ServiceClientState
            {
                $this->seenJti = $tokenId;
                if ($this->fail) {
                    throw new RuntimeException('offline');
                }

                return $this->state;
            }
        };
        $claims = new ServiceTokenClaims('core', 'client', 'buyback', ['users.read'], 100, 100, 200, 'token1', 7);
        $service = new ServiceClientAuthorizer($client);
        $throws = static function (callable $action, string $class): bool {
            try {
                $action();

                return false;
            } catch (Throwable $error) {
                return $error instanceof $class;
            }
        };
        $client->state = new ServiceClientState('client', 'buyback', true, 7, ['users.read']);
        $service->validate($claims);
        $check($client->seenJti === 'token1', 'valid service token and JTI passed to provider');
        foreach ([
            'disabled' => new ServiceClientState('client', 'buyback', false, 7, ['users.read']),
            'version changed' => new ServiceClientState('client', 'buyback', true, 8, ['users.read']),
            'token revoked' => new ServiceClientState('client', 'buyback', true, 7, ['users.read'], true),
            'scope removed' => new ServiceClientState('client', 'buyback', true, 7, ['users.write']),
            'wrong audience' => new ServiceClientState('client', 'core', true, 7, ['users.read']),
            'wrong client' => new ServiceClientState('other', 'buyback', true, 7, ['users.read']),
            'unknown client' => null,
        ] as $name => $state) {
            $client->state = $state;
            $check($throws(fn () => $service->validate($claims), InvalidServiceTokenException::class), 'service denies '.$name);
        }
        $client->fail = true;
        $check($throws(fn () => $service->validate($claims), AuthorizationUnavailableException::class), 'service fails closed on outage');
        $check($throws(fn () => (new ServiceClientAuthorizer)->validate($claims), AuthorizationUnavailableException::class), 'service fails closed with missing provider');
        $client->fail = false;
        $client->state = new ServiceClientState('client', 'buyback', true, 8, ['users.read']);
        [$private, $public] = RsaKeyPair::generate();
        $issuer = new ServiceTokenIssuer('core', 'key1', $private);
        $verifier = new ServiceTokenVerifier('core', 'buyback', ['key1' => $public]);
        $token = $service->issueForAuthenticatedClient($issuer, 'client', 'buyback', ['users.read'], 60);
        $fresh = $verifier->verify($token);
        $service->validate($fresh);
        $check($fresh->authorizationVersion === 8 && $fresh->tokenId !== 'token1', 'reissued token uses current version and fresh JTI');
        $check($throws(fn () => $service->issueForAuthenticatedClient($issuer, 'client', 'buyback', ['users.write'], 60), InvalidServiceTokenException::class), 'issuance denies excess scopes');
        $check($throws(fn () => $service->issueForAuthenticatedClient($issuer, 'client', 'core', ['users.read'], 60), InvalidServiceTokenException::class), 'issuance denies wrong audience');

        $staff = new class implements WorkforceAccessStateProvider
        {
            public array $states = [];

            public bool $fail = false;

            public function current(WorkforcePrincipal $principal, string $domain): ?WorkforceAccessState
            {
                if ($this->fail) {
                    throw new RuntimeException('offline');
                }

                return $this->states[$domain] ?? null;
            }
        };
        $principal = new WorkforcePrincipal('core', 'staff1', 'session1', 'admin', 200, 7);
        $authorizer = new WorkforceAuthorizer('core', 'admin', $staff);
        $state = static fn (
            array $grants,
            string $domain = 'buyback',
            int $version = 7,
            bool $member = true,
            bool $active = true,
            bool $session = true
        ) => new WorkforceAccessState('staff1', 'session1', 'admin', $domain, $active, $session, $member, $version, $grants);
        $resource = new ResourceContext('buyback', 'lead', 'lead1', 'staff1', ['team1'], 'store1', 'city1');
        $allow = static fn (?ResourceContext $r = null, string $d = 'buyback', string $p = 'leads.read') => $authorizer->allows($principal, $d, $p, $r, 150);
        foreach ([
            new PermissionGrant('leads.read', 'domain'),
            new PermissionGrant('leads.read', 'self'),
            new PermissionGrant('leads.read', 'team', 'team1'),
            new PermissionGrant('leads.read', 'city', 'city1'),
            new PermissionGrant('leads.read', 'store', 'store1'),
            new PermissionGrant('leads.read', 'resource', 'lead1', 'lead')
        ] as $grant) {
            $staff->states['buyback'] = $state([$grant]);
            $check($allow($resource), 'allows matching '.$grant->scopeType.' scope');
            $check($allow() === ($grant->scopeType === 'domain'), 'resource required for '.$grant->scopeType.' scope');
        }
        foreach ([
            new PermissionGrant('leads.read', 'team', 'team2'),
            new PermissionGrant('leads.read', 'store', 'store2'),
            new PermissionGrant('leads.read', 'city', 'city2'),
            new PermissionGrant('leads.read', 'resource', 'lead1', 'order'),
            new PermissionGrant('leads.read', 'unknown'),
            new PermissionGrant('leads.read', 'domain', 'bad'),
            new PermissionGrant('leads.read', 'domain', startsAt: 151),
            new PermissionGrant('leads.read', 'domain', endsAt: 150)
        ] as $grant) {
            $staff->states['buyback'] = $state([$grant]);
            $check(! $allow($resource), 'denies mismatched, malformed or inactive grant '.$grant->scopeType);
        }
        $domainGrant = new PermissionGrant('leads.read', 'domain');
        $staff->states['buyback'] = $state([$domainGrant]);
        $check(! $allow($resource, p: 'leads.write'), 'missing permission denied');
        $check(! $allow(new ResourceContext('accessories', 'lead', 'lead1')), 'foreign resource domain denied');
        $check(! $allow(d: 'accessories'), 'single-domain membership cannot inherit access');
        $staff->states['accessories'] = $state([new PermissionGrant('orders.read', 'domain')], 'accessories');
        $check($allow(d: 'accessories', p: 'orders.read') && ! $allow(d: 'accessories'), 'multi-domain permissions remain separate');
        foreach ([
            $state([$domainGrant], version: 8),
            $state([$domainGrant], member: false),
            $state([$domainGrant], active: false),
            $state([$domainGrant], session: false),
            $state([$domainGrant], domain: 'accessories')
        ] as $bad) {
            $staff->states['buyback'] = $bad;
            $check(! $allow($resource), 'stale version, inactive membership/session/staff or wrong domain denied');
        }
        $staff->states['buyback'] = $state([$domainGrant]);
        $check(! $authorizer->allows(
            new WorkforcePrincipal('core', 'staff1', 'session1', 'admin', 200, 7, 'service'),
            'buyback',
            'leads.read',
            null,
            150
        ), 'machine principal cannot inherit workforce access');
        $check(! $authorizer->allows(
            new WorkforcePrincipal('core', 'staff1', 'session1', 'other', 200, 7),
            'buyback',
            'leads.read',
            null,
            150
        ), 'wrong audience denied');
        $check(! $authorizer->allows(
            new WorkforcePrincipal('other', 'staff1', 'session1', 'admin', 200, 7),
            'buyback',
            'leads.read',
            null,
            150
        ), 'wrong issuer denied');
        $check(! $authorizer->allows($principal, 'buyback', 'leads.read', null, 200), 'expired principal denied');
        $staff->fail = true;
        $check($throws(fn () => $allow($resource), AuthorizationUnavailableException::class), 'workforce fails closed on outage');
        $check($throws(fn () => (new WorkforceAuthorizer('core', 'admin'))->allows($principal, 'buyback', 'leads.read', null, 150), AuthorizationUnavailableException::class), 'workforce fails closed with missing provider');
        $key = static fn (int $version, string $domain = 'buyback', string $aud = 'admin') => ServiceCacheKey::authorization('core:staff', 'core', $aud, 'workforce', 'staff1', $domain, $version, 'grants');
        $check($key(7) === $key(7) && $key(7) !== $key(8), 'authorization cache version isolation');
        $check($key(7) !== $key(7, 'accessories') && $key(7) !== $key(7, aud: 'other'), 'authorization cache domain and audience isolation');
        $check(ServiceCacheKey::make('core:identity', 'user:1') === 'core:identity:user:1', 'namespaced identity key');
        $check($throws(fn () => ServiceCacheKey::make('Core:*', 'key'), InvalidArgumentException::class), 'invalid namespace rejected');
    }
}
