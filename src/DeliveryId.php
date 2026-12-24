<?php

declare(strict_types=1);

namespace GouveaTech\Notifications;

/**
 * Deterministic delivery identity: the same notification, tenant, recipient and channel always give the same id,
 * so retries, queue redeliveries and duplicate dispatches share one ledger entry, one inbox row and one webhook event
 * id. The id is 32 lowercase hex characters (the first 128 bits of a SHA-256 over the length-prefixed parts).
 */
final class DeliveryId
{
    private function __construct()
    {
    }

    public static function for(Notification $notification, NotificationRecipient $recipient, string $channel): string
    {
        $parts = ['gtn-delivery-v1', TenantRef::key($notification->tenant), $notification->id, $recipient->id, $channel];
        $canonical = '';
        foreach ($parts as $part) {
            $canonical .= strlen($part) . ':' . $part . "\n";
        }

        return substr(hash('sha256', $canonical), 0, 32);
    }
}
