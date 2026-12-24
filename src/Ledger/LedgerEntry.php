<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Ledger;

use GouveaTech\Notifications\ChannelOutcome;
use GouveaTech\Notifications\DeliveryStatus;
use GouveaTech\Notifications\Exception\InvalidNotificationException;

/** What the ledger remembers about a delivery: its state, a reason code, the transport reference and the attempts. */
final class LedgerEntry
{
    public function __construct(
        public readonly LedgerState $state,
        public readonly ?string $reason = null,
        public readonly ?string $reference = null,
        public readonly int $attempts = 1,
    ) {
        if ($reason !== null && preg_match('/\A[a-z][a-z0-9_]{0,63}\z/D', $reason) !== 1) {
            throw new InvalidNotificationException('Ledger reasons must be short lowercase codes.');
        }
        if ($reference !== null && preg_match('/\A[\x21-\x7E]{1,255}\z/D', $reference) !== 1) {
            throw new InvalidNotificationException('Ledger references must be 1 to 255 visible ASCII characters.');
        }
    }

    public static function fromOutcome(ChannelOutcome $outcome): self
    {
        $state = match ($outcome->status) {
            DeliveryStatus::ACCEPTED => LedgerState::ACCEPTED,
            DeliveryStatus::FAILED => LedgerState::FAILED,
            default => LedgerState::UNCERTAIN,
        };

        return new self($state, $outcome->reason, $outcome->reference);
    }
}
