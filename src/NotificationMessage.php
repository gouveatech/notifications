<?php

declare(strict_types=1);

namespace GouveaTech\Notifications;

use GouveaTech\Notifications\Validation\JsonData;
use GouveaTech\Notifications\Validation\Text;

/**
 * The content a template produced for one channel and one locale: a one-line subject (email subject, in-app
 * title), a plain-text body, an optional HTML body whose variables the template already escaped, an optional action
 * link already validated by an ActionLinkPolicy, and structured data for machine channels such as webhooks.
 *
 * Construction checks sizes and refuses line breaks in the subject, which is what keeps template variables from
 * injecting email headers. HTML is never produced from data here: only templates build it, escaping every value.
 */
final class NotificationMessage
{
    public const MAX_SUBJECT_CHARACTERS = 200;
    public const MAX_TEXT_BYTES = 65_536;
    public const MAX_HTML_BYTES = 262_144;
    public const MAX_DATA_BYTES = 32_768;

    /** @var array<string, mixed> */
    public readonly array $data;

    /** @param array<string, mixed> $data */
    public function __construct(
        public readonly string $subject,
        public readonly string $text,
        public readonly ?string $html = null,
        public readonly ?string $actionUrl = null,
        array $data = [],
    ) {
        Text::line($subject, self::MAX_SUBJECT_CHARACTERS, 'Message subject');
        Text::block($text, self::MAX_TEXT_BYTES, 'Message text');
        if ($html !== null) {
            Text::block($html, self::MAX_HTML_BYTES, 'Message HTML');
        }
        if ($actionUrl !== null) {
            Text::line($actionUrl, 2048, 'Message action URL');
        }
        /** @var array<string, mixed> $validated */
        $validated = JsonData::validate($data, self::MAX_DATA_BYTES, 'Message data');
        $this->data = $validated;
    }
}
