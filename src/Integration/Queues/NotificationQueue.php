<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Integration\Queues;

use GouveaTech\Notifications\Exception\ConfigurationException;
use GouveaTech\Notifications\Contract\NotificationEnvelopeAuthenticatorInterface;
use GouveaTech\Notifications\NotificationDeliverer;
use GouveaTech\Notifications\NotificationDispatcher;
use GouveaTech\Notifications\Notification;
use GouveaTech\Notifications\NotificationRecipient;
use GouveaTech\Notifications\Observer\NotificationCreated;
use GouveaTech\Notifications\Observer\NotificationDispatched;
use GouveaTech\Queues\Contract\QueueInterface;
use GouveaTech\Queues\Message;
use GouveaTech\Queues\TenantIdentity;

/**
 * Queues a notification for asynchronous delivery on gouveatech/queues: one queue message per recipient and
 * channel, so each channel is retried and dead-lettered on its own and a failing webhook never delays or repeats
 * the email of the same notification.
 *
 * Routing (registered channel, route, preferences) happens now, and the handler checks preferences again at
 * delivery time. Each message carries the notification's tenant as the queue tenant (validated by the queue's
 * tenant middleware in the worker), the notification priority and the delivery id as its idempotency key, so
 * queueing the same notification twice does not create a second message on drivers that deduplicate.
 *
 * Delivery is at least once: see DeliverNotificationHandler for how the ledger keeps redeliveries from sending twice.
 */
final class NotificationQueue
{
    public const DEFAULT_HANDLER = 'notifications.deliver';

    public function __construct(
        private readonly QueueInterface $queue,
        private readonly NotificationDeliverer $deliverer,
        private readonly NotificationEnvelopeAuthenticatorInterface $authenticator,
        private readonly string $queueName = 'notifications',
        private readonly string $handler = self::DEFAULT_HANDLER,
        private readonly int $maxRecipients = 100,
    ) {
        if ($maxRecipients < 1 || $maxRecipients > NotificationDispatcher::MAX_RECIPIENTS_LIMIT) {
            throw new ConfigurationException('The recipient limit must be between 1 and 1000.');
        }
        if (preg_match('/\A[a-z][a-z0-9_.:-]{0,127}\z/D', $handler) !== 1 || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,62}\z/D', $queueName) !== 1) {
            throw new ConfigurationException('The queue name or handler name is invalid.');
        }
    }

    /** @param iterable<NotificationRecipient> $recipients */
    public function queue(Notification $notification, iterable $recipients): QueueReport
    {
        $list = NotificationDispatcher::recipients($notification, $recipients, $this->maxRecipients);
        $this->deliverer->guard($notification);
        $this->deliverer->observers()->dispatch(new NotificationCreated($notification->id, $notification->tenant, $notification->type,
            $this->deliverer->clock()->now(), $notification->category, count($list), true));
        $tenant = $notification->tenant === null ? null : new TenantIdentity($notification->tenant->type, $notification->tenant->value);

        $queued = [];
        $skipped = [];
        foreach ($list as $recipient) {
            $preferences = $this->deliverer->preferencesFor($notification, $recipient);
            foreach ($this->deliverer->route($notification, $recipient, $preferences) as $decision) {
                if (!$decision->isDelivered()) {
                    $skipped[] = $this->deliverer->skip($notification, $recipient, $decision);
                    continue;
                }
                $envelope = new NotificationEnvelope($notification, $recipient, $decision->channel);
                $deliveryId = $envelope->deliveryId();
                $receipt = $this->queue->dispatch(new Message($this->handler, $envelope->toArray($this->authenticator), $this->queueName,
                    $notification->priority->queuePriority(), null, ['delivery_id' => $deliveryId, 'channel' => $decision->channel],
                    $tenant, 'gtn-' . $deliveryId));
                $queued[] = new QueuedDelivery($deliveryId, $recipient->id, $decision->channel, $receipt->messageId, $receipt->duplicate);
                $this->deliverer->observers()->dispatch(new NotificationDispatched($notification->id, $notification->tenant, $notification->type,
                    $this->deliverer->clock()->now(), $deliveryId, $recipient->id, $decision->channel, true, $receipt->messageId));
            }
        }

        return new QueueReport($notification->id, $queued, $skipped);
    }
}
