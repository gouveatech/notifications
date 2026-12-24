<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Integration\Queues;

use GouveaTech\Notifications\Exception\NotificationException;

/**
 * Another process is delivering the same delivery right now; the queue tries again later.
 * The queue stores only this class name as the failure type; the message is the reason code, never content.
 */
final class DeliveryDeferredException extends \RuntimeException implements NotificationException
{
    public function __construct(public readonly string $reason, public readonly string $deliveryId)
    {
        parent::__construct('Notification delivery ' . $reason . '.');
    }
}
