<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Support;

use GouveaTech\Notifications\Contract\DeliveryLedgerInterface;
use GouveaTech\Notifications\Contract\InAppStoreInterface;
use GouveaTech\Notifications\Contract\PreferenceStoreInterface;
use GouveaTech\Notifications\Inbox\PdoInAppStore;
use GouveaTech\Notifications\Ledger\PdoDeliveryLedger;
use GouveaTech\Notifications\Preferences\PdoPreferenceStore;
use PDO;

/** The store scenarios on a real PDO database, with tables created by PdoNotificationSchema under a random prefix. */
abstract class PdoStoreTestCase extends StoreContractTestCase
{
    protected PDO $pdo;

    protected string $prefix;

    abstract protected function connect(): PDO;

    protected function setUp(): void
    {
        $this->pdo = $this->connect();
        $this->prefix = Databases::prefix();
        Databases::install($this->pdo, $this->prefix);
        Databases::install($this->pdo, $this->prefix); // the migration is idempotent
    }

    protected function tearDown(): void
    {
        Databases::drop($this->pdo, $this->prefix);
    }

    protected function inboxStore(): InAppStoreInterface
    {
        return new PdoInAppStore($this->pdo, $this->prefix);
    }

    protected function preferenceStore(): PreferenceStoreInterface
    {
        return new PdoPreferenceStore($this->pdo, $this->prefix, new FixedClock());
    }

    protected function ledger(): DeliveryLedgerInterface
    {
        return new PdoDeliveryLedger($this->pdo, $this->prefix);
    }
}
