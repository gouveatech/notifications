<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Integration\Queues;

use GouveaTech\Notifications\DeliveryId;
use GouveaTech\Notifications\Exception\InvalidNotificationException;
use GouveaTech\Notifications\Notification;
use GouveaTech\Notifications\NotificationRecipient;
use GouveaTech\Notifications\Validation\Text;

/**
 * The payload of one queued delivery: the notification and recipient as plain data, the channel and the delivery
 * id. No closures, objects, templates, rendered content or credentials are queued: the worker renders with its own
 * registered templates and resolves endpoints and secrets from its own configuration. fromArray() rebuilds every
 * value through its validating constructor and recomputes the delivery id, so a payload edited in the queue
 * storage cannot point a delivery at another notification, recipient or channel.
 */
final class NotificationEnvelope
{
    public const VERSION = 1;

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
    public function toArray(): array
    {
        return [
            'version' => self::VERSION,
            'notification' => $this->notification->toArray(),
            'recipient' => $this->recipient->toArray(),
            'channel' => $this->channel,
            'delivery_id' => $this->deliveryId(),
        ];
    }

    /** @param array<mixed> $payload */
    public static function fromArray(array $payload): self
    {
        $keys = ['version', 'notification', 'recipient', 'channel', 'delivery_id'];
        if (count($payload) !== count($keys) || array_diff($keys, array_keys($payload)) !== []) {
            throw new InvalidNotificationException('Queued notification payload has an invalid shape.');
        }
        if ($payload['version'] !== self::VERSION || !is_array($payload['notification']) || !is_array($payload['recipient'])
            || !is_string($payload['channel']) || !is_string($payload['delivery_id'])) {
            throw new InvalidNotificationException('Queued notification payload has an unsupported version or invalid field types.');
        }
        $envelope = new self(Notification::fromArray($payload['notification']), NotificationRecipient::fromArray($payload['recipient']), $payload['channel']);
        if (!hash_equals($envelope->deliveryId(), $payload['delivery_id'])) {
            throw new InvalidNotificationException('Queued notification payload does not match its delivery id.');
        }

        return $envelope;
    }
}
