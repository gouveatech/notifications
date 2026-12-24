<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Channel\InApp;

use GouveaTech\Notifications\ChannelDelivery;
use GouveaTech\Notifications\ChannelOutcome;
use GouveaTech\Notifications\Clock\SystemClock;
use GouveaTech\Notifications\Contract\ClockInterface;
use GouveaTech\Notifications\Contract\InAppStoreInterface;
use GouveaTech\Notifications\Contract\NotificationChannelInterface;
use GouveaTech\Notifications\Exception\InvalidNotificationException;
use GouveaTech\Notifications\Exception\StoreException;
use GouveaTech\Notifications\Inbox\InAppNotification;
use GouveaTech\Notifications\Inbox\InboxOwner;

/**
 * The "in_app" channel: stores the notification in the recipient's inbox. The row id is the delivery id, so a
 * retry or redelivery of the same delivery finds the row and reports it accepted without a second row. A store
 * error is a retryable failure: the insert either happened or not, and a retry is idempotent either way.
 *
 * Title and body are the message's subject and plain text (no HTML is stored). $ttlSeconds sets the expiry used
 * by the retention purge; null keeps notifications until they are deleted or purged as archived.
 */
final class InAppChannel implements NotificationChannelInterface
{
    public const NAME = 'in_app';

    private readonly ClockInterface $clock;

    public function __construct(private readonly InAppStoreInterface $store, private readonly ?int $ttlSeconds = null, ?ClockInterface $clock = null)
    {
        if ($ttlSeconds !== null && ($ttlSeconds < 60 || $ttlSeconds > 315_360_000)) {
            throw new InvalidNotificationException('In-app retention must be between one minute and ten years.');
        }
        $this->clock = $clock ?? new SystemClock();
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function send(ChannelDelivery $delivery): ChannelOutcome
    {
        $notification = $delivery->notification;
        $now = $this->clock->now();
        try {
            $stored = $this->store->add(new InAppNotification(
                $delivery->deliveryId,
                new InboxOwner($notification->tenant, $delivery->route),
                $notification->id,
                $notification->type,
                $notification->category,
                $notification->priority,
                $delivery->message->subject,
                $delivery->message->text,
                $delivery->message->actionUrl,
                $delivery->message->data,
                $notification->createdAt,
                null,
                null,
                $this->ttlSeconds === null ? null : $now->add(new \DateInterval('PT' . $this->ttlSeconds . 'S')),
            ));
        } catch (StoreException) {
            return ChannelOutcome::failed('store_unavailable', true);
        }

        return ChannelOutcome::accepted($stored ? 'stored' : 'already_stored');
    }
}
