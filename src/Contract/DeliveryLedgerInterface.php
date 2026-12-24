<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Contract;

use DateTimeImmutable;
use GouveaTech\Notifications\Ledger\DeliveryClaim;
use GouveaTech\Notifications\Ledger\LedgerEntry;

/**
 * Remembers the state of each delivery id so a retry, a queue redelivery or a duplicate dispatch does not send a
 * delivery that was already accepted, and does not resend one whose outcome is uncertain.
 *
 * claim() is atomic: of several processes claiming the same delivery at the same time, exactly one gets a token.
 * A claim expires; a delivery still "sending" after its claim expired belongs to a process that died mid-send, so
 * it becomes UNCERTAIN instead of being sent again. finish() only succeeds with the token of the current claim.
 */
interface DeliveryLedgerInterface
{
    public function claim(string $deliveryId, DateTimeImmutable $now, int $claimSeconds): DeliveryClaim;

    /** Records the final state of a claimed delivery. False when the claim expired and was taken over. */
    public function finish(string $deliveryId, string $token, LedgerEntry $entry, DateTimeImmutable $now): bool;

    public function find(string $deliveryId): ?LedgerEntry;

    /**
     * Operator action: forget a FAILED or UNCERTAIN delivery so it can be attempted again (for example after
     * checking with the recipient that an uncertain email never arrived). Accepted deliveries are never reopened.
     */
    public function reopen(string $deliveryId): bool;
}
