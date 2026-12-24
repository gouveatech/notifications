<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Routing;

/** One channel of one recipient: either a route to deliver to, or the reason it is skipped. */
final class RouteDecision
{
    private function __construct(public readonly string $channel, public readonly ?string $route, public readonly ?string $skipReason)
    {
    }

    public static function deliver(string $channel, string $route): self
    {
        return new self($channel, $route, null);
    }

    public static function skip(string $channel, string $reason): self
    {
        return new self($channel, null, $reason);
    }

    public function isDelivered(): bool
    {
        return $this->skipReason === null;
    }
}
