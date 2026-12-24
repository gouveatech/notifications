<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Integration\Logging;

use GouveaTech\Notifications\Contract\NotificationObserverInterface;
use GouveaTech\Notifications\Observer\NotificationEvent;
use GouveaTech\Notifications\Observer\NotificationFailed;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * Logs notification events on a PSR-3 logger (gouveatech/logging or any other) with the event's context only:
 * ids, names, statuses and reason codes. No subject, body, data, address, URL, secret or token is ever logged.
 * Failures log at warning, uncertain outcomes at error (they need a human decision), the rest at info.
 */
final class LoggerObserver implements NotificationObserverInterface
{
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public function onNotificationEvent(NotificationEvent $event): void
    {
        $level = LogLevel::INFO;
        if ($event instanceof NotificationFailed) {
            $level = $event->isUncertain() ? LogLevel::ERROR : LogLevel::WARNING;
        }
        $this->logger->log($level, $event->name(), $event->context());
    }
}
