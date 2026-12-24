<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Preferences;

use GouveaTech\Notifications\Validation\Text;

/** Validation shared by the preference stores. */
final class PreferenceKey
{
    private function __construct()
    {
    }

    public static function recipient(string $recipientId): string
    {
        return $recipientId === '*' ? '*' : Text::identifier($recipientId, 'Recipient id');
    }

    public static function rule(string $category, string $channel): string
    {
        if ($category !== '*') {
            Text::name($category, 'Preference category');
        }
        if ($channel !== '*') {
            Text::name($channel, 'Preference channel');
        }

        return $category . '|' . $channel;
    }
}
