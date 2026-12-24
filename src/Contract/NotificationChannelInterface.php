<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Contract;

use GouveaTech\Notifications\ChannelDelivery;
use GouveaTech\Notifications\ChannelOutcome;

/**
 * A delivery channel. Register custom channels in the ChannelRegistry; the core never needs to change.
 *
 * send() makes at most one attempt and classifies it: accepted, failed (retryable or not) or uncertain. It should
 * not throw: an exception is recorded as UNCERTAIN, because the dispatcher cannot know whether the channel had
 * already handed the notification to its transport. It must not retry by itself; retries belong to the queue.
 */
interface NotificationChannelInterface
{
    /** The registered channel name, a lowercase name such as "mail", "in_app", "webhook" or "chat". */
    public function name(): string;

    public function send(ChannelDelivery $delivery): ChannelOutcome;
}
