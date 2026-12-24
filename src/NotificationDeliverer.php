<?php

declare(strict_types=1);

namespace GouveaTech\Notifications;

use GouveaTech\Notifications\Clock\SystemClock;
use GouveaTech\Notifications\Contract\ClockInterface;
use GouveaTech\Notifications\Contract\DeliveryLedgerInterface;
use GouveaTech\Notifications\Contract\NotificationPreferencesInterface;
use GouveaTech\Notifications\Contract\TenantGuardInterface;
use GouveaTech\Notifications\Exception\ConfigurationException;
use GouveaTech\Notifications\Exception\StoreException;
use GouveaTech\Notifications\Exception\TemplateException;
use GouveaTech\Notifications\Ledger\ClaimResult;
use GouveaTech\Notifications\Ledger\LedgerEntry;
use GouveaTech\Notifications\Observer\NotificationDelivered;
use GouveaTech\Notifications\Observer\NotificationDispatched;
use GouveaTech\Notifications\Observer\NotificationFailed;
use GouveaTech\Notifications\Observer\NotificationSkipped;
use GouveaTech\Notifications\Observer\ObserverDispatcher;
use GouveaTech\Notifications\Preferences\RecipientPreferences;
use GouveaTech\Notifications\Routing\NotificationRouter;
use GouveaTech\Notifications\Routing\RouteDecision;
use GouveaTech\Notifications\Template\TemplateRegistry;
use GouveaTech\Notifications\Template\TemplateRequest;

/**
 * Delivers one notification to one recipient on one channel, the step shared by the synchronous dispatcher and
 * the queue handler: render the registered template in the recipient's locale, claim the delivery in the ledger,
 * make one channel attempt, record the outcome and notify the observers.
 *
 * Without a ledger every call sends. With a ledger, a delivery that was accepted before is skipped, one that is
 * uncertain is not sent again, one another process is sending is skipped as "in_progress" (retryable), and only a
 * failed one is attempted again. Each step is isolated: an exception from the channel becomes UNCERTAIN (it may
 * have sent), a ledger error before sending becomes a retryable failure, a ledger error after sending keeps the
 * channel's result (the claim then expires and is recorded as uncertain, never resent).
 *
 * The locale is the recipient's, else the preferred locale from the preferences, else the first fallback.
 */
final class NotificationDeliverer
{
    private readonly NotificationRouter $router;

    private readonly ObserverDispatcher $observers;

    private readonly ClockInterface $clock;

    /** @var list<string> */
    private readonly array $fallbackLocales;

    /** @param list<string> $fallbackLocales */
    public function __construct(
        private readonly ChannelRegistry $channels,
        private readonly TemplateRegistry $templates,
        private readonly ?NotificationPreferencesInterface $preferences = null,
        private readonly ?DeliveryLedgerInterface $ledger = null,
        ?ObserverDispatcher $observers = null,
        ?ClockInterface $clock = null,
        array $fallbackLocales = ['en'],
        private readonly int $claimSeconds = 300,
        bool $optionalEnabledByDefault = true,
        private readonly ?TenantGuardInterface $tenantGuard = null,
    ) {
        if ($fallbackLocales === []) {
            throw new ConfigurationException('At least one fallback locale is required.');
        }
        $this->fallbackLocales = array_map(static fn (string $locale): string => Locale::normalize($locale), $fallbackLocales);
        if ($claimSeconds < 30 || $claimSeconds > 86_400) {
            throw new ConfigurationException('The delivery claim must last between 30 seconds and 24 hours, longer than any channel timeout.');
        }
        $this->router = new NotificationRouter($channels, $optionalEnabledByDefault);
        $this->observers = $observers ?? new ObserverDispatcher();
        $this->clock = $clock ?? new SystemClock();
    }

    public function observers(): ObserverDispatcher
    {
        return $this->observers;
    }

    public function clock(): ClockInterface
    {
        return $this->clock;
    }

    public function hasLedger(): bool
    {
        return $this->ledger !== null;
    }

    /** Throws TenantMismatchException when the notification's tenant is not the tenant in scope. */
    public function guard(Notification $notification): void
    {
        $this->tenantGuard?->assertTenant($notification->tenant);
    }

    public function preferencesFor(Notification $notification, NotificationRecipient $recipient): RecipientPreferences
    {
        return $this->preferences?->forRecipient($notification->tenant, $recipient->id) ?? RecipientPreferences::none();
    }

    /** @return list<RouteDecision> */
    public function route(Notification $notification, NotificationRecipient $recipient, RecipientPreferences $preferences): array
    {
        return $this->router->route($notification, $recipient, $preferences);
    }

    /** Records and reports a channel the router skipped. */
    public function skip(Notification $notification, NotificationRecipient $recipient, RouteDecision $decision): NotificationResult
    {
        $result = NotificationResult::skipped($notification->id, DeliveryId::for($notification, $recipient, $decision->channel), $recipient->id,
            $decision->channel, $decision->skipReason ?? 'skipped');
        $this->report($notification, $result);

        return $result;
    }

    public function deliver(Notification $notification, NotificationRecipient $recipient, string $channelName, string $route, RecipientPreferences $preferences, int $attempt = 1): NotificationResult
    {
        $deliveryId = DeliveryId::for($notification, $recipient, $channelName);
        $result = $this->attempt($notification, $recipient, $channelName, $route, $preferences, $attempt, $deliveryId);
        $this->report($notification, $result);

        return $result;
    }

    private function attempt(Notification $notification, NotificationRecipient $recipient, string $channelName, string $route, RecipientPreferences $preferences, int $attempt, string $deliveryId): NotificationResult
    {
        $result = static fn (ChannelOutcome $outcome): NotificationResult => NotificationResult::fromOutcome($notification->id, $deliveryId, $recipient->id, $channelName, $outcome);
        $channel = $this->channels->get($channelName);
        if ($channel === null) {
            return NotificationResult::skipped($notification->id, $deliveryId, $recipient->id, $channelName, 'channel_not_registered');
        }
        $locale = $recipient->locale ?? $preferences->locale ?? $this->fallbackLocales[0];
        $template = $this->templates->find($notification->type, $channelName);
        if ($template === null) {
            return $result(ChannelOutcome::failed('template_missing', false));
        }
        try {
            $message = $template->render(new TemplateRequest($notification, $recipient, $channelName, $locale));
        } catch (TemplateException) {
            return $result(ChannelOutcome::failed('template_invalid', false));
        }

        $token = null;
        if ($this->ledger !== null) {
            try {
                $claim = $this->ledger->claim($deliveryId, $this->clock->now(), $this->claimSeconds);
            } catch (StoreException) {
                return $result(ChannelOutcome::failed('ledger_unavailable', true));
            }
            switch ($claim->result) {
                case ClaimResult::ALREADY_ACCEPTED:
                    return NotificationResult::skipped($notification->id, $deliveryId, $recipient->id, $channelName, 'already_delivered');
                case ClaimResult::BUSY:
                    return NotificationResult::skipped($notification->id, $deliveryId, $recipient->id, $channelName, 'in_progress', true);
                case ClaimResult::UNCERTAIN:
                    return $result(ChannelOutcome::uncertain('previously_uncertain'));
                case ClaimResult::INTERRUPTED:
                    return $result(ChannelOutcome::uncertain('interrupted'));
                case ClaimResult::CLAIMED:
                    $token = $claim->token;
                    $attempt = max($attempt, $claim->attempt);
                    break;
            }
        }

        $this->observers->dispatch(new NotificationDispatched($notification->id, $notification->tenant, $notification->type, $this->clock->now(),
            $deliveryId, $recipient->id, $channelName, false, null, $attempt));
        try {
            $outcome = $channel->send(new ChannelDelivery($notification, $recipient, $channelName, $route, $message, $locale, $deliveryId, $attempt));
        } catch (\Throwable) {
            $outcome = ChannelOutcome::uncertain('channel_exception');
        }
        if ($this->ledger !== null && $token !== null) {
            try {
                $this->ledger->finish($deliveryId, $token, LedgerEntry::fromOutcome($outcome), $this->clock->now());
            } catch (StoreException) {
                // The claim stays "sending" and expires: the next claim records it as uncertain instead of resending.
            }
        }

        return $result($outcome);
    }

    private function report(Notification $notification, NotificationResult $result): void
    {
        $now = $this->clock->now();
        $event = match ($result->status) {
            DeliveryStatus::ACCEPTED => new NotificationDelivered($notification->id, $notification->tenant, $notification->type, $now, $result),
            DeliveryStatus::SKIPPED => new NotificationSkipped($notification->id, $notification->tenant, $notification->type, $now, $result),
            default => new NotificationFailed($notification->id, $notification->tenant, $notification->type, $now, $result),
        };
        $this->observers->dispatch($event);
    }
}
