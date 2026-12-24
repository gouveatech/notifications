<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Integration\Multitenant;

use GouveaTech\Multitenant\TenantContext;
use GouveaTech\Multitenant\TenantId;
use GouveaTech\Multitenant\TenantIdType;
use GouveaTech\Multitenant\TenantScope;
use GouveaTech\Notifications\TenantRef;

/** Builds TenantRef values from gouveatech/multitenant, the tenant your resolver already validated. */
final class TenantRefs
{
    private function __construct()
    {
    }

    public static function fromId(TenantId $id): TenantRef
    {
        return $id->type() === TenantIdType::INTEGER ? TenantRef::integer($id->value()) : TenantRef::text($id->value());
    }

    public static function fromContext(TenantContext $context): TenantRef
    {
        return self::fromId($context->tenantId());
    }

    /** The tenant of the active scope, or null outside any tenant scope. */
    public static function fromScope(TenantScope $scope): ?TenantRef
    {
        $current = $scope->current();

        return $current === null ? null : self::fromContext($current);
    }
}
