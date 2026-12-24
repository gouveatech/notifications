<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Ledger;

/** The stored state of a delivery id. FAILED deliveries may be claimed again; the others are final. */
enum LedgerState: string
{
    case SENDING = 'sending';
    case ACCEPTED = 'accepted';
    case FAILED = 'failed';
    case UNCERTAIN = 'uncertain';
}
