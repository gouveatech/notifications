<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Inbox;

use GouveaTech\Notifications\TenantRef;

/** The default: an actor may only use their own inbox, in their own tenant. */
final class OwnerOnlyPolicy implements InboxAccessPolicyInterface
{
    public function allows(InboxActor $actor, InboxOwner $owner, InboxAction $action): bool
    {
        return TenantRef::same($actor->tenant, $owner->tenant) && $actor->subjectId === $owner->recipientId;
    }
}
