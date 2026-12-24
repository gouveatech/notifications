<?php

declare(strict_types=1);

namespace GouveaTech\Notifications;

use GouveaTech\Notifications\Contract\NotificationChannelInterface;
use GouveaTech\Notifications\Exception\ConfigurationException;
use GouveaTech\Notifications\Validation\Text;

/** Explicit list of the channels this application delivers through. Names are unique. */
final class ChannelRegistry
{
    /** @var array<string, NotificationChannelInterface> */
    private array $channels = [];

    /** @param iterable<NotificationChannelInterface> $channels */
    public function __construct(iterable $channels = [])
    {
        foreach ($channels as $channel) {
            $this->register($channel);
        }
    }

    public function register(NotificationChannelInterface $channel): self
    {
        $name = Text::name($channel->name(), 'Channel name');
        if (isset($this->channels[$name])) {
            throw new ConfigurationException('A channel with this name is already registered.');
        }
        $this->channels[$name] = $channel;

        return $this;
    }

    public function get(string $name): ?NotificationChannelInterface
    {
        return $this->channels[$name] ?? null;
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->channels);
    }
}
