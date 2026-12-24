<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Support;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use GouveaTech\Notifications\Contract\ClockInterface;

/**
 * The real UTC time moved by a fixed number of seconds, for a worker process that must see claims and leases left by
 * a killed process as expired without the test having to wait for them.
 */
final class OffsetClock implements ClockInterface, \GouveaTech\Queues\Contract\ClockInterface
{
    public function __construct(private readonly int $offsetSeconds = 0)
    {
    }

    public function now(): DateTimeImmutable
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if ($this->offsetSeconds === 0) {
            return $now;
        }
        $interval = new DateInterval('PT' . abs($this->offsetSeconds) . 'S');

        return $this->offsetSeconds > 0 ? $now->add($interval) : $now->sub($interval);
    }
}
