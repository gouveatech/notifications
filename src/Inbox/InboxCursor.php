<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Inbox;

use GouveaTech\Notifications\Exception\InvalidNotificationException;

/**
 * Keyset pagination position: the creation time and id of the last item of a page, newest first. The cursor is
 * opaque to clients but not secret: it only moves the position inside the owner's own inbox, so a forged cursor
 * cannot reach anyone else's notifications.
 */
final class InboxCursor
{
    private function __construct()
    {
    }

    public static function encode(int $createdAtMs, string $id): string
    {
        return rtrim(strtr(base64_encode($createdAtMs . ':' . $id), '+/', '-_'), '=');
    }

    /** @return array{int, string} */
    public static function decode(string $cursor): array
    {
        $raw = strlen($cursor) <= 80 && preg_match('/\A[A-Za-z0-9_-]+\z/D', $cursor) === 1 ? base64_decode(strtr($cursor, '-_', '+/'), true) : false;
        if (!is_string($raw) || preg_match('/\A(0|[1-9][0-9]{0,14}):([0-9a-f]{32})\z/D', $raw, $match) !== 1) {
            throw new InvalidNotificationException('Inbox cursor is invalid.');
        }

        return [(int) $match[1], $match[2]];
    }
}
