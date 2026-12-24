<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Integration;

use GouveaTech\Notifications\Tests\Support\Databases;
use GouveaTech\Notifications\Tests\Support\PdoStoreTestCase;
use PDO;

/** The store contract on a real PostgreSQL 17 service (CI). */
final class PgsqlStoresTest extends PdoStoreTestCase
{
    protected function connect(): PDO
    {
        return Databases::service('pgsql');
    }
}
