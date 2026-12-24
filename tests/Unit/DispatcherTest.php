<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Unit;

use Fiber;
use GouveaTech\Multitenant\InMemoryTenantRegistry;
use GouveaTech\Multitenant\Tenant;
use GouveaTech\Multitenant\TenantContext;
use GouveaTech\Multitenant\TenantId;
use GouveaTech\Multitenant\TenantScope;
use GouveaTech\Notifications\ChannelOutcome;
use GouveaTech\Notifications\DeliveryId;
use GouveaTech\Notifications\DeliveryStatus;
use GouveaTech\Notifications\Exception\InvalidNotificationException;
use GouveaTech\Notifications\Exception\TenantMismatchException;
use GouveaTech\Notifications\Integration\Multitenant\ScopeTenantGuard;
use GouveaTech\Notifications\Integration\Multitenant\TenantRefs;
use GouveaTech\Notifications\Ledger\InMemoryDeliveryLedger;
use GouveaTech\Notifications\Ledger\LedgerState;
use GouveaTech\Notifications\Notification;
use GouveaTech\Notifications\NotificationKind;
use GouveaTech\Notifications\NotificationRecipient;
use GouveaTech\Notifications\Observer\NotificationFailed;
use GouveaTech\Notifications\Preferences\InMemoryPreferenceStore;
use GouveaTech\Notifications\TenantRef;
use GouveaTech\Notifications\Tests\Support\Scenario;
use GouveaTech\Notifications\Tests\Support\ScriptedChannel;
use PHPUnit\Framework\TestCase;

final class DispatcherTest extends TestCase
{
    /** @param list<string> $channels */
    private static function notification(array $channels = ['chat', 'push'], ?TenantRef $tenant = null, NotificationKind $kind = NotificationKind::OPTIONAL, string $category = 'orders'): Notification
    {
        return Notification::create('order.shipped', ['order' => 'A-1'], $channels, $tenant, $category, $kind);
    }

    private static function recipient(string $id = 'u1', ?TenantRef $tenant = null): NotificationRecipient
    {
        return NotificationRecipient::create($id, $tenant, 'Ana')->withRoute('chat', 'room-1')->withRoute('push', 'device-1');
    }

    public function testDeliversEveryRecipientOnEveryChannelWithRenderedContent(): void
    {
        $chat = new ScriptedChannel('chat');
        $push = new ScriptedChannel('push');
        $scenario = new Scenario([$chat, $push]);
        $report = $scenario->dispatcher->send(self::notification(), [self::recipient('u1'), self::recipient('u2')]);

        self::assertCount(4, $report->withStatus(DeliveryStatus::ACCEPTED));
        self::assertTrue($report->isSuccessful());
        self::assertCount(2, $chat->deliveries);
        self::assertSame('room-1', $chat->deliveries[0]->route);
        self::assertSame('Pedido A-1 enviado', $chat->deliveries[0]->message->subject);
        self::assertSame('pt-BR', $chat->deliveries[0]->locale);
        self::assertSame(['notification.created', 'notification.dispatched', 'notification.delivered'], array_slice($scenario->observer->names(), 0, 3));
    }

    public function testPartialFailureKeepsEarlierResultsAndClassifiesEachChannel(): void
    {
        $chat = new ScriptedChannel('chat');
        $push = new ScriptedChannel('push', [ChannelOutcome::failed('provider_down', true)]);
        $hook = new ScriptedChannel('hook', [new \RuntimeException('boom after sending')]);
        $scenario = new Scenario([$chat, $push, $hook]);
        $recipient = self::recipient()->withRoute('hook', 'h1');
        $report = $scenario->dispatcher->send(self::notification(['chat', 'push', 'hook']), [$recipient]);

        self::assertSame(['accepted', 'failed', 'uncertain'], array_map(static fn ($r): string => $r->status->value, $report->results));
        self::assertTrue($report->results[1]->retryable);
        self::assertSame('channel_exception', $report->results[2]->reason);
        self::assertTrue($report->hasPartialFailure());
        $failed = array_values(array_filter($scenario->observer->events, static fn ($e): bool => $e instanceof NotificationFailed));
        self::assertCount(2, $failed);
        self::assertFalse($failed[0]->isUncertain());
        self::assertTrue($failed[1]->isUncertain());
    }

    public function testRoutingSkipsUnknownChannelsMissingRoutesAndMissingTemplates(): void
    {
        $scenario = new Scenario([new ScriptedChannel('chat'), new ScriptedChannel('sms')]);
        $scenario->templates->register('order.paid', 'chat', Scenario::template());
        $report = $scenario->dispatcher->send(self::notification(['chat', 'fax', 'sms']), [self::recipient()]);

        self::assertSame(['accepted', 'skipped', 'skipped'], array_map(static fn ($r): string => $r->status->value, $report->results));
        self::assertSame(['accepted', 'channel_not_registered', 'no_route'], array_map(static fn ($r): string => $r->reason, $report->results));

        $paid = Notification::create('order.refunded', ['order' => 'A-1'], ['chat']);
        $result = $scenario->dispatcher->send($paid, [self::recipient()])->results[0];
        self::assertSame([DeliveryStatus::FAILED, 'template_missing', false], [$result->status, $result->reason, $result->retryable]);
    }

    public function testOptionalNotificationsFollowPreferencesAndTransactionalOnesDoNot(): void
    {
        $tenant = TenantRef::integer(1);
        $preferences = new InMemoryPreferenceStore();
        $preferences->set($tenant, 'u1', 'orders', 'chat', false);       // recipient: no order chats
        $preferences->set($tenant, '*', '*', 'push', false);             // tenant default: no push
        $preferences->set($tenant, 'u2', 'orders', 'push', true);        // u2 overrides the tenant default
        $preferences->set(TenantRef::integer(2), 'u1', '*', '*', false); // another tenant's rule must not apply
        $scenario = new Scenario([new ScriptedChannel('chat'), new ScriptedChannel('push')], $preferences);

        $optional = $scenario->dispatcher->send(self::notification(['chat', 'push'], $tenant), [self::recipient('u1', $tenant), self::recipient('u2', $tenant)]);
        self::assertSame(['skipped', 'skipped', 'accepted', 'accepted'], array_map(static fn ($r): string => $r->status->value, $optional->results));
        self::assertSame('disabled_by_preference', $optional->results[0]->reason);

        $transactional = $scenario->dispatcher->send(self::notification(['chat', 'push'], $tenant, NotificationKind::TRANSACTIONAL), [self::recipient('u1', $tenant)]);
        self::assertSame(2, $transactional->count(DeliveryStatus::ACCEPTED));
    }

    public function testPreferredLocaleIsUsedWhenTheRecipientHasNone(): void
    {
        $preferences = new InMemoryPreferenceStore();
        $preferences->setLocale(null, 'u1', 'en-US');
        $chat = new ScriptedChannel('chat');
        (new Scenario([$chat], $preferences))->dispatcher->send(self::notification(['chat']), [self::recipient()]);

        self::assertSame('en-US', $chat->deliveries[0]->locale);
    }

    public function testLedgerPreventsResendingAcceptedAndUncertainDeliveries(): void
    {
        $ledger = new InMemoryDeliveryLedger();
        $chat = new ScriptedChannel('chat', [ChannelOutcome::accepted(), ChannelOutcome::accepted()]);
        $push = new ScriptedChannel('push', [ChannelOutcome::uncertain('timeout'), ChannelOutcome::accepted()]);
        $scenario = new Scenario([$chat, $push], null, $ledger);
        $notification = self::notification();

        $first = $scenario->dispatcher->send($notification, [self::recipient()]);
        $second = $scenario->dispatcher->send($notification, [self::recipient()]);

        self::assertSame(['accepted', 'uncertain'], array_map(static fn ($r): string => $r->status->value, $first->results));
        self::assertSame(['already_delivered', 'previously_uncertain'], array_map(static fn ($r): string => $r->reason, $second->results));
        self::assertCount(1, $chat->deliveries);
        self::assertCount(1, $push->deliveries);

        // An operator who checked that the uncertain delivery never arrived reopens it explicitly.
        self::assertTrue($ledger->reopen(DeliveryId::for($notification, self::recipient(), 'push')));
        self::assertFalse($ledger->reopen(DeliveryId::for($notification, self::recipient(), 'chat')));
        $third = $scenario->dispatcher->send($notification, [self::recipient()]);
        self::assertSame('accepted', $third->results[1]->status->value);
        self::assertCount(2, $push->deliveries);
    }

    public function testLedgerRetriesOnlyFailedDeliveriesAndCountsAttempts(): void
    {
        $ledger = new InMemoryDeliveryLedger();
        $chat = new ScriptedChannel('chat', [ChannelOutcome::failed('down', true), ChannelOutcome::accepted()]);
        $scenario = new Scenario([$chat], null, $ledger);
        $notification = self::notification(['chat']);
        $scenario->dispatcher->send($notification, [self::recipient()]);
        $scenario->dispatcher->send($notification, [self::recipient()]);

        self::assertSame([1, 2], array_map(static fn ($d): int => $d->attempt, $chat->deliveries));
        $entry = $ledger->find(DeliveryId::for($notification, self::recipient(), 'chat'));
        self::assertNotNull($entry);
        self::assertSame(LedgerState::ACCEPTED, $entry->state);
        self::assertSame(2, $entry->attempts);
    }

    public function testClaimHeldByAnotherProcessIsSkippedAndAnExpiredClaimBecomesUncertain(): void
    {
        $ledger = new InMemoryDeliveryLedger();
        $chat = new ScriptedChannel('chat');
        $scenario = new Scenario([$chat], null, $ledger);
        $notification = self::notification(['chat']);
        $deliveryId = DeliveryId::for($notification, self::recipient(), 'chat');
        $claim = $ledger->claim($deliveryId, $scenario->clock->now(), 300); // a "worker" that will die mid-send
        self::assertTrue($claim->claimed());

        $busy = $scenario->dispatcher->send($notification, [self::recipient()])->results[0];
        self::assertSame([DeliveryStatus::SKIPPED, 'in_progress', true], [$busy->status, $busy->reason, $busy->retryable]);

        $scenario->clock->advance(301);
        $interrupted = $scenario->dispatcher->send($notification, [self::recipient()])->results[0];
        self::assertSame([DeliveryStatus::UNCERTAIN, 'interrupted'], [$interrupted->status, $interrupted->reason]);
        self::assertSame([], $chat->deliveries);
        self::assertNotNull($claim->token);
        self::assertFalse($ledger->finish($deliveryId, $claim->token, new \GouveaTech\Notifications\Ledger\LedgerEntry(LedgerState::ACCEPTED), $scenario->clock->now()));
        self::assertStringNotContainsString($claim->token, print_r($claim, true));
    }

    public function testObserverFailuresAreIsolated(): void
    {
        $chat = new ScriptedChannel('chat');
        $scenario = new Scenario([$chat], throwingObserver: true);
        $report = $scenario->dispatcher->send(self::notification(['chat']), [self::recipient()]);

        self::assertTrue($report->isSuccessful());
        self::assertCount(1, $chat->deliveries);
        self::assertSame(['notification.created', 'notification.dispatched', 'notification.delivered'], $scenario->observer->names());
        self::assertSame(3, $scenario->deliverer->observers()->failures());
    }

    public function testRecipientValidationHappensBeforeAnyDelivery(): void
    {
        $chat = new ScriptedChannel('chat');
        $scenario = new Scenario([$chat]);
        $tenant = TenantRef::integer(1);
        try {
            $scenario->dispatcher->send(self::notification(['chat'], $tenant), [self::recipient('u1', $tenant), self::recipient('u2', TenantRef::integer(2))]);
            self::fail('A recipient of another tenant must be refused.');
        } catch (TenantMismatchException) {
            self::assertSame([], $chat->deliveries);
        }
        try {
            $scenario->dispatcher->send(self::notification(['chat']), [self::recipient('u1'), self::recipient('u1')]);
            self::fail('Duplicate recipients must be refused.');
        } catch (InvalidNotificationException) {
            self::assertCount(0, $chat->deliveries);
        }
        $this->expectException(InvalidNotificationException::class);
        $scenario->dispatcher->send(self::notification(['chat']), (static function () {
            for ($i = 0; $i < 101; ++$i) {
                yield self::recipient('u' . $i);
            }
        })());
    }

    public function testScopeGuardRefusesNotificationsOfAnotherTenant(): void
    {
        $scope = new TenantScope();
        $registry = new InMemoryTenantRegistry([new Tenant(TenantId::fromInteger(1)), new Tenant(TenantId::fromInteger(2))]);
        $chat = new ScriptedChannel('chat');
        $scenario = new Scenario([$chat], guard: new ScopeTenantGuard($scope));
        $one = TenantRef::integer(1);

        $report = $scope->run(TenantContext::fromArray(['version' => 1, 'tenant_id' => ['type' => 'integer', 'value' => '1']], $registry),
            fn () => $scenario->dispatcher->send(self::notification(['chat'], $one), [self::recipient('u1', $one)]));
        self::assertTrue($report->isSuccessful());

        foreach ([['2', $one], [null, $one]] as [$scopeTenant, $notificationTenant]) {
            try {
                $send = fn () => $scenario->dispatcher->send(self::notification(['chat'], $notificationTenant), [self::recipient('u1', $notificationTenant)]);
                $scopeTenant === null ? $send() : $scope->run(TenantContext::fromArray(['version' => 1, 'tenant_id' => ['type' => 'integer', 'value' => $scopeTenant]], $registry), $send);
                self::fail('Sending for another tenant must be refused.');
            } catch (TenantMismatchException) {
                self::assertCount(1, $chat->deliveries);
            }
        }
    }

    public function testConcurrentFibersKeepTheirOwnTenant(): void
    {
        $scope = new TenantScope();
        $registry = new InMemoryTenantRegistry([new Tenant(TenantId::fromInteger(1)), new Tenant(TenantId::fromInteger(2))]);
        $chat = new ScriptedChannel('chat');
        $scenario = new Scenario([$chat], guard: new ScopeTenantGuard($scope));
        $reports = [];
        $fibers = [];
        foreach (['1', '2'] as $tenantValue) {
            $fibers[$tenantValue] = new Fiber(function () use ($scope, $registry, $scenario, $tenantValue, &$reports): void {
                $scope->run(TenantContext::fromArray(['version' => 1, 'tenant_id' => ['type' => 'integer', 'value' => $tenantValue]], $registry),
                    function () use ($scope, $scenario, &$reports, $tenantValue): void {
                        Fiber::suspend();
                        $tenant = TenantRefs::fromScope($scope);
                        self::assertNotNull($tenant);
                        self::assertSame($tenantValue, $tenant->value);
                        $reports[$tenantValue] = $scenario->dispatcher->send(self::notification(['chat'], $tenant), [self::recipient('u' . $tenantValue, $tenant)]);
                    });
            });
        }
        $fibers['1']->start();
        $fibers['2']->start();
        $fibers['2']->resume();
        $fibers['1']->resume();

        self::assertTrue($reports['1']->isSuccessful() && $reports['2']->isSuccessful());
        self::assertSame(['u2', 'u1'], array_map(static fn ($d): string => $d->recipient->id, $chat->deliveries));
        self::assertSame(['2', '1'], array_map(static fn ($d): ?string => $d->notification->tenant?->value, $chat->deliveries));
        self::assertNull($scope->current());
    }
}
