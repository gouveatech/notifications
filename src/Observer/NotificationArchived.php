<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Observer;

/** An in-app notification was archived. */
final class NotificationArchived extends InboxEvent
{
    public function name(): string
    {
        return 'notification.archived';
    }
}
