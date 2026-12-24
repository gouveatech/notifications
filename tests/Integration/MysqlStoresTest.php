<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Integration;

use GouveaTech\Notifications\Tests\Support\Databases;
use GouveaTech\Notifications\Tests\Support\PdoStoreTestCase;
use GouveaTech\Notifications\Ledger\ClaimResult;
use GouveaTech\Notifications\Ledger\PdoDeliveryLedger;
use GouveaTech\Notifications\Inbox\InAppNotification;
use GouveaTech\Notifications\Inbox\InboxOwner;
use GouveaTech\Notifications\Inbox\PdoInAppStore;
use GouveaTech\Notifications\NotificationPriority;
use GouveaTech\Notifications\TenantRef;
use DateTimeImmutable;
use PDO;

/** The store contract on a real MySQL 8.4 service (CI). */
final class MysqlStoresTest extends PdoStoreTestCase
{
    protected function connect(): PDO
    {
        return Databases::service('mysql');
    }

    public function testDuplicateClaimWithFoundRowsEnabledDoesNotClaimTheExistingDelivery(): void
    {
        $foundRowsAttribute = class_exists(\Pdo\Mysql::class)
            ? \Pdo\Mysql::ATTR_FOUND_ROWS
            : PDO::MYSQL_ATTR_FOUND_ROWS;
        if (!is_int($foundRowsAttribute)) {
            throw new \LogicException('The PDO MySQL FOUND_ROWS attribute must be an integer.');
        }
        $pdo = Databases::service('mysql', [$foundRowsAttribute => true]);
        $prefix = Databases::prefix();
        Databases::install($pdo, $prefix);
        $ledger = new PdoDeliveryLedger($pdo, $prefix);
        $now = new DateTimeImmutable('2026-01-01T00:00:00Z');
        $id = str_repeat('a1', 16);

        try {
            $first = $ledger->claim($id, $now, 60);
            $duplicate = $ledger->claim($id, $now, 60);

            self::assertSame(ClaimResult::CLAIMED, $first->result);
            self::assertNotNull($first->token);
            self::assertSame(ClaimResult::BUSY, $duplicate->result);
            self::assertNull($duplicate->token);
            self::assertSame(1, $ledger->find($id)?->attempts);
            self::assertTrue($ledger->finish($id, $first->token, new \GouveaTech\Notifications\Ledger\LedgerEntry(\GouveaTech\Notifications\Ledger\LedgerState::ACCEPTED), $now));
            self::assertSame(ClaimResult::ALREADY_ACCEPTED, $ledger->claim($id, $now, 60)->result);

            $inbox = new PdoInAppStore($pdo, $prefix);
            $owner = new InboxOwner(TenantRef::integer(1), 'u1');
            $item = new InAppNotification(str_repeat('b', 32), $owner, '0f1e2d3c-4b5a-4968-8776-5a4b3c2d1e0f', 'order.shipped', 'orders',
                NotificationPriority::NORMAL, 'Pedido enviado', 'Texto sintetico', null, [], $now);
            self::assertTrue($inbox->add($item));
            self::assertFalse($inbox->add($item));
        } finally {
            Databases::drop($pdo, $prefix);
        }
    }
}
