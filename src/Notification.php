<?php

declare(strict_types=1);

namespace GouveaTech\Notifications;

use DateTimeImmutable;
use DateTimeZone;
use GouveaTech\Notifications\Exception\InvalidNotificationException;
use GouveaTech\Notifications\Validation\JsonData;
use GouveaTech\Notifications\Validation\Text;

/**
 * An immutable notification: what happened (type and data), how it is classified (category, kind, priority),
 * which channels it asks for and which tenant it belongs to. It carries data, never behaviour or rendered content:
 * registered templates turn it into a channel message at delivery time, so it is safe to queue as JSON.
 *
 * Data is limited to 32 KiB of JSON (16 levels, 2,000 values) so a queued delivery always fits a queue message.
 */
final class Notification
{
    public const MAX_DATA_BYTES = 32_768;
    public const MAX_CHANNELS = 8;

    /** @var array<string, mixed> */
    public readonly array $data;

    /** @var list<string> */
    public readonly array $channels;

    public readonly DateTimeImmutable $createdAt;

    /**
     * @param array<mixed> $data     JSON-compatible data the templates may use, with string keys
     * @param list<string> $channels requested channel names, in order
     */
    private function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $category,
        array $data,
        array $channels,
        public readonly NotificationKind $kind,
        public readonly NotificationPriority $priority,
        public readonly ?TenantRef $tenant,
        DateTimeImmutable $createdAt,
    ) {
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $id) !== 1) {
            throw new InvalidNotificationException('Notification id must be a lowercase UUID version 4.');
        }
        Text::name($type, 'Notification type');
        Text::name($category, 'Notification category');
        $validated = [];
        foreach (JsonData::validate($data, self::MAX_DATA_BYTES, 'Notification data') as $key => $value) {
            if (!is_string($key)) {
                throw new InvalidNotificationException('Notification data must be an object with string keys.');
            }
            $validated[$key] = $value;
        }
        $this->data = $validated;
        if ($channels === [] || count($channels) > self::MAX_CHANNELS) {
            throw new InvalidNotificationException(sprintf('A notification must ask for 1 to %d channels.', self::MAX_CHANNELS));
        }
        foreach ($channels as $channel) {
            Text::name($channel, 'Channel name');
        }
        if (count(array_unique($channels)) !== count($channels)) {
            throw new InvalidNotificationException('A notification cannot ask for the same channel twice.');
        }
        $this->channels = $channels;
        $this->createdAt = self::normalize($createdAt);
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string>         $channels
     */
    public static function create(
        string $type,
        array $data,
        array $channels,
        ?TenantRef $tenant = null,
        string $category = 'general',
        NotificationKind $kind = NotificationKind::OPTIONAL,
        NotificationPriority $priority = NotificationPriority::NORMAL,
        ?DateTimeImmutable $createdAt = null,
        ?string $id = null,
    ): self {
        return new self($id ?? self::newId(), $type, $category, $data, $channels, $kind, $priority, $tenant,
            $createdAt ?? new DateTimeImmutable('now', new DateTimeZone('UTC')));
    }

    /** @param list<string> $channels */
    public function withChannels(array $channels): self
    {
        return new self($this->id, $this->type, $this->category, $this->data, $channels, $this->kind, $this->priority, $this->tenant, $this->createdAt);
    }

    /**
     * @return array{id: string, type: string, category: string, kind: string, priority: string, data: array<string, mixed>,
     *     channels: list<string>, tenant: array{type: string, value: string}|null, created_at_ms: int}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'category' => $this->category,
            'kind' => $this->kind->value,
            'priority' => $this->priority->value,
            'data' => $this->data,
            'channels' => $this->channels,
            'tenant' => $this->tenant?->toArray(),
            'created_at_ms' => self::milliseconds($this->createdAt),
        ];
    }

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        $keys = ['id', 'type', 'category', 'kind', 'priority', 'data', 'channels', 'tenant', 'created_at_ms'];
        if (count($data) !== count($keys) || array_diff($keys, array_keys($data)) !== []) {
            throw new InvalidNotificationException('Serialized notification has an invalid shape.');
        }
        if (!is_string($data['id']) || !is_string($data['type']) || !is_string($data['category']) || !is_string($data['kind'])
            || !is_string($data['priority']) || !is_array($data['data']) || !is_array($data['channels']) || !array_is_list($data['channels'])
            || ($data['tenant'] !== null && !is_array($data['tenant'])) || !is_int($data['created_at_ms'])) {
            throw new InvalidNotificationException('Serialized notification contains invalid field types.');
        }
        $channels = [];
        foreach ($data['channels'] as $channel) {
            if (!is_string($channel)) {
                throw new InvalidNotificationException('Serialized notification channels must be strings.');
            }
            $channels[] = $channel;
        }
        $kind = NotificationKind::tryFrom($data['kind']) ?? throw new InvalidNotificationException('Unknown notification kind.');
        $priority = NotificationPriority::tryFrom($data['priority']) ?? throw new InvalidNotificationException('Unknown notification priority.');

        return new self($data['id'], $data['type'], $data['category'], $data['data'], $channels, $kind, $priority,
            $data['tenant'] === null ? null : TenantRef::fromArray($data['tenant']), self::fromMilliseconds($data['created_at_ms']));
    }

    public static function milliseconds(DateTimeImmutable $time): int
    {
        return (int) $time->format('Uv');
    }

    public static function fromMilliseconds(int $milliseconds): DateTimeImmutable
    {
        if ($milliseconds < 0 || $milliseconds > 253_402_300_799_999) {
            throw new InvalidNotificationException('Timestamp is out of range.');
        }
        $time = DateTimeImmutable::createFromFormat('U.v', sprintf('%d.%03d', intdiv($milliseconds, 1000), $milliseconds % 1000), new DateTimeZone('UTC'));
        if ($time === false) {
            throw new InvalidNotificationException('Timestamp is out of range.');
        }

        return $time;
    }

    private static function normalize(DateTimeImmutable $time): DateTimeImmutable
    {
        return self::fromMilliseconds(self::milliseconds($time));
    }

    private static function newId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
    }
}
