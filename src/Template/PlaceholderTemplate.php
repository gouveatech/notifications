<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Template;

use GouveaTech\Notifications\Contract\NotificationTemplateInterface;
use GouveaTech\Notifications\Exception\InvalidNotificationException;
use GouveaTech\Notifications\Exception\TemplateException;
use GouveaTech\Notifications\NotificationMessage;
use GouveaTech\Notifications\Security\ActionLinkPolicy;

/**
 * A logic-free template: text with {{ name }} placeholders and nothing else. No expressions, filters, loops,
 * includes or code. A placeholder names a key of the notification data ("order", or "order.number" for a nested
 * key) or a recipient field ("recipient.name", "recipient.id"); its value must be a string, number or boolean.
 *
 * Substitution is a single pass over the template, so a value that itself contains "{{ secret }}" stays literal
 * text and can never pull in other data. Each part is encoded for where it goes: HTML values are escaped, action
 * link values are URL-encoded and the final link is checked by the ActionLinkPolicy, the subject refuses line
 * breaks. A missing variable or a value that is not scalar throws TemplateException instead of rendering a gap.
 */
final class PlaceholderTemplate implements NotificationTemplateInterface
{
    private const PLACEHOLDER = '/\{\{\s*([A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z0-9_]+){0,4})\s*\}\}/';

    private readonly ActionLinkPolicy $links;

    /** @param list<string>|null $dataKeys notification data keys copied into the message data (null: all of them) */
    public function __construct(
        private readonly string $subject,
        private readonly string $text,
        private readonly ?string $html = null,
        private readonly ?string $actionUrl = null,
        ?ActionLinkPolicy $links = null,
        private readonly ?array $dataKeys = null,
    ) {
        foreach (['subject' => $subject, 'text' => $text, 'html' => $html, 'action URL' => $actionUrl] as $part => $template) {
            if ($template === null) {
                continue;
            }
            $stripped = preg_replace(self::PLACEHOLDER, '', $template);
            if (!is_string($stripped) || str_contains($stripped, '{{') || str_contains($stripped, '}}')) {
                throw new TemplateException('The template ' . $part . ' contains a malformed placeholder.');
            }
        }
        $this->links = $links ?? ActionLinkPolicy::relativeOnly();
    }

    public function render(TemplateRequest $request): NotificationMessage
    {
        $variables = $request->notification->data + ['recipient' => ['id' => $request->recipient->id, 'name' => $request->recipient->name]];
        $plain = static fn (string $value): string => $value;
        $subject = self::fill($this->subject, $variables, $plain);
        $text = self::fill($this->text, $variables, $plain);
        $html = $this->html === null ? null
            : self::fill($this->html, $variables, static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'));
        $action = null;
        if ($this->actionUrl !== null) {
            try {
                $action = $this->links->validate(self::fill($this->actionUrl, $variables, static fn (string $value): string => rawurlencode($value)));
            } catch (InvalidNotificationException $e) {
                throw new TemplateException('The rendered action link is not allowed.', 0, $e);
            }
        }
        $data = [];
        foreach ($this->dataKeys ?? array_keys($request->notification->data) as $key) {
            if (array_key_exists($key, $request->notification->data)) {
                $data[$key] = $request->notification->data[$key];
            }
        }
        try {
            return new NotificationMessage($subject, $text, $html, $action, $data);
        } catch (InvalidNotificationException $e) {
            throw new TemplateException('The rendered message is invalid: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @param array<string, mixed>     $variables
     * @param \Closure(string): string $encode
     */
    private static function fill(string $template, array $variables, \Closure $encode): string
    {
        $result = preg_replace_callback(self::PLACEHOLDER, static function (array $match) use ($variables, $encode): string {
            $value = $variables;
            foreach (explode('.', $match[1]) as $segment) {
                if (!is_array($value) || !array_key_exists($segment, $value)) {
                    throw new TemplateException('The template variable "' . $match[1] . '" is missing.');
                }
                $value = $value[$segment];
            }
            if (is_string($value)) {
                return $encode($value);
            }
            if (is_int($value)) {
                return $encode((string) $value);
            }
            if (is_float($value)) {
                return $encode(json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
            }
            if (is_bool($value)) {
                return $encode($value ? 'true' : 'false');
            }

            throw new TemplateException('The template variable "' . $match[1] . '" is not a string, number or boolean.');
        }, $template);
        if (!is_string($result)) {
            throw new TemplateException('The template could not be rendered.');
        }

        return $result;
    }
}
