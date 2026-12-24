<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Integration\Multitenant;

use GouveaTech\Multitenant\TenantScope;
use GouveaTech\Notifications\Contract\TenantGuardInterface;
use GouveaTech\Notifications\Exception\TenantMismatchException;
use GouveaTech\Notifications\TenantRef;

/**
 * Refuses to send, queue, deliver or open an inbox for a tenant other than the one of the active
 * gouveatech/multitenant scope (TenantScope is Fiber-aware, so concurrent Fibers are checked independently).
 * A tenant notification outside any scope is refused, and so is a tenant-free notification inside a tenant
 * scope, the same rule gouveatech/queues applies to jobs.
 */
final class ScopeTenantGuard implements TenantGuardInterface
{
    public function __construct(private readonly TenantScope $scope)
    {
    }

    public function assertTenant(?TenantRef $tenant): void
    {
        if (!TenantRef::same($tenant, TenantRefs::fromScope($this->scope))) {
            throw new TenantMismatchException('The notification tenant is not the tenant of the current scope.');
        }
    }
}
