<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Support;

use GouveaTech\Notifications\Contract\NotificationObserverInterface;
use GouveaTech\Notifications\Observer\NotificationEvent;

final class RecordingObserver implements NotificationObserverInterface
{
    /** @var list<NotificationEvent> */
    public array $events = [];

    public function __construct(private readonly bool $throw = false)
    {
    }

    public function onNotificationEvent(NotificationEvent $event): void
    {
        $this->events[] = $event;
        if ($this->throw) {
            throw new \RuntimeException('observer failure with private content ana@example.org');
        }
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_map(static fn (NotificationEvent $event): string => $event->name(), $this->events);
    }
}
