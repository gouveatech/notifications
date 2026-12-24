<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Unit;

use GouveaTech\Notifications\Exception\ConfigurationException;
use GouveaTech\Notifications\Exception\StoreException;
use GouveaTech\Notifications\Inbox\InboxOwner;
use GouveaTech\Notifications\Inbox\InboxQuery;
use GouveaTech\Notifications\Inbox\PdoInAppStore;
use GouveaTech\Notifications\Persistence\PdoNotificationSchema;
use GouveaTech\Notifications\Tests\Support\Databases;
use GouveaTech\Notifications\Tests\Support\PdoStoreTestCase;
use PDO;

final class SqliteStoresTest extends PdoStoreTestCase
{
    protected function connect(): PDO
    {
        return Databases::sqlite();
    }

    public function testStoresNeverCreateTablesByThemselves(): void
    {
        $store = new PdoInAppStore(Databases::sqlite(), 'missing_');
        $this->expectException(StoreException::class);
        $store->page(new InboxOwner(null, 'u1'), new InboxQuery(), self::at(0));
    }

    public function testDriverErrorsDoNotLeakParameters(): void
    {
        try {
            (new PdoInAppStore(Databases::sqlite(), 'missing_'))->find(new InboxOwner(null, 'secret-recipient'), str_repeat('a', 32), self::at(0));
            self::fail('A missing table must fail.');
        } catch (StoreException $e) {
            self::assertStringNotContainsString('secret-recipient', $e->getMessage());
        }
    }

    public function testListingUsesTheIndex(): void
    {
        $plan = $this->pdo->query('EXPLAIN QUERY PLAN SELECT id FROM ' . $this->prefix . 'inbox WHERE tenant_key = \'none\' AND recipient_id = \'u1\''
            . ' AND archived_at IS NULL ORDER BY created_at DESC, id DESC LIMIT 21');
        self::assertNotFalse($plan);
        self::assertStringContainsString($this->prefix . 'inbox_listing', json_encode($plan->fetchAll(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR));
    }

    public function testSchemaStatementsForEveryDriverAndRefusedConfigurations(): void
    {
        foreach (['sqlite', 'mysql', 'pgsql'] as $driver) {
            $statements = PdoNotificationSchema::statements($driver, 'app_');
            self::assertStringContainsString('CREATE TABLE IF NOT EXISTS app_inbox', $statements[0]);
            self::assertSame($driver === 'mysql', str_contains($statements[0], 'utf8mb4_bin'));
            self::assertSame($driver === 'mysql', str_contains($statements[0], 'INDEX app_inbox_listing'));
        }
        try {
            new PdoInAppStore(Databases::sqlite(), 'x; DROP TABLE y');
            self::fail('A hostile prefix must be refused.');
        } catch (ConfigurationException) {
            $this->addToAssertionCount(1);
        }
        $silent = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $this->expectException(ConfigurationException::class);
        new PdoInAppStore($silent);
    }
}
