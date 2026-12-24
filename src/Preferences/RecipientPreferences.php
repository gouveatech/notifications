<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Preferences;

use GouveaTech\Notifications\Locale;

/**
 * The preference rules that apply to one recipient: their own rules, the tenant-wide default rules (recipient "*")
 * and their preferred locale. A rule key is "category|channel", either side may be "*".
 *
 * Resolution, most specific first: the recipient's (category, channel), (category, *), (*, channel), (*, *), then
 * the same four tenant defaults, then $defaultEnabled. Transactional notifications do not consult preferences.
 */
final class RecipientPreferences
{
    /**
     * @param array<string, bool> $rules           the recipient's own rules
     * @param array<string, bool> $tenantDefaults  the tenant's default rules
     */
    public function __construct(
        private readonly array $rules = [],
        private readonly array $tenantDefaults = [],
        public readonly ?string $locale = null,
    ) {
        if ($locale !== null) {
            Locale::normalize($locale);
        }
    }

    public static function none(): self
    {
        return new self();
    }

    public function allows(string $category, string $channel, bool $defaultEnabled = true): bool
    {
        foreach ([$this->rules, $this->tenantDefaults] as $rules) {
            foreach ([$category . '|' . $channel, $category . '|*', '*|' . $channel, '*|*'] as $key) {
                if (array_key_exists($key, $rules)) {
                    return $rules[$key];
                }
            }
        }

        return $defaultEnabled;
    }

    /** @return array<string, bool> */
    public function rules(): array
    {
        return $this->rules;
    }
}
