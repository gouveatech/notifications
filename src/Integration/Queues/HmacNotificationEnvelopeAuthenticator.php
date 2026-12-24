<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Integration\Queues;

use GouveaTech\Notifications\Contract\NotificationEnvelopeAuthenticatorInterface;
use GouveaTech\Notifications\Exception\ConfigurationException;
use JsonException;

/** HMAC-SHA256 authentication for queued notification payloads, using a key shared by producers and workers. */
final class HmacNotificationEnvelopeAuthenticator implements NotificationEnvelopeAuthenticatorInterface
{
    private const DOMAIN = "gouveatech.notifications.queue-envelope.v2\0";

    public function __construct(#[\SensitiveParameter] private readonly string $key)
    {
        if (strlen($key) < 32) {
            throw new ConfigurationException('Notification queue signing keys must be at least 32 bytes.');
        }
    }

    /** @param array<string, mixed> $payload */
    public function sign(array $payload): string
    {
        return hash_hmac('sha256', self::DOMAIN . self::canonicalJson($payload), $this->key);
    }

    /** @param array<string, mixed> $payload */
    public function verify(array $payload, string $signature): bool
    {
        if (preg_match('/\A[a-f0-9]{64}\z/D', $signature) !== 1) {
            return false;
        }
        try {
            return hash_equals($this->sign($payload), $signature);
        } catch (JsonException) {
            return false;
        }
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['key' => '[redacted]'];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new \LogicException('Notification envelope authenticators hold a secret and cannot be serialized.');
    }

    /** @param array<string, mixed> $data
     *  @return never
     */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('Notification envelope authenticators hold a secret and cannot be unserialized.');
    }

    /** @param array<string, mixed> $payload */
    private static function canonicalJson(array $payload): string
    {
        return json_encode(self::canonicalize($payload), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** @param array<mixed> $value
     *  @return array<mixed>
     */
    private static function canonicalize(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::canonicalize($item);
            }
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }
}
