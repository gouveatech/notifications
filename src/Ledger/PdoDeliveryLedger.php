<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Ledger;

use DateTimeImmutable;
use GouveaTech\Notifications\Contract\DeliveryLedgerInterface;
use GouveaTech\Notifications\Exception\StoreException;
use GouveaTech\Notifications\Notification;
use GouveaTech\Notifications\Persistence\Dialect;
use PDO;

/**
 * Delivery ledger shared by every process that uses the same database (SQLite, MySQL, PostgreSQL; table from
 * PdoNotificationSchema). Every transition is a single conditional statement, so it is atomic without explicit
 * locks: the first claim is an insert that does nothing on a duplicate key, a retry of a FAILED delivery and the
 * recovery of an expired claim are updates conditioned on the state and token read, and finish() is an update
 * conditioned on the claim token. Whoever loses a race re-reads the row and gets the winner's state.
 */
final class PdoDeliveryLedger implements DeliveryLedgerInterface
{
    private readonly Dialect $dialect;

    private readonly string $table;

    public function __construct(private readonly PDO $pdo, string $prefix = 'gtn_')
    {
        $this->dialect = Dialect::of($pdo, $prefix);
        $this->table = $this->dialect->table('deliveries');
    }

    public function claim(string $deliveryId, DateTimeImmutable $now, int $claimSeconds): DeliveryClaim
    {
        LedgerRules::deliveryId($deliveryId);

        return Dialect::retrying(fn (): DeliveryClaim => $this->claimOnce($deliveryId, $now, $claimSeconds));
    }

    private function claimOnce(string $deliveryId, DateTimeImmutable $now, int $claimSeconds): DeliveryClaim
    {
        $nowMs = Notification::milliseconds($now);
        $until = $nowMs + LedgerRules::claimMilliseconds($claimSeconds);
        for ($round = 0; $round < 5; ++$round) {
            $token = bin2hex(random_bytes(16));
            Dialect::run($this->pdo, $this->dialect->insertIgnore($this->table,
                ['delivery_id', 'state', 'token', 'claimed_until', 'attempts', 'reason', 'reference', 'updated_at'], 'delivery_id'), [
                'delivery_id' => $deliveryId, 'state' => LedgerState::SENDING->value, 'token' => $token, 'claimed_until' => $until,
                'attempts' => 1, 'reason' => null, 'reference' => null, 'updated_at' => $nowMs,
            ]);
            $row = $this->row($deliveryId);
            if ($row !== null && $row['state'] === LedgerState::SENDING && hash_equals($token, $row['token'])) {
                return new DeliveryClaim(ClaimResult::CLAIMED, $token, 1);
            }
            if ($row === null) {
                continue; // reopened between the insert and the read: try the insert again
            }
            switch ($row['state']) {
                case LedgerState::ACCEPTED:
                    return new DeliveryClaim(ClaimResult::ALREADY_ACCEPTED);
                case LedgerState::UNCERTAIN:
                    return new DeliveryClaim(ClaimResult::UNCERTAIN);
                case LedgerState::FAILED:
                    $updated = Dialect::run($this->pdo, sprintf(
                        'UPDATE %s SET state = :sending, token = :token, claimed_until = :until, attempts = attempts + 1, reason = NULL, reference = NULL, updated_at = :now'
                        . ' WHERE delivery_id = :id AND state = :failed AND token = :old',
                        $this->table,
                    ), ['sending' => LedgerState::SENDING->value, 'token' => $token, 'until' => $until, 'now' => $nowMs, 'id' => $deliveryId,
                        'failed' => LedgerState::FAILED->value, 'old' => $row['token']])->rowCount();
                    if ($updated === 1) {
                        return new DeliveryClaim(ClaimResult::CLAIMED, $token, $row['attempts'] + 1);
                    }
                    break;
                case LedgerState::SENDING:
                    if ($row['until'] > $nowMs) {
                        return new DeliveryClaim(ClaimResult::BUSY);
                    }
                    $updated = Dialect::run($this->pdo, sprintf(
                        'UPDATE %s SET state = :uncertain, reason = :reason, claimed_until = NULL, updated_at = :now WHERE delivery_id = :id AND state = :sending AND token = :old',
                        $this->table,
                    ), ['uncertain' => LedgerState::UNCERTAIN->value, 'reason' => 'interrupted', 'now' => $nowMs, 'id' => $deliveryId,
                        'sending' => LedgerState::SENDING->value, 'old' => $row['token']])->rowCount();
                    if ($updated === 1) {
                        return new DeliveryClaim(ClaimResult::INTERRUPTED);
                    }
                    break;
            }
        }

        throw new StoreException('The delivery claim kept changing under concurrent updates.');
    }

    public function finish(string $deliveryId, string $token, LedgerEntry $entry, DateTimeImmutable $now): bool
    {
        LedgerRules::deliveryId($deliveryId);

        return Dialect::retrying(fn (): bool => Dialect::run($this->pdo, sprintf(
            'UPDATE %s SET state = :state, reason = :reason, reference = :reference, claimed_until = NULL, updated_at = :now'
            . ' WHERE delivery_id = :id AND state = :sending AND token = :token',
            $this->table,
        ), ['state' => LedgerRules::finalState($entry->state)->value, 'reason' => $entry->reason, 'reference' => $entry->reference,
            'now' => Notification::milliseconds($now), 'id' => $deliveryId, 'sending' => LedgerState::SENDING->value, 'token' => $token])->rowCount() === 1);
    }

    public function find(string $deliveryId): ?LedgerEntry
    {
        $row = $this->row(LedgerRules::deliveryId($deliveryId));

        return $row === null ? null : new LedgerEntry($row['state'], $row['reason'], $row['reference'], $row['attempts']);
    }

    public function reopen(string $deliveryId): bool
    {
        return Dialect::run($this->pdo, sprintf('DELETE FROM %s WHERE delivery_id = :id AND state IN (:failed, :uncertain)', $this->table), [
            'id' => LedgerRules::deliveryId($deliveryId), 'failed' => LedgerState::FAILED->value, 'uncertain' => LedgerState::UNCERTAIN->value,
        ])->rowCount() === 1;
    }

    /** @return array{state: LedgerState, token: string, until: int, attempts: int, reason: ?string, reference: ?string}|null */
    private function row(string $deliveryId): ?array
    {
        $row = Dialect::run($this->pdo, sprintf('SELECT state, token, claimed_until, attempts, reason, reference FROM %s WHERE delivery_id = :id', $this->table),
            ['id' => $deliveryId])->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $state = is_string($row['state'] ?? null) ? LedgerState::tryFrom($row['state']) : null;
        if ($state === null || !is_string($row['token'] ?? null)) {
            throw new StoreException('The delivery ledger holds a row this version cannot read.');
        }

        return [
            'state' => $state,
            'token' => $row['token'],
            'until' => is_numeric($row['claimed_until'] ?? null) ? (int) $row['claimed_until'] : 0,
            'attempts' => is_numeric($row['attempts'] ?? null) ? (int) $row['attempts'] : 1,
            'reason' => is_string($row['reason'] ?? null) ? $row['reason'] : null,
            'reference' => is_string($row['reference'] ?? null) ? $row['reference'] : null,
        ];
    }
}
