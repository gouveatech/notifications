<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Template;

use GouveaTech\Notifications\Contract\NotificationTemplateInterface;
use GouveaTech\Notifications\Exception\TemplateException;
use GouveaTech\Notifications\Locale;
use GouveaTech\Notifications\NotificationMessage;

/**
 * One template per locale, chosen by the recipient's locale: the exact locale first ("pt-BR"), then its language
 * ("pt"), then the fallback locales in order. Use Integration\I18n\TranslatorTemplate instead to take the text from
 * gouveatech/i18n catalogs.
 */
final class LocalizedTemplate implements NotificationTemplateInterface
{
    /** @var array<string, NotificationTemplateInterface> */
    private readonly array $templates;

    /** @var list<string> */
    private readonly array $fallbacks;

    /**
     * @param array<string, NotificationTemplateInterface> $templates locale => template
     * @param list<string>                                 $fallbacks
     */
    public function __construct(array $templates, array $fallbacks = ['en'])
    {
        $normalized = [];
        foreach ($templates as $locale => $template) {
            $normalized[Locale::normalize($locale)] = $template;
        }
        if ($normalized === []) {
            throw new TemplateException('A localized template needs at least one locale.');
        }
        $this->templates = $normalized;
        $this->fallbacks = array_map(static fn (string $locale): string => Locale::normalize($locale), $fallbacks);
    }

    public function render(TemplateRequest $request): NotificationMessage
    {
        foreach (Locale::chain($request->locale, $this->fallbacks) as $locale) {
            if (isset($this->templates[$locale])) {
                return $this->templates[$locale]->render($request);
            }
        }

        throw new TemplateException('No template exists for the recipient locale or its fallbacks.');
    }
}
