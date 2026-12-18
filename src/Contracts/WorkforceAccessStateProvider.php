<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Contracts;

use Ak279642\LaravelInfrastructure\Authorization\WorkforceAccessState;
use Ak279642\LaravelInfrastructure\Authorization\WorkforcePrincipal;

interface WorkforceAccessStateProvider
{
    /** Fresh state from Core, including session revocation and active domain-scoped membership. */
    public function current(WorkforcePrincipal $principal, string $domain): ?WorkforceAccessState;
}
