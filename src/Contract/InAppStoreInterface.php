<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Contract;

use DateTimeImmutable;
use GouveaTech\Notifications\Inbox\InAppNotification;
use GouveaTech\Notifications\Inbox\InboxOwner;
use GouveaTech\Notifications\Inbox\InboxPage;
use GouveaTech\Notifications\Inbox\InboxQuery;

/**
 * Storage of in-app notifications. Every read and change is scoped by InboxOwner (tenant and recipient); an id of
 * another owner behaves exactly like an id that does not exist. Expired notifications are invisible from their
 * expiry on and removed by purgeExpired(). Authorization happens in Inbox, before the store is called.
 */
interface InAppStoreInterface
{
    /** Stores a notification. False when a notification with the same id already exists (nothing changes). */
    public function add(InAppNotification $notification): bool;

    public function find(InboxOwner $owner, string $id, DateTimeImmutable $now): ?InAppNotification;

    public function page(InboxOwner $owner, InboxQuery $query, DateTimeImmutable $now): InboxPage;

    public function unreadCount(InboxOwner $owner, DateTimeImmutable $now): int;

    /** True when the notification was unread and is now read. */
    public function markRead(InboxOwner $owner, string $id, DateTimeImmutable $now): bool;

    /** Marks every unread, unarchived notification of the owner as read; returns how many changed. */
    public function markAllRead(InboxOwner $owner, DateTimeImmutable $now): int;

    /** True when the notification was active and is now archived. */
    public function archive(InboxOwner $owner, string $id, DateTimeImmutable $now): bool;

    /** True when the notification was archived and is active again. */
    public function unarchive(InboxOwner $owner, string $id, DateTimeImmutable $now): bool;

    public function delete(InboxOwner $owner, string $id): bool;

    /** Removes every notification of the owner (for example when the account is erased); returns how many. */
    public function deleteAll(InboxOwner $owner): int;

    /** Retention: removes up to $limit notifications whose expiry is at or before $now. */
    public function purgeExpired(DateTimeImmutable $now, int $limit = 1000): int;

    /** Retention: removes up to $limit notifications archived at or before $cutoff. */
    public function purgeArchivedBefore(DateTimeImmutable $cutoff, int $limit = 1000): int;
}
