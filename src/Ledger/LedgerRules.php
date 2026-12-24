<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Ledger;

use GouveaTech\Notifications\Exception\InvalidNotificationException;

/** Rules shared by the ledgers. */
final class LedgerRules
{
    private function __construct()
    {
    }

    public static function claimMilliseconds(int $seconds): int
    {
        if ($seconds < 1 || $seconds > 86_400) {
            throw new InvalidNotificationException('Delivery claims must last between 1 second and 24 hours.');
        }

        return $seconds * 1000;
    }

    /** A delivery can only finish in a final state; "sending" is not one. */
    public static function finalState(LedgerState $state): LedgerState
    {
        if ($state === LedgerState::SENDING) {
            throw new InvalidNotificationException('A delivery cannot finish in the sending state.');
        }

        return $state;
    }

    public static function deliveryId(string $deliveryId): string
    {
        if (preg_match('/\A[0-9a-f]{32}\z/D', $deliveryId) !== 1) {
            throw new InvalidNotificationException('Delivery ids are 32 lowercase hex characters.');
        }

        return $deliveryId;
    }
}
