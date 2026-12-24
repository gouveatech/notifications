<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Routing;

use GouveaTech\Notifications\ChannelRegistry;
use GouveaTech\Notifications\Exception\TenantMismatchException;
use GouveaTech\Notifications\Notification;
use GouveaTech\Notifications\NotificationKind;
use GouveaTech\Notifications\NotificationRecipient;
use GouveaTech\Notifications\Preferences\RecipientPreferences;
use GouveaTech\Notifications\TenantRef;

/**
 * Decides, for one recipient, which of the requested channels receive the notification. In order:
 *
 * 1. the recipient must belong to the notification's tenant, otherwise TenantMismatchException (never a skip);
 * 2. a channel that is not registered is skipped ("channel_not_registered");
 * 3. a channel the recipient has no route for is skipped ("no_route");
 * 4. an optional notification is skipped on a channel the preferences disable ("disabled_by_preference");
 *    transactional notifications do not consult preferences.
 */
final class NotificationRouter
{
    public function __construct(private readonly ChannelRegistry $channels, private readonly bool $optionalEnabledByDefault = true)
    {
    }

    /** @return list<RouteDecision> */
    public function route(Notification $notification, NotificationRecipient $recipient, RecipientPreferences $preferences): array
    {
        if (!TenantRef::same($notification->tenant, $recipient->tenant)) {
            throw new TenantMismatchException('The recipient does not belong to the tenant of the notification.');
        }
        $decisions = [];
        foreach ($notification->channels as $channel) {
            $route = $recipient->route($channel);
            if ($this->channels->get($channel) === null) {
                $decisions[] = RouteDecision::skip($channel, 'channel_not_registered');
            } elseif ($route === null) {
                $decisions[] = RouteDecision::skip($channel, 'no_route');
            } elseif ($notification->kind === NotificationKind::OPTIONAL
                && !$preferences->allows($notification->category, $channel, $this->optionalEnabledByDefault)) {
                $decisions[] = RouteDecision::skip($channel, 'disabled_by_preference');
            } else {
                $decisions[] = RouteDecision::deliver($channel, $route);
            }
        }

        return $decisions;
    }
}
