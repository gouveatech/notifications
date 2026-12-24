<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Contract;

use GouveaTech\Notifications\TenantRef;

/**
 * Checks that the tenant of a notification or inbox is the tenant the current execution is allowed to act for.
 * Integration\Multitenant\ScopeTenantGuard compares it with the active gouveatech/multitenant scope.
 * Throw TenantMismatchException to refuse.
 */
interface TenantGuardInterface
{
    public function assertTenant(?TenantRef $tenant): void;
}
