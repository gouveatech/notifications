<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Ledger;

/** The answer of DeliveryLedgerInterface::claim(). $token is set only for CLAIMED and is never logged. */
final class DeliveryClaim
{
    public function __construct(public readonly ClaimResult $result, public readonly ?string $token = null, public readonly int $attempt = 0)
    {
    }

    public function claimed(): bool
    {
        return $this->result === ClaimResult::CLAIMED && $this->token !== null;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['result' => $this->result, 'token' => $this->token === null ? null : '[redacted]', 'attempt' => $this->attempt];
    }
}
