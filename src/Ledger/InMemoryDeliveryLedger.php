<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Ledger;

use DateTimeImmutable;
use GouveaTech\Notifications\Contract\DeliveryLedgerInterface;
use GouveaTech\Notifications\Notification;

/**
 * Ledger kept in this PHP process only. It prevents duplicates inside one process (retries in a loop, the same
 * notification sent twice), not between processes: use PdoDeliveryLedger for workers and multiple servers.
 */
final class InMemoryDeliveryLedger implements DeliveryLedgerInterface
{
    /** @var array<string, array{entry: LedgerEntry, token: string, until: int}> */
    private array $rows = [];

    public function claim(string $deliveryId, DateTimeImmutable $now, int $claimSeconds): DeliveryClaim
    {
        LedgerRules::deliveryId($deliveryId);
        $nowMs = Notification::milliseconds($now);
        $until = $nowMs + LedgerRules::claimMilliseconds($claimSeconds);
        $row = $this->rows[$deliveryId] ?? null;
        if ($row === null || $row['entry']->state === LedgerState::FAILED) {
            $attempt = $row === null ? 1 : $row['entry']->attempts + 1;
            $token = bin2hex(random_bytes(16));
            $this->rows[$deliveryId] = ['entry' => new LedgerEntry(LedgerState::SENDING, null, null, $attempt), 'token' => $token, 'until' => $until];

            return new DeliveryClaim(ClaimResult::CLAIMED, $token, $attempt);
        }

        return match ($row['entry']->state) {
            LedgerState::ACCEPTED => new DeliveryClaim(ClaimResult::ALREADY_ACCEPTED),
            LedgerState::UNCERTAIN => new DeliveryClaim(ClaimResult::UNCERTAIN),
            default => $row['until'] > $nowMs ? new DeliveryClaim(ClaimResult::BUSY) : $this->interrupt($deliveryId, $row),
        };
    }

    public function finish(string $deliveryId, string $token, LedgerEntry $entry, DateTimeImmutable $now): bool
    {
        $row = $this->rows[$deliveryId] ?? null;
        if ($row === null || $row['entry']->state !== LedgerState::SENDING || !hash_equals($row['token'], $token)) {
            return false;
        }
        $this->rows[$deliveryId] = ['entry' => new LedgerEntry(LedgerRules::finalState($entry->state), $entry->reason, $entry->reference, $row['entry']->attempts),
            'token' => $row['token'], 'until' => 0];

        return true;
    }

    public function find(string $deliveryId): ?LedgerEntry
    {
        return ($this->rows[$deliveryId] ?? null)['entry'] ?? null;
    }

    public function reopen(string $deliveryId): bool
    {
        $state = ($this->rows[$deliveryId] ?? null)['entry']->state ?? null;
        if ($state !== LedgerState::FAILED && $state !== LedgerState::UNCERTAIN) {
            return false;
        }
        unset($this->rows[$deliveryId]);

        return true;
    }

    /** @param array{entry: LedgerEntry, token: string, until: int} $row */
    private function interrupt(string $deliveryId, array $row): DeliveryClaim
    {
        $this->rows[$deliveryId] = ['entry' => new LedgerEntry(LedgerState::UNCERTAIN, 'interrupted', null, $row['entry']->attempts), 'token' => $row['token'], 'until' => 0];

        return new DeliveryClaim(ClaimResult::INTERRUPTED);
    }
}
