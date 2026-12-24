<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Integration\Core;

use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Config\ConfigRepository;
use GouveaTech\Core\Container\Container;
use GouveaTech\Core\Provider\ServiceProvider;
use GouveaTech\Notifications\Exception\ConfigurationException;
use GouveaTech\Notifications\Inbox\Inbox;
use GouveaTech\Notifications\Integration\Queues\DeliverNotificationHandler;
use GouveaTech\Notifications\Integration\Queues\NotificationQueue;
use GouveaTech\Notifications\NotificationDeliverer;
use GouveaTech\Notifications\NotificationDispatcher;

/**
 * Registers already built notification services in a gouveatech/core container: the deliverer and dispatcher,
 * and optionally the inbox, the notification queue and the queue handler (bind the handler's class name in the
 * gouveatech/queues HandlerRegistry under NotificationQueue::DEFAULT_HANDLER). The provider builds nothing from
 * configuration files, so channels, secrets and endpoints stay in the application's own composition code.
 */
final class NotificationsServiceProvider implements ServiceProvider
{
    public function __construct(
        private readonly NotificationDeliverer $deliverer,
        private readonly ?NotificationDispatcher $dispatcher = null,
        private readonly ?Inbox $inbox = null,
        private readonly ?NotificationQueue $queue = null,
        private readonly ?DeliverNotificationHandler $handler = null,
    ) {
    }

    public function id(): string
    {
        return 'gouveatech.notifications';
    }

    public function dependencies(): array
    {
        return [];
    }

    public function register(Container $container, ConfigRepository $configuration): void
    {
        $services = [
            NotificationDeliverer::class => $this->deliverer,
            NotificationDispatcher::class => $this->dispatcher ?? new NotificationDispatcher($this->deliverer),
            Inbox::class => $this->inbox,
            NotificationQueue::class => $this->queue,
            DeliverNotificationHandler::class => $this->handler,
        ];
        foreach ($services as $id => $service) {
            if ($service !== null && $container->has($id)) {
                throw new ConfigurationException('The Core container already has a registration for a notification service.');
            }
        }
        foreach ($services as $id => $service) {
            if ($service !== null) {
                $container->instance($id, $service);
            }
        }
    }

    public function boot(Application $application): void
    {
    }

    public function shutdown(Application $application): void
    {
    }
}
