<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Contract;

use GouveaTech\Notifications\Preferences\RecipientPreferences;
use GouveaTech\Notifications\TenantRef;

/**
 * Read side of the preferences: every rule and the preferred locale of one recipient in one tenant, read in one
 * call. Implementations must key everything by tenant and recipient so one tenant's preferences never apply to
 * another tenant.
 */
interface NotificationPreferencesInterface
{
    public function forRecipient(?TenantRef $tenant, string $recipientId): RecipientPreferences;
}
