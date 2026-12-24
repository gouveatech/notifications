<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Integration\Queues;

use GouveaTech\Notifications\NotificationResult;

/** What queue() did: the deliveries it queued and the channels it skipped while routing. */
final class QueueReport
{
    /**
     * @param list<QueuedDelivery>     $queued
     * @param list<NotificationResult> $skipped
     */
    public function __construct(public readonly string $notificationId, public readonly array $queued, public readonly array $skipped)
    {
    }
}
