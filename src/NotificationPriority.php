<?php

declare(strict_types=1);

namespace GouveaTech\Notifications;

/** Informative priority: stored with in-app notifications and mapped to the queue priority of queued deliveries. */
enum NotificationPriority: string
{
    case LOW = 'low';
    case NORMAL = 'normal';
    case HIGH = 'high';
    case URGENT = 'urgent';

    /** Queue priority from 0 (lowest) to 9 (highest), as gouveatech/queues expects. */
    public function queuePriority(): int
    {
        return match ($this) {
            self::LOW => 0,
            self::NORMAL => 3,
            self::HIGH => 6,
            self::URGENT => 9,
        };
    }
}
