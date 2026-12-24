<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Inbox;

/** ACTIVE: not archived (read or unread). UNREAD: not archived and not read. ARCHIVED: archived only. */
enum InboxFilter: string
{
    case ACTIVE = 'active';
    case UNREAD = 'unread';
    case ARCHIVED = 'archived';
}
