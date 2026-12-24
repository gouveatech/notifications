<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Observer;

/**
 * The channel's transport accepted the delivery (SMTP server accepted the message, webhook receiver answered 2xx,
 * inbox row stored). It is not proof the recipient received or read it.
 */
final class NotificationDelivered extends DeliveryEvent
{
    public function name(): string
    {
        return 'notification.delivered';
    }
}
