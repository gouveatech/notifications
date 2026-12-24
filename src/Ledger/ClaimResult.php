<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Ledger;

/**
 * CLAIMED: this caller may send now and must call finish() with the token.
 * ALREADY_ACCEPTED: an earlier attempt was accepted; do not send.
 * UNCERTAIN: an earlier attempt is uncertain; do not send automatically.
 * INTERRUPTED: an earlier attempt was still "sending" after its claim expired (the process died mid-send);
 *   it is now recorded as uncertain and is not sent again.
 * BUSY: another process holds a live claim; try later.
 */
enum ClaimResult: string
{
    case CLAIMED = 'claimed';
    case ALREADY_ACCEPTED = 'already_accepted';
    case UNCERTAIN = 'uncertain';
    case INTERRUPTED = 'interrupted';
    case BUSY = 'busy';
}
