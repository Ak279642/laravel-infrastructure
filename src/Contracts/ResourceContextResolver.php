<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Contracts;

use Ak279642\LaravelInfrastructure\Authorization\ResourceContext;
use Illuminate\Http\Request;

interface ResourceContextResolver
{
    /** Resolve a named route resource from authoritative local records. Return null if unavailable or unknown. */
    public function resolve(Request $request, string $domain, string $resourceType): ?ResourceContext;
}
