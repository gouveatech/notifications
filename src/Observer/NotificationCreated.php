<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Observer;

use DateTimeImmutable;
use GouveaTech\Notifications\TenantRef;

/** A notification was handed to the dispatcher (sent now or queued) for $recipients recipients. */
final class NotificationCreated extends NotificationEvent
{
    public function __construct(string $notificationId, ?TenantRef $tenant, string $type, DateTimeImmutable $occurredAt,
        public readonly string $category, public readonly int $recipients, public readonly bool $queued)
    {
        parent::__construct($notificationId, $tenant, $type, $occurredAt);
    }

    public function name(): string
    {
        return 'notification.created';
    }

    public function context(): array
    {
        return parent::context() + ['category' => $this->category, 'recipients' => $this->recipients, 'queued' => $this->queued];
    }
}
