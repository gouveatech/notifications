<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Integration\I18n;

use GouveaTech\I18n\Exception\I18nException;
use GouveaTech\I18n\Translation\TranslatorInterface;
use GouveaTech\Notifications\Contract\NotificationTemplateInterface;
use GouveaTech\Notifications\Exception\InvalidNotificationException;
use GouveaTech\Notifications\Exception\TemplateException;
use GouveaTech\Notifications\NotificationMessage;
use GouveaTech\Notifications\Security\ActionLinkPolicy;
use GouveaTech\Notifications\Template\TemplateRequest;

/**
 * A template whose texts come from gouveatech/i18n catalogs, in the recipient's locale with the translator's
 * fallback chain. Keys are "<prefix>.subject", "<prefix>.text" and, when $withHtml, "<prefix>.html"; parameters
 * are the listed notification data keys plus recipient_name. Parameters must be strings or numbers.
 *
 * Catalog strings are trusted application text. Parameters are not: for the HTML key every parameter is escaped
 * before the translator interpolates it, so a value can never inject markup. A missing translation (the
 * translator returning the key itself) is a TemplateException, not a message that shows a key to the recipient.
 */
final class TranslatorTemplate implements NotificationTemplateInterface
{
    private readonly ActionLinkPolicy $links;

    /** @param list<string> $parameters notification data keys passed to the translator */
    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly string $prefix,
        private readonly array $parameters = [],
        private readonly bool $withHtml = false,
        private readonly ?string $actionPath = null,
        ?ActionLinkPolicy $links = null,
        private readonly string $domain = 'notifications',
    ) {
        if (preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.-]{0,120}\z/D', $prefix) !== 1) {
            throw new TemplateException('The translation key prefix is invalid.');
        }
        $this->links = $links ?? ActionLinkPolicy::relativeOnly();
    }

    public function render(TemplateRequest $request): NotificationMessage
    {
        $values = ['recipient_name' => $request->recipient->name];
        foreach ($this->parameters as $key) {
            $value = $request->notification->data[$key] ?? null;
            if (!is_string($value) && !is_int($value) && !is_float($value)) {
                throw new TemplateException('The translation parameter "' . $key . '" is missing or not a string or number.');
            }
            $values[$key] = is_string($value) ? $value : (string) $value;
        }
        $escaped = array_map(static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'), $values);
        try {
            $subject = $this->text('subject', $values, $request->locale);
            $text = $this->text('text', $values, $request->locale);
            $html = $this->withHtml ? $this->text('html', $escaped, $request->locale) : null;
            $action = $this->actionPath === null ? null : $this->links->validate($this->actionPath);

            return new NotificationMessage($subject, $text, $html, $action, array_intersect_key($request->notification->data, array_flip($this->parameters)));
        } catch (I18nException | InvalidNotificationException $e) {
            throw new TemplateException('The translated message could not be rendered.', 0, $e);
        }
    }

    /** @param array<string, string> $parameters */
    private function text(string $part, array $parameters, string $locale): string
    {
        $key = $this->prefix . '.' . $part;
        $value = $this->translator->translate($key, $parameters, $this->domain, $locale);
        if ($value === $key) {
            throw new TemplateException('The translation "' . $key . '" is missing.');
        }

        return $value;
    }
}
