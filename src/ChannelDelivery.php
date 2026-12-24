<?php

declare(strict_types=1);

namespace GouveaTech\Notifications;

/**
 * Everything a channel needs for one send: the notification, the recipient, the route for this channel, the
 * rendered message, the locale it was rendered in, the deterministic delivery id and the attempt number
 * (1 for the first try, higher for queued retries).
 */
final class ChannelDelivery
{
    public function __construct(
        public readonly Notification $notification,
        public readonly NotificationRecipient $recipient,
        public readonly string $channel,
        public readonly string $route,
        public readonly NotificationMessage $message,
        public readonly string $locale,
        public readonly string $deliveryId,
        public readonly int $attempt = 1,
    ) {
    }
}
