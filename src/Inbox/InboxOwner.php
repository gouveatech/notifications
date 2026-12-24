<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Inbox;

use GouveaTech\Notifications\TenantRef;
use GouveaTech\Notifications\Validation\Text;

/**
 * Whose inbox: a recipient in a tenant. Every inbox query and change is keyed by both, so an id that belongs to
 * another recipient or tenant simply does not exist for this owner.
 */
final class InboxOwner
{
    public function __construct(public readonly ?TenantRef $tenant, public readonly string $recipientId)
    {
        Text::identifier($recipientId, 'Recipient id');
    }

    public function equals(self $other): bool
    {
        return TenantRef::same($this->tenant, $other->tenant) && $this->recipientId === $other->recipientId;
    }
}
