<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Inbox;

use DateTimeImmutable;
use GouveaTech\Notifications\Contract\InAppStoreInterface;
use GouveaTech\Notifications\Exception\StoreException;
use GouveaTech\Notifications\Notification;
use GouveaTech\Notifications\NotificationMessage;
use GouveaTech\Notifications\NotificationPriority;
use GouveaTech\Notifications\Persistence\Dialect;
use GouveaTech\Notifications\TenantRef;
use GouveaTech\Notifications\Validation\JsonData;
use GouveaTech\Notifications\Validation\Text;
use PDO;

/**
 * In-app notifications in SQLite, MySQL or PostgreSQL (table from PdoNotificationSchema). Every statement is
 * parameterized and carries the owner's tenant and recipient in its WHERE clause; pagination is keyset-based on
 * (created_at, id) over the listing index, so deep pages cost the same as the first one. State changes are single
 * conditional updates, so concurrent "mark as read" or "archive" calls cannot lose updates or double count.
 */
final class PdoInAppStore implements InAppStoreInterface
{
    private const COLUMNS = ['id', 'tenant_key', 'recipient_id', 'notification_id', 'type', 'category', 'priority', 'title', 'body',
        'action_url', 'data', 'created_at', 'read_at', 'archived_at', 'expires_at'];

    private readonly Dialect $dialect;

    private readonly string $table;

    public function __construct(private readonly PDO $pdo, string $prefix = 'gtn_')
    {
        $this->dialect = Dialect::of($pdo, $prefix);
        $this->table = $this->dialect->table('inbox');
    }

    public function add(InAppNotification $notification): bool
    {
        self::validateForStorage($notification);
        $parameters = [
            'id' => $notification->id,
            'tenant_key' => TenantRef::key($notification->owner->tenant),
            'recipient_id' => $notification->owner->recipientId,
            'notification_id' => $notification->notificationId,
            'type' => $notification->type,
            'category' => $notification->category,
            'priority' => $notification->priority->value,
            'title' => $notification->title,
            'body' => $notification->body,
            'action_url' => $notification->actionUrl,
            'data' => JsonData::encode($notification->data),
            'created_at' => Notification::milliseconds($notification->createdAt),
            'read_at' => self::ms($notification->readAt),
            'archived_at' => self::ms($notification->archivedAt),
            'expires_at' => self::ms($notification->expiresAt),
        ];
        try {
            $statement = Dialect::retrying(fn (): \PDOStatement => Dialect::run($this->pdo,
                $this->dialect->driver === 'mysql' ? $this->dialect->insert($this->table, self::COLUMNS) : $this->dialect->insertIgnore($this->table, self::COLUMNS, 'id'),
                $parameters));
        } catch (StoreException $e) {
            if ($this->dialect->driver === 'mysql' && Dialect::isMysqlDuplicateKey($e)) {
                return false;
            }
            throw $e;
        }

        return $statement->rowCount() === 1;
    }

    private static function validateForStorage(InAppNotification $notification): void
    {
        if (preg_match('/\A[a-f0-9]{32}\z/D', $notification->id) !== 1
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $notification->notificationId) !== 1) {
            throw new \GouveaTech\Notifications\Exception\InvalidNotificationException('Stored notification identifiers are invalid.');
        }
        Text::name($notification->type, 'Notification type');
        Text::name($notification->category, 'Notification category');
        Text::line($notification->title, 800, 'Inbox title');
        Text::block($notification->body, NotificationMessage::MAX_TEXT_BYTES, 'Inbox body');
        if ($notification->actionUrl !== null) {
            Text::line($notification->actionUrl, 2048, 'Inbox action URL');
        }
        JsonData::validate($notification->data, NotificationMessage::MAX_DATA_BYTES, 'Inbox data');
    }

    public function find(InboxOwner $owner, string $id, DateTimeImmutable $now): ?InAppNotification
    {
        $row = Dialect::run($this->pdo, sprintf('SELECT %s FROM %s WHERE id = :id AND %s', implode(', ', self::COLUMNS), $this->table, self::scope()),
            ['id' => $id] + self::scopeParameters($owner, $now))->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->hydrate($row, $owner) : null;
    }

    public function page(InboxOwner $owner, InboxQuery $query, DateTimeImmutable $now): InboxPage
    {
        $where = [self::scope(), self::filter($query->filter)];
        $parameters = self::scopeParameters($owner, $now);
        if ($query->category !== null) {
            $where[] = 'category = :category';
            $parameters['category'] = $query->category;
        }
        if ($query->cursor !== null) {
            [$createdAt, $id] = InboxCursor::decode($query->cursor);
            $where[] = '(created_at < :cursor_time OR (created_at = :cursor_time_eq AND id < :cursor_id))';
            $parameters += ['cursor_time' => $createdAt, 'cursor_time_eq' => $createdAt, 'cursor_id' => $id];
        }
        $rows = Dialect::run($this->pdo, sprintf('SELECT %s FROM %s WHERE %s ORDER BY created_at DESC, id DESC LIMIT %d',
            implode(', ', self::COLUMNS), $this->table, implode(' AND ', $where), $query->limit + 1), $parameters)->fetchAll(PDO::FETCH_ASSOC);
        $items = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $items[] = $this->hydrate($row, $owner);
            }
        }
        $next = null;
        if (count($items) > $query->limit) {
            $items = array_slice($items, 0, $query->limit);
            $last = $items[$query->limit - 1];
            $next = InboxCursor::encode(Notification::milliseconds($last->createdAt), $last->id);
        }

        return new InboxPage($items, $next);
    }

    public function unreadCount(InboxOwner $owner, DateTimeImmutable $now): int
    {
        $count = Dialect::run($this->pdo, sprintf('SELECT COUNT(*) FROM %s WHERE %s AND %s', $this->table, self::scope(), self::filter(InboxFilter::UNREAD)),
            self::scopeParameters($owner, $now))->fetchColumn();

        return is_numeric($count) ? (int) $count : 0;
    }

    public function markRead(InboxOwner $owner, string $id, DateTimeImmutable $now): bool
    {
        return $this->update('read_at = :stamp', 'id = :id AND read_at IS NULL', ['id' => $id], $owner, $now) === 1;
    }

    public function markAllRead(InboxOwner $owner, DateTimeImmutable $now): int
    {
        return $this->update('read_at = :stamp', 'read_at IS NULL AND archived_at IS NULL', [], $owner, $now);
    }

    public function archive(InboxOwner $owner, string $id, DateTimeImmutable $now): bool
    {
        return $this->update('archived_at = :stamp', 'id = :id AND archived_at IS NULL', ['id' => $id], $owner, $now) === 1;
    }

    public function unarchive(InboxOwner $owner, string $id, DateTimeImmutable $now): bool
    {
        return $this->update('archived_at = NULL', 'id = :id AND archived_at IS NOT NULL', ['id' => $id], $owner, $now, false) === 1;
    }

    public function delete(InboxOwner $owner, string $id): bool
    {
        return Dialect::retrying(fn (): int => Dialect::run($this->pdo, sprintf('DELETE FROM %s WHERE id = :id AND tenant_key = :tenant AND recipient_id = :recipient', $this->table),
            ['id' => $id, 'tenant' => TenantRef::key($owner->tenant), 'recipient' => $owner->recipientId])->rowCount()) === 1;
    }

    public function deleteAll(InboxOwner $owner): int
    {
        return Dialect::retrying(fn (): int => Dialect::run($this->pdo, sprintf('DELETE FROM %s WHERE tenant_key = :tenant AND recipient_id = :recipient', $this->table),
            ['tenant' => TenantRef::key($owner->tenant), 'recipient' => $owner->recipientId])->rowCount());
    }

    public function purgeExpired(DateTimeImmutable $now, int $limit = 1000): int
    {
        return $this->purge('expires_at IS NOT NULL AND expires_at <= :cutoff', Notification::milliseconds($now), $limit);
    }

    public function purgeArchivedBefore(DateTimeImmutable $cutoff, int $limit = 1000): int
    {
        return $this->purge('archived_at IS NOT NULL AND archived_at <= :cutoff', Notification::milliseconds($cutoff), $limit);
    }

    private function purge(string $condition, int $cutoff, int $limit): int
    {
        $limit = max(1, min(10_000, $limit));
        $sql = $this->dialect->driver === 'mysql'
            ? sprintf('DELETE FROM %s WHERE %s LIMIT %d', $this->table, $condition, $limit)
            : sprintf('DELETE FROM %s WHERE id IN (SELECT id FROM %s WHERE %s LIMIT %d)', $this->table, $this->table, $condition, $limit);

        return Dialect::retrying(fn (): int => Dialect::run($this->pdo, $sql, ['cutoff' => $cutoff])->rowCount());
    }

    /** @param array<string, string|int|null> $parameters */
    private function update(string $set, string $condition, array $parameters, InboxOwner $owner, DateTimeImmutable $now, bool $stamp = true): int
    {
        $parameters += self::scopeParameters($owner, $now);
        if ($stamp) {
            $parameters['stamp'] = Notification::milliseconds($now);
        }

        return Dialect::retrying(fn (): int => Dialect::run($this->pdo, sprintf('UPDATE %s SET %s WHERE %s AND %s', $this->table, $set, $condition, self::scope()), $parameters)->rowCount());
    }

    private static function scope(): string
    {
        return 'tenant_key = :tenant AND recipient_id = :recipient AND (expires_at IS NULL OR expires_at > :now)';
    }

    /** @return array{tenant: string, recipient: string, now: int} */
    private static function scopeParameters(InboxOwner $owner, DateTimeImmutable $now): array
    {
        return ['tenant' => TenantRef::key($owner->tenant), 'recipient' => $owner->recipientId, 'now' => Notification::milliseconds($now)];
    }

    private static function filter(InboxFilter $filter): string
    {
        return match ($filter) {
            InboxFilter::ACTIVE => 'archived_at IS NULL',
            InboxFilter::UNREAD => 'archived_at IS NULL AND read_at IS NULL',
            InboxFilter::ARCHIVED => 'archived_at IS NOT NULL',
        };
    }

    private static function ms(?DateTimeImmutable $time): ?int
    {
        return $time === null ? null : Notification::milliseconds($time);
    }

    /** @param array<mixed> $row */
    private function hydrate(array $row, InboxOwner $owner): InAppNotification
    {
        $string = static function (string $column) use ($row): string {
            $value = $row[$column] ?? null;
            if (!is_string($value)) {
                throw new StoreException('The inbox holds a row this version cannot read.');
            }

            return $value;
        };
        $time = static fn (string $column): ?DateTimeImmutable => is_numeric($row[$column] ?? null) ? Notification::fromMilliseconds((int) $row[$column]) : null;
        $created = $time('created_at') ?? throw new StoreException('The inbox holds a row this version cannot read.');
        $data = [];
        foreach (JsonData::decode($string('data'), NotificationMessage::MAX_DATA_BYTES, 'Stored inbox data') as $key => $value) {
            if (is_string($key)) {
                $data[$key] = $value;
            }
        }
        $action = $row['action_url'] ?? null;

        return new InAppNotification(
            rtrim($string('id')),
            $owner,
            rtrim($string('notification_id')),
            $string('type'),
            $string('category'),
            NotificationPriority::tryFrom($string('priority')) ?? NotificationPriority::NORMAL,
            $string('title'),
            $string('body'),
            is_string($action) ? $action : null,
            $data,
            $created,
            $time('read_at'),
            $time('archived_at'),
            $time('expires_at'),
        );
    }
}
