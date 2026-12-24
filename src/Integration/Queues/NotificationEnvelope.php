<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Integration\Queues;

use GouveaTech\Notifications\DeliveryId;
use GouveaTech\Notifications\Contract\NotificationEnvelopeAuthenticatorInterface;
use GouveaTech\Notifications\Exception\InvalidNotificationException;
use GouveaTech\Notifications\Notification;
use GouveaTech\Notifications\NotificationRecipient;
use GouveaTech\Notifications\Validation\Text;
use JsonException;

/**
 * The payload of one queued delivery: the notification and recipient as plain data, the channel and the delivery
 * id and HMAC signature. No closures, objects, templates, rendered content or credentials are queued: the worker
 * renders with its own registered templates and resolves endpoints and secrets from its own configuration. The
 * nested values travel as bounded JSON strings so valid maximum-depth notification data fits Queues' envelope limit.
 * fromArray() authenticates the complete payload before rebuilding its values, so edits to routes, data, policy
 * fields or delivery identity are rejected.
 */
final class NotificationEnvelope
{
    public const VERSION = 2;

    public function __construct(
        public readonly Notification $notification,
        public readonly NotificationRecipient $recipient,
        public readonly string $channel,
    ) {
        Text::name($channel, 'Channel name');
    }

    public function deliveryId(): string
    {
        return DeliveryId::for($this->notification, $this->recipient, $this->channel);
    }

    /** @return array<string, mixed> */
    public function toArray(NotificationEnvelopeAuthenticatorInterface $authenticator): array
    {
        $payload = [
            'version' => self::VERSION,
            'notification_json' => json_encode($this->notification->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
            'recipient_json' => json_encode($this->recipient->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
            'channel' => $this->channel,
            'delivery_id' => $this->deliveryId(),
        ];
        $payload['signature'] = $authenticator->sign($payload);

        return $payload;
    }

    /** @param array<mixed> $payload */
    public static function fromArray(array $payload, NotificationEnvelopeAuthenticatorInterface $authenticator): self
    {
        $keys = ['version', 'notification_json', 'recipient_json', 'channel', 'delivery_id', 'signature'];
        if (count($payload) !== count($keys) || array_diff($keys, array_keys($payload)) !== []) {
            throw new InvalidNotificationException('Queued notification payload has an invalid shape.');
        }
        if ($payload['version'] !== self::VERSION || !is_string($payload['notification_json']) || !is_string($payload['recipient_json'])
            || !is_string($payload['channel']) || !is_string($payload['delivery_id']) || !is_string($payload['signature'])) {
            throw new InvalidNotificationException('Queued notification payload has an unsupported version or invalid field types.');
        }
        if (strlen($payload['notification_json']) > 49_152 || strlen($payload['recipient_json']) > 8_192) {
            throw new InvalidNotificationException('Queued notification payload exceeds its field size limits.');
        }
        $unsigned = [];
        foreach ($payload as $key => $value) {
            if (!is_string($key)) {
                throw new InvalidNotificationException('Queued notification payload has an invalid shape.');
            }
            if ($key !== 'signature') {
                $unsigned[$key] = $value;
            }
        }
        if (!$authenticator->verify($unsigned, $payload['signature'])) {
            throw new InvalidNotificationException('Queued notification payload authentication failed.');
        }
        $envelope = new self(Notification::fromArray(self::decodeArray($payload['notification_json'])),
            NotificationRecipient::fromArray(self::decodeArray($payload['recipient_json'])), $payload['channel']);
        if (!hash_equals($envelope->deliveryId(), $payload['delivery_id'])) {
            throw new InvalidNotificationException('Queued notification payload does not match its delivery id.');
        }

        return $envelope;
    }

    /** @return array<mixed> */
    private static function decodeArray(string $json): array
    {
        try {
            $value = json_decode($json, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            throw new InvalidNotificationException('Queued notification payload contains invalid JSON.');
        }
        if (!is_array($value)) {
            throw new InvalidNotificationException('Queued notification payload values must be JSON objects.');
        }

        return $value;
    }
}
