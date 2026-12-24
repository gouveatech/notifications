<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Inbox;

/** A page of inbox notifications, newest first, and the cursor of the next page (null on the last page). */
final class InboxPage
{
    /** @param list<InAppNotification> $items */
    public function __construct(public readonly array $items, public readonly ?string $nextCursor)
    {
    }
}
