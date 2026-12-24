<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Template;

use GouveaTech\Notifications\Notification;
use GouveaTech\Notifications\NotificationRecipient;

/** What a template renders: one notification, for one recipient, on one channel, in one locale. */
final class TemplateRequest
{
    public function __construct(
        public readonly Notification $notification,
        public readonly NotificationRecipient $recipient,
        public readonly string $channel,
        public readonly string $locale,
    ) {
    }
}
