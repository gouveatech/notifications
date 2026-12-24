<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Observer;

/** No attempt was made for a delivery; the result's reason says why. */
final class NotificationSkipped extends DeliveryEvent
{
    public function name(): string
    {
        return 'notification.skipped';
    }
}
