<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Inbox;

/**
 * Decides whether an actor may read, change or delete notifications of an inbox. Called for every inbox
 * operation. Implement it to allow delegated access (support staff, administrators), checking your own roles.
 */
interface InboxAccessPolicyInterface
{
    public function allows(InboxActor $actor, InboxOwner $owner, InboxAction $action): bool;
}
