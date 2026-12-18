<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Contracts;

use Ak279642\LaravelInfrastructure\Authorization\WorkforcePrincipal;
use Illuminate\Http\Request;

interface WorkforcePrincipalResolver
{
    /** Verify credentials using the host's trusted authentication mechanism, including required MFA policy. */
    public function resolve(Request $request): ?WorkforcePrincipal;
}
