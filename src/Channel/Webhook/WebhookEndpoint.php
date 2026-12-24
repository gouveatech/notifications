<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Channel\Webhook;

use GouveaTech\Notifications\Exception\InvalidNotificationException;
use GouveaTech\Webhook\Signature\Signer;

/**
 * A webhook destination the application registered for a tenant: the URL and the signing secret (at least
 * 32 bytes). The secret never leaves this object: it is not serializable, not exported and hidden from var_dump.
 * Registering a URL here does not approve it for network access: the transport's DestinationPolicy still
 * decides, by exact origin, DNS validation and private-address refusal.
 */
final class WebhookEndpoint
{
    public function __construct(public readonly string $url, #[\SensitiveParameter] private readonly string $secret)
    {
        if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            throw new InvalidNotificationException('Webhook endpoint URL is invalid.');
        }
        if (strlen($secret) < 32) {
            throw new InvalidNotificationException('Webhook signing secrets must be at least 32 bytes.');
        }
    }

    public function signer(): Signer
    {
        return new Signer($this->secret);
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['url' => $this->url, 'secret' => '[redacted]'];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \LogicException('Webhook endpoints hold a secret and cannot be serialized.');
    }

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('Webhook endpoints hold a secret and cannot be unserialized.');
    }
}
