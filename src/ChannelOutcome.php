<?php

declare(strict_types=1);

namespace GouveaTech\Notifications;

use GouveaTech\Notifications\Exception\InvalidNotificationException;

/**
 * What a channel reports for one send. Channels classify their transport's result into accepted, failed (with
 * whether a later retry may work and is safe) or uncertain; they should not throw. The reason is a short code
 * ("smtp_rejected", "http_503"), never content, an address or a URL, because it is logged and stored.
 */
final class ChannelOutcome
{
    private function __construct(
        public readonly DeliveryStatus $status,
        public readonly string $reason,
        public readonly bool $retryable,
        public readonly ?string $reference,
    ) {
        if (preg_match('/\A[a-z][a-z0-9_]{0,63}\z/D', $reason) !== 1) {
            throw new InvalidNotificationException('Outcome reasons must be short lowercase codes.');
        }
        if ($reference !== null && preg_match('/\A[\x21-\x7E]{1,255}\z/D', $reference) !== 1) {
            throw new InvalidNotificationException('Outcome references must be 1 to 255 visible ASCII characters.');
        }
    }

    /** The transport accepted it. $reference is the transport's own id (SMTP Message-ID, HTTP status), when any. */
    public static function accepted(string $reason = 'accepted', ?string $reference = null): self
    {
        return new self(DeliveryStatus::ACCEPTED, $reason, false, $reference);
    }

    /** Certainly not accepted. $retryable: a later attempt may succeed and cannot produce a duplicate. */
    public static function failed(string $reason, bool $retryable): self
    {
        return new self(DeliveryStatus::FAILED, $reason, $retryable, null);
    }

    /** May have been accepted. Never retried automatically. */
    public static function uncertain(string $reason): self
    {
        return new self(DeliveryStatus::UNCERTAIN, $reason, false, null);
    }
}
