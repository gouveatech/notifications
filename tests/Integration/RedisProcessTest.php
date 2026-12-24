<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Integration;

use GouveaTech\Notifications\Tests\Support\ProcessScenarios;

/** The real-process proofs with the queue on Redis 7.4 (CI) and the stores on PostgreSQL 17. */
final class RedisProcessTest extends ProcessScenarios
{
    protected function storeSpec(): string
    {
        return 'pgsql';
    }

    protected function queueKind(): string
    {
        return 'redis';
    }
}
