<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Contract;

use GouveaTech\Notifications\TenantRef;

/**
 * Write side of the preferences. A rule enables or disables a (category, channel) pair for a recipient; "*" stands
 * for every category or every channel. Use $recipientId "*" for the tenant-wide default rules. Writes are upserts.
 */
interface PreferenceStoreInterface extends NotificationPreferencesInterface
{
    public function set(?TenantRef $tenant, string $recipientId, string $category, string $channel, bool $enabled): void;

    public function remove(?TenantRef $tenant, string $recipientId, string $category, string $channel): void;

    public function setLocale(?TenantRef $tenant, string $recipientId, ?string $locale): void;
}
