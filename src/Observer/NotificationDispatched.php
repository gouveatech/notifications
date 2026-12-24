<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Observer;

use DateTimeImmutable;
use GouveaTech\Notifications\TenantRef;

/**
 * A delivery is about to be attempted on its channel ($queued false), or was put on the queue ($queued true, with
 * the queue message id). Dispatched is not delivered: see NotificationDelivered.
 */
final class NotificationDispatched extends NotificationEvent
{
    public function __construct(string $notificationId, ?TenantRef $tenant, string $type, DateTimeImmutable $occurredAt,
        public readonly string $deliveryId, public readonly string $recipientId, public readonly string $channel,
        public readonly bool $queued, public readonly ?string $messageId = null, public readonly int $attempt = 1)
    {
        parent::__construct($notificationId, $tenant, $type, $occurredAt);
    }

    public function name(): string
    {
        return 'notification.dispatched';
    }

    public function context(): array
    {
        return parent::context() + ['delivery_id' => $this->deliveryId, 'recipient_id' => $this->recipientId, 'channel' => $this->channel,
            'queued' => $this->queued, 'message_id' => $this->messageId, 'attempt' => $this->attempt];
    }
}
