<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Observer;

use GouveaTech\Notifications\DeliveryStatus;

/**
 * A delivery failed or its outcome is uncertain. isUncertain() tells them apart: a failed delivery was certainly
 * not accepted; an uncertain one may have been, and is never retried automatically.
 */
final class NotificationFailed extends DeliveryEvent
{
    public function name(): string
    {
        return 'notification.failed';
    }

    public function isUncertain(): bool
    {
        return $this->result->status === DeliveryStatus::UNCERTAIN;
    }
}
