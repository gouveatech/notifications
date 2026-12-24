<?php

declare(strict_types=1);

namespace GouveaTech\Notifications;

/**
 * Every delivery result of one send() call, in processing order. A failure on one channel never removes the
 * results of the channels processed before it.
 */
final class NotificationReport
{
    /** @param list<NotificationResult> $results */
    public function __construct(public readonly string $notificationId, public readonly array $results)
    {
    }

    /** @return list<NotificationResult> */
    public function withStatus(DeliveryStatus $status): array
    {
        return array_values(array_filter($this->results, static fn (NotificationResult $result): bool => $result->status === $status));
    }

    /** @return list<NotificationResult> */
    public function forChannel(string $channel): array
    {
        return array_values(array_filter($this->results, static fn (NotificationResult $result): bool => $result->channel === $channel));
    }

    /** @return list<NotificationResult> */
    public function forRecipient(string $recipientId): array
    {
        return array_values(array_filter($this->results, static fn (NotificationResult $result): bool => $result->recipientId === $recipientId));
    }

    public function count(DeliveryStatus $status): int
    {
        return count($this->withStatus($status));
    }

    /** True when nothing failed and nothing is uncertain (skipped deliveries are not failures). */
    public function isSuccessful(): bool
    {
        return $this->count(DeliveryStatus::FAILED) === 0 && $this->count(DeliveryStatus::UNCERTAIN) === 0;
    }

    public function hasPartialFailure(): bool
    {
        return !$this->isSuccessful() && $this->count(DeliveryStatus::ACCEPTED) > 0;
    }
}
