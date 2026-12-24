<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Tests\Support;

use GouveaTech\Notifications\ChannelDelivery;
use GouveaTech\Notifications\ChannelOutcome;
use GouveaTech\Notifications\Contract\NotificationChannelInterface;

/** A custom channel that records every delivery and answers with scripted outcomes (the last one repeats). */
final class ScriptedChannel implements NotificationChannelInterface
{
    /** @var list<ChannelDelivery> */
    public array $deliveries = [];

    /** @var list<ChannelOutcome|\Throwable> */
    private array $script;

    /** @param list<ChannelOutcome|\Throwable> $script */
    public function __construct(private readonly string $name = 'chat', array $script = [])
    {
        $this->script = $script === [] ? [ChannelOutcome::accepted()] : $script;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function send(ChannelDelivery $delivery): ChannelOutcome
    {
        $this->deliveries[] = $delivery;
        $next = count($this->script) > 1 ? array_shift($this->script) : $this->script[0];
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }
}
