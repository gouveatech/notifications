<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Integration\Queues;

use GouveaTech\Notifications\Exception\NotificationException;
use GouveaTech\Queues\Exception\NonRetryableJobExceptionInterface;

/**
 * A queued delivery failed permanently (refused, invalid, misconfigured or for another tenant); it goes to the dead-letter queue without retries.
 * The queue stores only this class name as the failure type; the message is the reason code, never content.
 */
final class PermanentDeliveryException extends \RuntimeException implements NotificationException, NonRetryableJobExceptionInterface
{
    public function __construct(public readonly string $reason, public readonly string $deliveryId)
    {
        parent::__construct('Notification delivery ' . $reason . '.');
    }
}
