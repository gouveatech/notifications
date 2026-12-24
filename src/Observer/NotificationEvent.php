<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Observer;

use DateTimeImmutable;
use GouveaTech\Notifications\TenantRef;

/**
 * Base of every notification event. Events carry identifiers, names, statuses and reason codes only: never the
 * rendered content, notification data, email addresses, URLs, secrets or ledger tokens, so they are safe to log.
 */
abstract class NotificationEvent
{
    public function __construct(
        public readonly string $notificationId,
        public readonly ?TenantRef $tenant,
        public readonly string $type,
        public readonly DateTimeImmutable $occurredAt,
    ) {
    }

    /** A stable event name such as "notification.delivered". */
    abstract public function name(): string;

    /** @return array<string, string|int|bool|null> */
    public function context(): array
    {
        return ['notification_id' => $this->notificationId, 'tenant' => TenantRef::key($this->tenant), 'type' => $this->type];
    }
}
