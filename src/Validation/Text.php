<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Validation;

use GouveaTech\Notifications\Exception\InvalidNotificationException;

/**
 * Identifier and text rules shared by the value objects. Identifiers are short ASCII tokens safe in SQL keys,
 * queue names, log lines, HTTP headers and file names; text is valid UTF-8 without control characters (single-line
 * text also refuses line breaks, which is what stops header injection in subjects and titles).
 */
final class Text
{
    /** Lowercase dotted names: notification types, categories and channel names. */
    public const NAME = '/\A[a-z][a-z0-9_.-]{0,63}\z/D';

    /** Opaque identifiers chosen by the application: recipient ids, webhook endpoint keys. */
    public const IDENTIFIER = '/\A[A-Za-z0-9][A-Za-z0-9._:@-]{0,127}\z/D';

    private function __construct()
    {
    }

    public static function name(string $value, string $label): string
    {
        if (preg_match(self::NAME, $value) !== 1) {
            throw new InvalidNotificationException($label . ' must be 1 to 64 lowercase letters, digits, ".", "_" or "-", starting with a letter.');
        }

        return $value;
    }

    public static function identifier(string $value, string $label): string
    {
        if (preg_match(self::IDENTIFIER, $value) !== 1) {
            throw new InvalidNotificationException($label . ' must be 1 to 128 ASCII letters, digits or "._:@-", starting with a letter or digit.');
        }

        return $value;
    }

    /** One line of text: no line breaks or other control characters, at most $maxLength characters. */
    public static function line(string $value, int $maxLength, string $label): string
    {
        if (preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x1F\x7F\x{2028}\x{2029}]/u', $value) === 1) {
            throw new InvalidNotificationException($label . ' must be valid UTF-8 without line breaks or control characters.');
        }
        if (strlen($value) > $maxLength && (int) preg_match_all('/./us', $value) > $maxLength) {
            throw new InvalidNotificationException(sprintf('%s must have at most %d characters.', $label, $maxLength));
        }

        return $value;
    }

    /** Multi-line text: tabs and line breaks allowed, other control characters refused, at most $maxBytes bytes. */
    public static function block(string $value, int $maxBytes, string $label): string
    {
        if (preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
            throw new InvalidNotificationException($label . ' must be valid UTF-8 without control characters other than tab and line breaks.');
        }
        if (strlen($value) > $maxBytes) {
            throw new InvalidNotificationException(sprintf('%s must have at most %d bytes.', $label, $maxBytes));
        }

        return $value;
    }
}
