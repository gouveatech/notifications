<?php

declare(strict_types=1);

namespace GouveaTech\Notifications;

/**
 * Transactional notifications are part of a service the recipient asked for (password reset, payment receipt,
 * security alert): recipient opt-outs do not silence them, although a channel without a route is still skipped.
 * Optional notifications (tips, reminders, digests) obey every recipient and tenant preference.
 */
enum NotificationKind: string
{
    case TRANSACTIONAL = 'transactional';
    case OPTIONAL = 'optional';
}
