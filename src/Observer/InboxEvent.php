<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Observer;

use DateTimeImmutable;
use GouveaTech\Notifications\Inbox\InboxOwner;

/** Base of the inbox events. */
abstract class InboxEvent extends NotificationEvent
{
    public function __construct(string $notificationId, string $type, DateTimeImmutable $occurredAt, public readonly InboxOwner $owner,
        public readonly string $inboxId, public readonly string $actorId)
    {
        parent::__construct($notificationId, $owner->tenant, $type, $occurredAt);
    }

    public function context(): array
    {
        return parent::context() + ['inbox_id' => $this->inboxId, 'recipient_id' => $this->owner->recipientId, 'actor_id' => $this->actorId];
    }
}
