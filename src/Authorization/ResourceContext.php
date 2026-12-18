<?php

declare(strict_types=1);

namespace Ak279642\LaravelInfrastructure\Authorization;

/** Resource attributes must come from server-side records, not request parameters alone. */
final readonly class ResourceContext
{
    /** @param list<string> $teamIds */
    public function __construct(
        public string $domain,
        public string $resourceType,
        public string $resourceId,
        public ?string $ownerStaffId = null,
        public array $teamIds = [],
        public ?string $storeId = null,
        public ?string $cityId = null,
    ) {}
}
