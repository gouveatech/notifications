<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Inbox;

use DateTimeImmutable;
use GouveaTech\Notifications\NotificationPriority;

/**
 * A stored in-app notification. Its id is the delivery id, so storing the same delivery twice keeps one row.
 * Title and body are plain text: render them with HTML escaping (gouveatech/ui escapes by default). The action
 * URL was validated by the template's ActionLinkPolicy before it was stored.
 */
final class InAppNotification
{
    /** @param array<string, mixed> $data */
    public function __construct(
        public readonly string $id,
        public readonly InboxOwner $owner,
        public readonly string $notificationId,
        public readonly string $type,
        public readonly string $category,
        public readonly NotificationPriority $priority,
        public readonly string $title,
        public readonly string $body,
        public readonly ?string $actionUrl,
        public readonly array $data,
        public readonly DateTimeImmutable $createdAt,
        public readonly ?DateTimeImmutable $readAt = null,
        public readonly ?DateTimeImmutable $archivedAt = null,
        public readonly ?DateTimeImmutable $expiresAt = null,
    ) {
    }

    public function isRead(): bool
    {
        return $this->readAt !== null;
    }

    public function isArchived(): bool
    {
        return $this->archivedAt !== null;
    }
}
