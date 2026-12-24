<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Support;

use DateTimeImmutable;
use GouveaTech\Notifications\Contract\DeliveryLedgerInterface;
use GouveaTech\Notifications\Contract\InAppStoreInterface;
use GouveaTech\Notifications\Contract\PreferenceStoreInterface;
use GouveaTech\Notifications\Exception\InboxAccessDeniedException;
use GouveaTech\Notifications\Exception\InvalidNotificationException;
use GouveaTech\Notifications\Inbox\InAppNotification;
use GouveaTech\Notifications\Inbox\Inbox;
use GouveaTech\Notifications\Inbox\InboxAccessPolicyInterface;
use GouveaTech\Notifications\Inbox\InboxAction;
use GouveaTech\Notifications\Inbox\InboxActor;
use GouveaTech\Notifications\Inbox\InboxCursor;
use GouveaTech\Notifications\Inbox\InboxFilter;
use GouveaTech\Notifications\Inbox\InboxOwner;
use GouveaTech\Notifications\Inbox\InboxQuery;
use GouveaTech\Notifications\Ledger\ClaimResult;
use GouveaTech\Notifications\Ledger\LedgerEntry;
use GouveaTech\Notifications\Ledger\LedgerState;
use GouveaTech\Notifications\NotificationPriority;
use GouveaTech\Notifications\Observer\ObserverDispatcher;
use GouveaTech\Notifications\TenantRef;
use PHPUnit\Framework\TestCase;

/**
 * The same scenarios for every store implementation: in memory, SQLite, and real MySQL and PostgreSQL in the
 * integration suite. A store that passes them keeps inboxes, preferences and ledger entries isolated by tenant and
 * recipient, paginates without gaps or repeats and makes ledger transitions with the token rules.
 */
abstract class StoreContractTestCase extends TestCase
{
    abstract protected function inboxStore(): InAppStoreInterface;

    abstract protected function preferenceStore(): PreferenceStoreInterface;

    abstract protected function ledger(): DeliveryLedgerInterface;

    protected static function at(int $seconds): DateTimeImmutable
    {
        return (new DateTimeImmutable('2026-12-24 12:00:00.000', new \DateTimeZone('UTC')))->add(new \DateInterval('PT' . $seconds . 'S'));
    }

    protected static function item(string $id, InboxOwner $owner, int $createdAt, string $category = 'orders', ?int $expiresAt = null): InAppNotification
    {
        return new InAppNotification(self::id($id), $owner, '0f1e2d3c-4b5a-4968-8776-5a4b3c2d1e0f', 'order.shipped', $category,
            NotificationPriority::HIGH, 'Pedido ' . $id . ' "enviado" <b>', "Linha 1\nLinha 2 ção", '/pedidos/' . $id, ['order' => $id, 'nested' => ['n' => 1]],
            self::at($createdAt), null, null, $expiresAt === null ? null : self::at($expiresAt));
    }

    protected static function id(string $name): string
    {
        return str_pad(bin2hex($name), 32, '0', STR_PAD_LEFT);
    }

    public function testInboxStoresOnceAndReadsBackExactly(): void
    {
        $store = $this->inboxStore();
        $owner = new InboxOwner(TenantRef::integer(1), 'Ana');
        $item = self::item('a1', $owner, 0);

        self::assertTrue($store->add($item));
        self::assertFalse($store->add($item));
        $found = $store->find($owner, $item->id, self::at(1));
        self::assertNotNull($found);
        self::assertSame([$item->id, $item->title, $item->body, $item->actionUrl, $item->data, $item->priority, $item->createdAt->format('Uv')],
            [$found->id, $found->title, $found->body, $found->actionUrl, $found->data, $found->priority, $found->createdAt->format('Uv')]);
        self::assertSame(1, $store->unreadCount($owner, self::at(1)));
    }

    public function testInboxIsolatesTenantsAndRecipientsIncludingCase(): void
    {
        $store = $this->inboxStore();
        $ana = new InboxOwner(TenantRef::integer(1), 'Ana');
        $store->add(self::item('a1', $ana, 0));
        $intruders = [new InboxOwner(TenantRef::integer(2), 'Ana'), new InboxOwner(TenantRef::text('1'), 'Ana'), new InboxOwner(null, 'Ana'),
            new InboxOwner(TenantRef::integer(1), 'ana'), new InboxOwner(TenantRef::integer(1), 'Bia')];
        $id = self::item('a1', $ana, 0)->id;
        foreach ($intruders as $intruder) {
            self::assertNull($store->find($intruder, $id, self::at(1)));
            self::assertSame([], $store->page($intruder, new InboxQuery(), self::at(1))->items);
            self::assertSame(0, $store->unreadCount($intruder, self::at(1)));
            self::assertFalse($store->markRead($intruder, $id, self::at(1)));
            self::assertSame(0, $store->markAllRead($intruder, self::at(1)));
            self::assertFalse($store->archive($intruder, $id, self::at(1)));
            self::assertFalse($store->delete($intruder, $id));
            self::assertSame(0, $store->deleteAll($intruder));
        }
        self::assertNotNull($store->find($ana, $id, self::at(1)));
        self::assertSame(1, $store->unreadCount($ana, self::at(1)));
    }

    public function testKeysetPaginationHasNoGapsOrRepeatsAndFilters(): void
    {
        $store = $this->inboxStore();
        $owner = new InboxOwner(TenantRef::text('acme'), 'u1');
        for ($i = 1; $i <= 25; ++$i) {
            $store->add(self::item(sprintf('p%02d', $i), $owner, intdiv($i, 2), $i % 5 === 0 ? 'billing' : 'orders')); // equal timestamps on purpose
        }
        $seen = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $store->page($owner, new InboxQuery(InboxFilter::ACTIVE, 10, $cursor), self::at(100));
            foreach ($page->items as $item) {
                $seen[] = $item->id;
            }
            $cursor = $page->nextCursor;
            ++$pages;
        } while ($cursor !== null);
        self::assertSame(3, $pages);
        self::assertCount(25, $seen);
        self::assertCount(25, array_unique($seen));
        self::assertSame(self::id('p25'), $seen[0]);
        self::assertSame(self::id('p01'), $seen[24]);

        self::assertCount(5, $store->page($owner, new InboxQuery(InboxFilter::ACTIVE, 100, null, 'billing'), self::at(100))->items);
        $first = $seen[0];
        self::assertTrue($store->markRead($owner, $first, self::at(100)));
        self::assertFalse($store->markRead($owner, $first, self::at(101)));
        self::assertCount(24, $store->page($owner, new InboxQuery(InboxFilter::UNREAD, 100), self::at(100))->items);
        self::assertTrue($store->archive($owner, $seen[1], self::at(100)));
        self::assertFalse($store->archive($owner, $seen[1], self::at(100)));
        self::assertSame([$seen[1]], array_map(static fn ($i): string => $i->id, $store->page($owner, new InboxQuery(InboxFilter::ARCHIVED), self::at(100))->items));
        self::assertCount(24, $store->page($owner, new InboxQuery(InboxFilter::ACTIVE, 100), self::at(100))->items);
        self::assertSame(23, $store->unreadCount($owner, self::at(100)));
        self::assertSame(23, $store->markAllRead($owner, self::at(100)));
        self::assertSame(0, $store->markAllRead($owner, self::at(100)));
        self::assertTrue($store->unarchive($owner, $seen[1], self::at(100)));
        self::assertSame(1, $store->unreadCount($owner, self::at(100)));
    }

    public function testForgedCursorsAreRefusedOrStayInsideTheInbox(): void
    {
        $store = $this->inboxStore();
        $ana = new InboxOwner(null, 'ana');
        $bia = new InboxOwner(null, 'bia');
        $store->add(self::item('b1', $bia, 10));
        $forged = InboxCursor::encode(9_999_999_999_999, str_repeat('f', 32));
        self::assertSame([], $store->page($ana, new InboxQuery(InboxFilter::ACTIVE, 10, $forged), self::at(20))->items);
        $this->expectException(InvalidNotificationException::class);
        new InboxQuery(InboxFilter::ACTIVE, 10, "1' OR '1'='1");
    }

    public function testExpiryRetentionAndControlledDeletion(): void
    {
        $store = $this->inboxStore();
        $owner = new InboxOwner(TenantRef::integer(9), 'u1');
        $store->add(self::item('e1', $owner, 0, 'orders', 60));
        $store->add(self::item('e2', $owner, 0, 'orders', 600));
        $store->add(self::item('e3', $owner, 0));
        $store->add(self::item('x1', new InboxOwner(TenantRef::integer(8), 'u1'), 0, 'orders', 60));

        self::assertSame(2, $store->unreadCount($owner, self::at(61)));
        self::assertNull($store->find($owner, self::item('e1', $owner, 0)->id, self::at(61)));
        self::assertSame(2, $store->purgeExpired(self::at(61), 1000));
        self::assertSame(0, $store->purgeExpired(self::at(61), 1000));
        self::assertTrue($store->archive($owner, self::item('e3', $owner, 0)->id, self::at(100)));
        self::assertSame(0, $store->purgeArchivedBefore(self::at(99)));
        self::assertSame(1, $store->purgeArchivedBefore(self::at(100)));
        self::assertTrue($store->delete($owner, self::item('e2', $owner, 0)->id));
        self::assertFalse($store->delete($owner, self::item('e2', $owner, 0)->id));
        $store->add(self::item('d1', $owner, 0));
        $store->add(self::item('d2', $owner, 0));
        self::assertSame(2, $store->deleteAll($owner));
    }

    public function testInboxServiceAuthorizesEveryOperationAndEmitsEvents(): void
    {
        $store = $this->inboxStore();
        $observer = new RecordingObserver();
        $clock = new FixedClock();
        $inbox = new Inbox($store, null, new ObserverDispatcher([$observer]), $clock);
        $tenant = TenantRef::integer(1);
        $ana = new InboxActor($tenant, 'ana');
        $item = self::item('s1', $ana->ownInbox(), 0);
        $store->add($item);

        self::assertSame(1, $inbox->unreadCount($ana));
        self::assertTrue($inbox->markRead($ana, $item->id));
        self::assertTrue($inbox->archive($ana, $item->id));
        self::assertSame(['notification.read', 'notification.archived'], $observer->names());
        self::assertNull($inbox->find($ana, str_repeat('0', 32)));

        foreach ([new InboxActor($tenant, 'bia'), new InboxActor(TenantRef::integer(2), 'ana')] as $intruder) {
            foreach ([
                static fn () => $inbox->page($intruder, new InboxQuery(), $ana->ownInbox()),
                static fn () => $inbox->markRead($intruder, $item->id, $ana->ownInbox()),
                static fn () => $inbox->delete($intruder, $item->id, $ana->ownInbox()),
            ] as $operation) {
                try {
                    $operation();
                    self::fail('Another actor must not use this inbox.');
                } catch (InboxAccessDeniedException) {
                    self::assertNotNull($store->find($ana->ownInbox(), $item->id, $clock->now()));
                }
            }
        }

        $support = new class () implements InboxAccessPolicyInterface {
            public function allows(InboxActor $actor, InboxOwner $owner, InboxAction $action): bool
            {
                return $actor->subjectId === 'support' && \GouveaTech\Notifications\TenantRef::same($actor->tenant, $owner->tenant) && $action === InboxAction::READ;
            }
        };
        $delegated = new Inbox($store, $support, null, $clock);
        self::assertSame(1, count($delegated->page(new InboxActor($tenant, 'support'), new InboxQuery(InboxFilter::ARCHIVED), $ana->ownInbox())->items));
        $this->expectException(InboxAccessDeniedException::class);
        $delegated->delete(new InboxActor($tenant, 'support'), $item->id, $ana->ownInbox());
    }

    public function testPreferencesAreKeyedByTenantAndRecipient(): void
    {
        $store = $this->preferenceStore();
        $one = TenantRef::integer(1);
        $store->set($one, 'u1', 'orders', 'mail', false);
        $store->set($one, 'u1', 'orders', 'mail', true);   // upsert
        $store->set($one, 'u1', '*', 'webhook', false);
        $store->set($one, '*', 'billing', '*', false);
        $store->set(TenantRef::integer(2), 'u1', '*', '*', false);
        $store->setLocale($one, 'u1', 'pt_br');

        $u1 = $store->forRecipient($one, 'u1');
        self::assertTrue($u1->allows('orders', 'mail'));
        self::assertFalse($u1->allows('orders', 'webhook'));
        self::assertFalse($u1->allows('billing', 'in_app'));
        self::assertTrue($u1->allows('security', 'in_app'));
        self::assertSame('pt-BR', $u1->locale);
        self::assertTrue($store->forRecipient(TenantRef::integer(3), 'u1')->allows('orders', 'mail'));
        self::assertFalse($store->forRecipient(TenantRef::integer(2), 'u1')->allows('orders', 'mail'));
        self::assertNull($store->forRecipient(TenantRef::integer(2), 'u1')->locale);
        self::assertTrue($store->forRecipient($one, 'U1')->allows('billing', 'mail') === false); // tenant default still applies
        self::assertSame([], $store->forRecipient($one, 'U1')->rules());

        $store->remove($one, 'u1', '*', 'webhook');
        $store->setLocale($one, 'u1', null);
        self::assertTrue($store->forRecipient($one, 'u1')->allows('orders', 'webhook'));
        self::assertNull($store->forRecipient($one, 'u1')->locale);
        $this->expectException(InvalidNotificationException::class);
        $store->set($one, 'u1', "orders' OR 1=1 --", 'mail', true);
    }

    public function testLedgerTransitionsFollowTheTokenRules(): void
    {
        $ledger = $this->ledger();
        $id = str_repeat('a', 32);
        $claim = $ledger->claim($id, self::at(0), 60);
        self::assertSame(ClaimResult::CLAIMED, $claim->result);
        self::assertSame(1, $claim->attempt);
        self::assertSame(ClaimResult::BUSY, $ledger->claim($id, self::at(59), 60)->result);
        self::assertNotNull($claim->token);
        self::assertFalse($ledger->finish($id, str_repeat('b', 32), new LedgerEntry(LedgerState::ACCEPTED), self::at(1)));
        self::assertTrue($ledger->finish($id, $claim->token, new LedgerEntry(LedgerState::FAILED, 'smtp_temporary'), self::at(1)));
        self::assertFalse($ledger->finish($id, $claim->token, new LedgerEntry(LedgerState::ACCEPTED), self::at(1)));

        $retry = $ledger->claim($id, self::at(2), 60);
        self::assertSame([ClaimResult::CLAIMED, 2], [$retry->result, $retry->attempt]);
        self::assertNotNull($retry->token);
        self::assertTrue($ledger->finish($id, $retry->token, new LedgerEntry(LedgerState::ACCEPTED, 'smtp_accepted', '<x@example.org>'), self::at(3)));
        self::assertSame(ClaimResult::ALREADY_ACCEPTED, $ledger->claim($id, self::at(4), 60)->result);
        self::assertFalse($ledger->reopen($id));
        $entry = $ledger->find($id);
        self::assertNotNull($entry);
        self::assertSame([LedgerState::ACCEPTED, 'smtp_accepted', '<x@example.org>', 2], [$entry->state, $entry->reason, $entry->reference, $entry->attempts]);

        $crashed = str_repeat('c', 32);
        self::assertTrue($ledger->claim($crashed, self::at(0), 60)->claimed());
        self::assertSame(ClaimResult::INTERRUPTED, $ledger->claim($crashed, self::at(61), 60)->result);
        self::assertSame(ClaimResult::UNCERTAIN, $ledger->claim($crashed, self::at(62), 60)->result);
        self::assertSame('interrupted', $ledger->find($crashed)?->reason);
        self::assertTrue($ledger->reopen($crashed));
        self::assertNull($ledger->find($crashed));
        self::assertTrue($ledger->claim($crashed, self::at(63), 60)->claimed());

        $this->expectException(InvalidNotificationException::class);
        $ledger->claim("x' OR '1'='1", self::at(0), 60);
    }
}
