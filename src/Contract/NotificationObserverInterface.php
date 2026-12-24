<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Contract;

use GouveaTech\Notifications\Observer\NotificationEvent;

/**
 * Receives structured notification events. Observers run after the fact and cannot change a delivery: an observer
 * that throws is isolated and the delivery result stays as it was.
 */
interface NotificationObserverInterface
{
    public function onNotificationEvent(NotificationEvent $event): void;
}
