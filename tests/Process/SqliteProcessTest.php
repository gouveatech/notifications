<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Process;

use GouveaTech\Notifications\Tests\Support\ProcessScenarios;

/** The real-process proofs on a SQLite file shared by the test and every child process. */
final class SqliteProcessTest extends ProcessScenarios
{
    protected function storeSpec(): string
    {
        return 'sqlite:' . $this->dir . '/notifications.sqlite';
    }
}
