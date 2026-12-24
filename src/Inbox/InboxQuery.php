<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Inbox;

use GouveaTech\Notifications\Exception\InvalidNotificationException;
use GouveaTech\Notifications\Validation\Text;

/** One page request: filter, optional category, page size (1 to 100) and the cursor of the previous page. */
final class InboxQuery
{
    public const MAX_LIMIT = 100;

    public function __construct(
        public readonly InboxFilter $filter = InboxFilter::ACTIVE,
        public readonly int $limit = 20,
        public readonly ?string $cursor = null,
        public readonly ?string $category = null,
    ) {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidNotificationException(sprintf('Inbox page size must be between 1 and %d.', self::MAX_LIMIT));
        }
        if ($category !== null) {
            Text::name($category, 'Inbox category');
        }
        if ($cursor !== null) {
            InboxCursor::decode($cursor);
        }
    }
}
