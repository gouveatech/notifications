<?php

declare(strict_types=1);

namespace GouveaTech\Notifications;

/**
 * The outcome of one delivery (one recipient on one channel).
 *
 * ACCEPTED means the channel's transport took the notification: the SMTP server accepted the message, the webhook
 * receiver answered 2xx, the inbox stored the row. It does not mean the recipient received or read it; email
 * delivery and reading can only be known from external evidence this library does not have.
 *
 * FAILED is a confirmed failure: the transport refused, or it is certain nothing was sent. NotificationResult
 * says whether trying again later may work.
 *
 * UNCERTAIN means the notification may or may not have been accepted (the connection dropped after the content was
 * written, a timeout, a process that died while sending). Retrying may deliver it twice, so it is never retried
 * automatically.
 *
 * SKIPPED means no attempt was made: preference opt-out, no route, unknown channel, already delivered before, or
 * another process is delivering it right now.
 */
enum DeliveryStatus: string
{
    case ACCEPTED = 'accepted';
    case FAILED = 'failed';
    case UNCERTAIN = 'uncertain';
    case SKIPPED = 'skipped';
}
