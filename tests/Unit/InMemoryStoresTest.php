<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Unit;

use GouveaTech\Notifications\Contract\DeliveryLedgerInterface;
use GouveaTech\Notifications\Contract\InAppStoreInterface;
use GouveaTech\Notifications\Contract\PreferenceStoreInterface;
use GouveaTech\Notifications\Inbox\InMemoryInAppStore;
use GouveaTech\Notifications\Ledger\InMemoryDeliveryLedger;
use GouveaTech\Notifications\Preferences\InMemoryPreferenceStore;
use GouveaTech\Notifications\Tests\Support\StoreContractTestCase;

final class InMemoryStoresTest extends StoreContractTestCase
{
    protected function inboxStore(): InAppStoreInterface
    {
        return new InMemoryInAppStore();
    }

    protected function preferenceStore(): PreferenceStoreInterface
    {
        return new InMemoryPreferenceStore();
    }

    protected function ledger(): DeliveryLedgerInterface
    {
        return new InMemoryDeliveryLedger();
    }
}
