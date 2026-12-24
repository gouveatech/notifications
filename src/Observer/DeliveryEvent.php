<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Observer;

use DateTimeImmutable;
use GouveaTech\Notifications\NotificationResult;
use GouveaTech\Notifications\TenantRef;

/** Base of the events about one delivery (one recipient on one channel). */
abstract class DeliveryEvent extends NotificationEvent
{
    public function __construct(string $notificationId, ?TenantRef $tenant, string $type, DateTimeImmutable $occurredAt, public readonly NotificationResult $result)
    {
        parent::__construct($notificationId, $tenant, $type, $occurredAt);
    }

    public function context(): array
    {
        return parent::context() + [
            'delivery_id' => $this->result->deliveryId,
            'recipient_id' => $this->result->recipientId,
            'channel' => $this->result->channel,
            'status' => $this->result->status->value,
            'reason' => $this->result->reason,
            'retryable' => $this->result->retryable,
        ];
    }
}
