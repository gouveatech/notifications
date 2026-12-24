<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Observer;

use GouveaTech\Notifications\Contract\NotificationObserverInterface;

/**
 * Calls every observer for every event and isolates their failures: an observer that throws does not stop the
 * other observers and never changes a delivery. The optional $onFailure callback receives the observer's class
 * and the exception class (never the exception message, which an observer could have filled with content).
 */
final class ObserverDispatcher
{
    /** @var list<NotificationObserverInterface> */
    private readonly array $observers;

    private int $failures = 0;

    /**
     * @param iterable<NotificationObserverInterface>                        $observers
     * @param (\Closure(class-string, class-string<\Throwable>): void)|null $onFailure
     */
    public function __construct(iterable $observers = [], private readonly ?\Closure $onFailure = null)
    {
        $list = [];
        foreach ($observers as $observer) {
            $list[] = $observer;
        }
        $this->observers = $list;
    }

    public function dispatch(NotificationEvent $event): void
    {
        foreach ($this->observers as $observer) {
            try {
                $observer->onNotificationEvent($event);
            } catch (\Throwable $e) {
                ++$this->failures;
                if ($this->onFailure !== null) {
                    try {
                        ($this->onFailure)($observer::class, $e::class);
                    } catch (\Throwable) {
                        // the failure callback is isolated too
                    }
                }
            }
        }
    }

    /** How many observer calls failed since this dispatcher was built. */
    public function failures(): int
    {
        return $this->failures;
    }
}
