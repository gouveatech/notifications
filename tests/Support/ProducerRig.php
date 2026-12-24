<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Support;

use GouveaTech\Multitenant\TenantScope;
use GouveaTech\Notifications\Integration\Queues\NotificationQueue;
use GouveaTech\Notifications\Integration\Queues\QueueReport;
use GouveaTech\Notifications\Notification;
use GouveaTech\Notifications\NotificationRecipient;
use GouveaTech\Queues\Contract\QueueDriverInterface;

/** The application side of the process proofs: queues notifications inside the tenant's scope, as a request would. */
final class ProducerRig
{
    public function __construct(public readonly NotificationQueue $queue, public readonly TenantScope $scope, public readonly QueueDriverInterface $driver)
    {
    }

    /** @param iterable<NotificationRecipient> $recipients */
    public function enqueue(Notification $notification, iterable $recipients): QueueReport
    {
        if ($notification->tenant === null) {
            return $this->queue->queue($notification, $recipients);
        }

        return $this->scope->run(ProcessRig::context($notification->tenant), fn (): QueueReport => $this->queue->queue($notification, $recipients));
    }
}
