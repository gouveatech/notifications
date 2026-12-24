<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Contract;

use DateTimeImmutable;

/** The time source for creation dates, inbox expiry, retention and ledger claims. Inject a fixed clock in tests. */
interface ClockInterface
{
    public function now(): DateTimeImmutable;
}
