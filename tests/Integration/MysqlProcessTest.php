<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Integration;

use GouveaTech\Notifications\Tests\Support\ProcessScenarios;

/** The real-process proofs with the stores and the PDO queue on MySQL 8.4 (CI). */
final class MysqlProcessTest extends ProcessScenarios
{
    protected function storeSpec(): string
    {
        return 'mysql';
    }
}
