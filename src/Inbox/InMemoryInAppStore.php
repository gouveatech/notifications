<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Inbox;

use DateTimeImmutable;
use GouveaTech\Notifications\Contract\InAppStoreInterface;
use GouveaTech\Notifications\Notification;
use GouveaTech\Notifications\TenantRef;

/**
 * In-app notifications kept in this PHP process only: for tests, demos and previews. Nothing survives the process
 * and nothing is shared between processes. Same scoping and semantics as PdoInAppStore.
 */
final class InMemoryInAppStore implements InAppStoreInterface
{
    /** @var array<string, InAppNotification> */
    private array $items = [];

    public function add(InAppNotification $notification): bool
    {
        if (isset($this->items[$notification->id])) {
            return false;
        }
        $this->items[$notification->id] = $notification;

        return true;
    }

    public function find(InboxOwner $owner, string $id, DateTimeImmutable $now): ?InAppNotification
    {
        $item = $this->items[$id] ?? null;

        return $item !== null && $this->visible($item, $owner, $now) ? $item : null;
    }

    public function page(InboxOwner $owner, InboxQuery $query, DateTimeImmutable $now): InboxPage
    {
        $after = $query->cursor === null ? null : InboxCursor::decode($query->cursor);
        $matches = array_filter($this->items, function (InAppNotification $item) use ($owner, $query, $now, $after): bool {
            if (!$this->visible($item, $owner, $now) || ($query->category !== null && $item->category !== $query->category)) {
                return false;
            }
            $passes = match ($query->filter) {
                InboxFilter::ACTIVE => !$item->isArchived(),
                InboxFilter::UNREAD => !$item->isArchived() && !$item->isRead(),
                InboxFilter::ARCHIVED => $item->isArchived(),
            };
            if (!$passes || $after === null) {
                return $passes;
            }
            $created = Notification::milliseconds($item->createdAt);

            return $created < $after[0] || ($created === $after[0] && strcmp($item->id, $after[1]) < 0);
        });
        usort($matches, static fn (InAppNotification $a, InAppNotification $b): int => [Notification::milliseconds($b->createdAt), $b->id] <=> [Notification::milliseconds($a->createdAt), $a->id]);
        $items = array_slice($matches, 0, $query->limit);
        $last = end($items);
        $next = count($matches) > $query->limit && $last !== false ? InboxCursor::encode(Notification::milliseconds($last->createdAt), $last->id) : null;

        return new InboxPage($items, $next);
    }

    public function unreadCount(InboxOwner $owner, DateTimeImmutable $now): int
    {
        return count(array_filter($this->items, fn (InAppNotification $item): bool => $this->visible($item, $owner, $now) && !$item->isRead() && !$item->isArchived()));
    }

    public function markRead(InboxOwner $owner, string $id, DateTimeImmutable $now): bool
    {
        $item = $this->find($owner, $id, $now);
        if ($item === null || $item->isRead()) {
            return false;
        }
        $this->items[$id] = $this->copy($item, readAt: $now);

        return true;
    }

    public function markAllRead(InboxOwner $owner, DateTimeImmutable $now): int
    {
        $changed = 0;
        foreach ($this->items as $id => $item) {
            if ($this->visible($item, $owner, $now) && !$item->isRead() && !$item->isArchived()) {
                $this->items[$id] = $this->copy($item, readAt: $now);
                ++$changed;
            }
        }

        return $changed;
    }

    public function archive(InboxOwner $owner, string $id, DateTimeImmutable $now): bool
    {
        $item = $this->find($owner, $id, $now);
        if ($item === null || $item->isArchived()) {
            return false;
        }
        $this->items[$id] = $this->copy($item, archivedAt: $now);

        return true;
    }

    public function unarchive(InboxOwner $owner, string $id, DateTimeImmutable $now): bool
    {
        $item = $this->find($owner, $id, $now);
        if ($item === null || !$item->isArchived()) {
            return false;
        }
        $this->items[$id] = $this->copy($item, clearArchive: true);

        return true;
    }

    public function delete(InboxOwner $owner, string $id): bool
    {
        $item = $this->items[$id] ?? null;
        if ($item === null || !$item->owner->equals($owner)) {
            return false;
        }
        unset($this->items[$id]);

        return true;
    }

    public function deleteAll(InboxOwner $owner): int
    {
        $before = count($this->items);
        $this->items = array_filter($this->items, static fn (InAppNotification $item): bool => !$item->owner->equals($owner));

        return $before - count($this->items);
    }

    public function purgeExpired(DateTimeImmutable $now, int $limit = 1000): int
    {
        return $this->purge(static fn (InAppNotification $item): bool => $item->expiresAt !== null && $item->expiresAt <= $now, $limit);
    }

    public function purgeArchivedBefore(DateTimeImmutable $cutoff, int $limit = 1000): int
    {
        return $this->purge(static fn (InAppNotification $item): bool => $item->archivedAt !== null && $item->archivedAt <= $cutoff, $limit);
    }

    /** @param \Closure(InAppNotification): bool $expired */
    private function purge(\Closure $expired, int $limit): int
    {
        $removed = 0;
        foreach ($this->items as $id => $item) {
            if ($removed >= max(1, $limit)) {
                break;
            }
            if ($expired($item)) {
                unset($this->items[$id]);
                ++$removed;
            }
        }

        return $removed;
    }

    private function visible(InAppNotification $item, InboxOwner $owner, DateTimeImmutable $now): bool
    {
        return TenantRef::same($item->owner->tenant, $owner->tenant) && $item->owner->recipientId === $owner->recipientId
            && ($item->expiresAt === null || $item->expiresAt > $now);
    }

    private function copy(InAppNotification $item, ?DateTimeImmutable $readAt = null, ?DateTimeImmutable $archivedAt = null, bool $clearArchive = false): InAppNotification
    {
        return new InAppNotification($item->id, $item->owner, $item->notificationId, $item->type, $item->category, $item->priority, $item->title,
            $item->body, $item->actionUrl, $item->data, $item->createdAt, $readAt ?? $item->readAt,
            $clearArchive ? null : ($archivedAt ?? $item->archivedAt), $item->expiresAt);
    }
}
