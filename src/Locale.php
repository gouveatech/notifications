<?php

declare(strict_types=1);

namespace GouveaTech\Notifications;

use GouveaTech\Notifications\Exception\InvalidNotificationException;

/**
 * BCP 47-style locale identifiers in the canonical form gouveatech/i18n uses ("pt-BR", "en", "es-419"), without
 * depending on ext-intl. Only language, optional script and optional region are accepted.
 */
final class Locale
{
    private function __construct()
    {
    }

    public static function normalize(string $locale): string
    {
        $parts = explode('-', str_replace('_', '-', trim($locale)));
        if (count($parts) > 3 || preg_match('/\A[A-Za-z]{2,3}\z/D', $parts[0]) !== 1) {
            throw new InvalidNotificationException('Locale must look like "pt-BR", "en" or "zh-Hant-TW".');
        }
        $normalized = [strtolower($parts[0])];
        foreach (array_slice($parts, 1) as $index => $part) {
            if (preg_match('/\A[A-Za-z]{4}\z/D', $part) === 1 && $index === 0) {
                $normalized[] = ucfirst(strtolower($part));
            } elseif (preg_match('/\A(?:[A-Za-z]{2}|[0-9]{3})\z/D', $part) === 1) {
                $normalized[] = strtoupper($part);
            } else {
                throw new InvalidNotificationException('Locale must look like "pt-BR", "en" or "zh-Hant-TW".');
            }
        }

        return implode('-', $normalized);
    }

    /**
     * The lookup chain for a locale: itself, then its language alone, then the fallbacks, without duplicates.
     *
     * @param list<string> $fallbacks
     * @return list<string>
     */
    public static function chain(string $locale, array $fallbacks): array
    {
        $chain = [$locale];
        $language = explode('-', $locale)[0];
        $chain[] = $language;
        foreach ($fallbacks as $fallback) {
            $chain[] = self::normalize($fallback);
        }

        return array_values(array_unique($chain));
    }
}
