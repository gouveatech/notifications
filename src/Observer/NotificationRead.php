<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Observer;

/** An in-app notification was marked as read in the inbox. Only in-app reads are known; email reads are not. */
final class NotificationRead extends InboxEvent
{
    public function name(): string
    {
        return 'notification.read';
    }
}
