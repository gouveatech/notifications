<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Integration\Events;

use GouveaTech\Notifications\Contract\NotificationObserverInterface;
use GouveaTech\Notifications\Observer\NotificationEvent;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Publishes every notification event on a PSR-14 dispatcher (gouveatech/events or any other). Listeners receive the
 * event objects themselves (NotificationDelivered, NotificationFailed...). A listener that throws is isolated by
 * the ObserverDispatcher and never changes a delivery.
 */
final class EventDispatcherObserver implements NotificationObserverInterface
{
    public function __construct(private readonly EventDispatcherInterface $dispatcher)
    {
    }

    public function onNotificationEvent(NotificationEvent $event): void
    {
        $this->dispatcher->dispatch($event);
    }
}
