<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Support;

use DateTimeImmutable;
use DateTimeZone;
use GouveaTech\Notifications\Contract\ClockInterface;

/** One clock for the notification services and the queue, so tests move both together. */
final class FixedClock implements ClockInterface, \GouveaTech\Queues\Contract\ClockInterface
{
    private DateTimeImmutable $now;

    public function __construct(string $time = '2026-12-24 12:00:00.000')
    {
        $this->now = new DateTimeImmutable($time, new DateTimeZone('UTC'));
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function advance(int $seconds): void
    {
        $this->now = $this->now->add(new \DateInterval('PT' . $seconds . 'S'));
    }
}
