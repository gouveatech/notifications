<?php

declare(strict_types=1);

namespace GouveaTech\Notifications;

use GouveaTech\Notifications\Exception\ConfigurationException;
use GouveaTech\Notifications\Exception\InvalidNotificationException;
use GouveaTech\Notifications\Exception\TenantMismatchException;
use GouveaTech\Notifications\Observer\NotificationCreated;

/**
 * Sends a notification now, in this process: for each recipient, route the requested channels (preferences,
 * routes, registered channels) and deliver each one through the NotificationDeliverer. Returns one result per
 * recipient and channel; a failure on one channel or recipient never removes the results already collected.
 *
 * Before any delivery the whole call is validated: the tenant guard (when configured), every recipient's tenant
 * against the notification's, duplicate recipient ids and the recipient limit (100 by default, at most 1,000).
 * This is a notification dispatcher, not a bulk mailer: send campaigns through a dedicated tool.
 */
final class NotificationDispatcher
{
    public const MAX_RECIPIENTS_LIMIT = 1_000;

    public function __construct(private readonly NotificationDeliverer $deliverer, private readonly int $maxRecipients = 100)
    {
        if ($maxRecipients < 1 || $maxRecipients > self::MAX_RECIPIENTS_LIMIT) {
            throw new ConfigurationException(sprintf('The recipient limit must be between 1 and %d.', self::MAX_RECIPIENTS_LIMIT));
        }
    }

    /** @param iterable<NotificationRecipient> $recipients */
    public function send(Notification $notification, iterable $recipients): NotificationReport
    {
        $list = self::recipients($notification, $recipients, $this->maxRecipients);
        $this->deliverer->guard($notification);
        $this->deliverer->observers()->dispatch(new NotificationCreated($notification->id, $notification->tenant, $notification->type,
            $this->deliverer->clock()->now(), $notification->category, count($list), false));

        $results = [];
        foreach ($list as $recipient) {
            $preferences = $this->deliverer->preferencesFor($notification, $recipient);
            foreach ($this->deliverer->route($notification, $recipient, $preferences) as $decision) {
                $results[] = $decision->isDelivered() && $decision->route !== null
                    ? $this->deliverer->deliver($notification, $recipient, $decision->channel, $decision->route, $preferences)
                    : $this->deliverer->skip($notification, $recipient, $decision);
            }
        }

        return new NotificationReport($notification->id, $results);
    }

    /**
     * Validates a recipient list before anything is sent or queued.
     *
     * @param iterable<NotificationRecipient> $recipients
     * @return list<NotificationRecipient>
     */
    public static function recipients(Notification $notification, iterable $recipients, int $max): array
    {
        $list = [];
        $seen = [];
        foreach ($recipients as $recipient) {
            if (count($list) >= $max) {
                throw new InvalidNotificationException(sprintf('A notification can have at most %d recipients per call.', $max));
            }
            if (!TenantRef::same($notification->tenant, $recipient->tenant)) {
                throw new TenantMismatchException('A recipient does not belong to the tenant of the notification.');
            }
            if (isset($seen[$recipient->id])) {
                throw new InvalidNotificationException('The same recipient appears twice.');
            }
            $seen[$recipient->id] = true;
            $list[] = $recipient;
        }
        if ($list === []) {
            throw new InvalidNotificationException('A notification needs at least one recipient.');
        }

        return $list;
    }
}
