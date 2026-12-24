<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Integration\Queues;

use GouveaTech\Notifications\Exception\NotificationException;

/**
 * A queued delivery failed in a way a later attempt may fix; the queue retries it with backoff and dead-letters it after the last attempt.
 * The queue stores only this class name as the failure type; the message is the reason code, never content.
 */
final class RetryableDeliveryException extends \RuntimeException implements NotificationException
{
    public function __construct(public readonly string $reason, public readonly string $deliveryId)
    {
        parent::__construct('Notification delivery ' . $reason . '.');
    }
}
