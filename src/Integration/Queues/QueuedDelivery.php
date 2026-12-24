<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Integration\Queues;

/** One delivery put on the queue. $duplicate: the queue already held this delivery (same idempotency key). */
final class QueuedDelivery
{
    public function __construct(
        public readonly string $deliveryId,
        public readonly string $recipientId,
        public readonly string $channel,
        public readonly string $messageId,
        public readonly bool $duplicate,
    ) {
    }
}
