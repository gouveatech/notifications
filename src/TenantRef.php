<?php

declare(strict_types=1);

namespace GouveaTech\Notifications;

use GouveaTech\Notifications\Exception\InvalidNotificationException;

/**
 * The tenant a notification, recipient or inbox belongs to, in the same shape as gouveatech/queues and
 * gouveatech/multitenant tenant ids: an integer or text identifier. A null TenantRef means a single-tenant
 * application. Build it from the tenant your application already resolved and validated (for example with
 * Integration\Multitenant\TenantRefs::fromScope()), never from a value the client sent.
 */
final class TenantRef
{
    private function __construct(public readonly string $type, public readonly string $value)
    {
    }

    public static function integer(int|string $value): self
    {
        $value = (string) $value;
        if (preg_match('/\A(?:0|[1-9][0-9]{0,127})\z/D', $value) !== 1) {
            throw new InvalidNotificationException('Integer tenant ids must be non-negative integers without leading zeros.');
        }

        return new self('integer', $value);
    }

    public static function text(string $value): self
    {
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,127}\z/D', $value) !== 1) {
            throw new InvalidNotificationException('Text tenant ids must be 1 to 128 ASCII letters, digits, ".", "_" or "-".');
        }

        return new self('text', $value);
    }

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        if (count($data) !== 2 || !isset($data['type'], $data['value']) || !is_string($data['type']) || !is_string($data['value'])) {
            throw new InvalidNotificationException('Tenant reference has an invalid shape.');
        }

        return match ($data['type']) {
            'integer' => self::integer($data['value']),
            'text' => self::text($data['value']),
            default => throw new InvalidNotificationException('Tenant reference type must be "integer" or "text".'),
        };
    }

    /** @return array{type: string, value: string} */
    public function toArray(): array
    {
        return ['type' => $this->type, 'value' => $this->value];
    }

    public function equals(?self $other): bool
    {
        return $other !== null && $other->type === $this->type && $other->value === $this->value;
    }

    /** A stable storage key: "none" for no tenant, otherwise "integer:42" or "text:acme". */
    public static function key(?self $tenant): string
    {
        return $tenant === null ? 'none' : $tenant->type . ':' . $tenant->value;
    }

    public static function same(?self $a, ?self $b): bool
    {
        return self::key($a) === self::key($b);
    }
}
