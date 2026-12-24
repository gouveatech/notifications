<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Inbox;

use GouveaTech\Notifications\TenantRef;
use GouveaTech\Notifications\Validation\Text;

/**
 * Who is asking: the authenticated principal, built by the application from its own session or token after
 * authentication and tenant resolution. Never build it from request parameters such as a "user_id" field.
 */
final class InboxActor
{
    public function __construct(public readonly ?TenantRef $tenant, public readonly string $subjectId)
    {
        Text::identifier($subjectId, 'Actor id');
    }

    /** The actor's own inbox, when actor ids and recipient ids are the same identifiers. */
    public function ownInbox(): InboxOwner
    {
        return new InboxOwner($this->tenant, $this->subjectId);
    }
}
