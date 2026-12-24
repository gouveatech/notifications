<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Integration\Queues;

use GouveaTech\Notifications\Exception\NotificationException;
use GouveaTech\Queues\Exception\NonRetryableJobExceptionInterface;

/**
 * A queued delivery may or may not have been accepted; it goes to the dead-letter queue for a human decision instead of being retried, because a retry may duplicate it.
 * The queue stores only this class name as the failure type; the message is the reason code, never content.
 */
final class UncertainDeliveryException extends \RuntimeException implements NotificationException, NonRetryableJobExceptionInterface
{
    public function __construct(public readonly string $reason, public readonly string $deliveryId)
    {
        parent::__construct('Notification delivery ' . $reason . '.');
    }
}
