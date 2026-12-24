<?php

declare(strict_types=1);

namespace GouveaTech\Notifications;

/**
 * The result of one delivery: one notification to one recipient on one channel. The delivery id is deterministic
 * (DeliveryId::for()), so a retry of the same delivery has the same id and receivers can deduplicate on it.
 */
final class NotificationResult
{
    public function __construct(
        public readonly string $notificationId,
        public readonly string $deliveryId,
        public readonly string $recipientId,
        public readonly string $channel,
        public readonly DeliveryStatus $status,
        public readonly string $reason,
        public readonly bool $retryable = false,
        public readonly ?string $reference = null,
    ) {
    }

    public static function fromOutcome(string $notificationId, string $deliveryId, string $recipientId, string $channel, ChannelOutcome $outcome): self
    {
        return new self($notificationId, $deliveryId, $recipientId, $channel, $outcome->status, $outcome->reason, $outcome->retryable, $outcome->reference);
    }

    public static function skipped(string $notificationId, string $deliveryId, string $recipientId, string $channel, string $reason, bool $retryable = false): self
    {
        return new self($notificationId, $deliveryId, $recipientId, $channel, DeliveryStatus::SKIPPED, $reason, $retryable);
    }

    public function isAccepted(): bool
    {
        return $this->status === DeliveryStatus::ACCEPTED;
    }
}
