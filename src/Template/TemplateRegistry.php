<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Template;

use GouveaTech\Notifications\Contract\NotificationTemplateInterface;
use GouveaTech\Notifications\Exception\ConfigurationException;
use GouveaTech\Notifications\Validation\Text;

/**
 * Explicit map of (notification type, channel) to template. A template registered for channel "*" serves every
 * channel of that type that has no template of its own.
 */
final class TemplateRegistry
{
    /** @var array<string, array<string, NotificationTemplateInterface>> */
    private array $templates = [];

    public function register(string $type, string $channel, NotificationTemplateInterface $template): self
    {
        Text::name($type, 'Notification type');
        if ($channel !== '*') {
            Text::name($channel, 'Channel name');
        }
        if (isset($this->templates[$type][$channel])) {
            throw new ConfigurationException('A template is already registered for this notification type and channel.');
        }
        $this->templates[$type][$channel] = $template;

        return $this;
    }

    public function find(string $type, string $channel): ?NotificationTemplateInterface
    {
        return $this->templates[$type][$channel] ?? $this->templates[$type]['*'] ?? null;
    }
}
