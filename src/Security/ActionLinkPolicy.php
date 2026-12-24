<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Security;

use GouveaTech\Notifications\Exception\InvalidNotificationException;

/**
 * Decides which action links a notification may carry. A link is either a path on the application itself
 * ("/orders/42", when relative links are allowed) or an absolute https URL whose exact origin is on the allowlist.
 * Everything else is refused: other schemes (javascript:, data:, file:, http: unless explicitly allowed),
 * protocol-relative "//host" links, backslashes, user info, control characters, whitespace and links over 2,048
 * bytes. The policy validates, it never "cleans": a refused link fails the delivery instead of being rewritten.
 */
final class ActionLinkPolicy
{
    /** @var list<string> */
    private readonly array $origins;

    /** @param list<string> $allowedOrigins exact origins such as "https://app.example.com" or "https://app.example.com:8443" */
    public function __construct(array $allowedOrigins = [], private readonly bool $allowRelative = true, private readonly bool $allowHttp = false)
    {
        $origins = [];
        foreach ($allowedOrigins as $origin) {
            $parts = self::parseAbsolute($origin, true);
            if ($parts === null || (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/') || isset($parts['query'])) {
                throw new InvalidNotificationException('Allowed origins must be scheme://host[:port] without a path.');
            }
            $origins[] = self::origin($parts);
        }
        $this->origins = array_values(array_unique($origins));
    }

    /** Relative links only: the safe default when notifications only point back into the application. */
    public static function relativeOnly(): self
    {
        return new self([], true);
    }

    public function validate(string $url): string
    {
        if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1 || preg_match('//u', $url) !== 1) {
            throw new InvalidNotificationException('Action link is not allowed.');
        }
        if ($url[0] === '/') {
            if (!$this->allowRelative || str_starts_with($url, '//')) {
                throw new InvalidNotificationException('Action link is not allowed.');
            }

            return $url;
        }
        $parts = self::parseAbsolute($url, $this->allowHttp);
        if ($parts === null || !in_array(self::origin($parts), $this->origins, true)) {
            throw new InvalidNotificationException('Action link is not allowed.');
        }

        return $url;
    }

    /** @return array{scheme: string, host: string, port?: int, path?: string, query?: string}|null */
    private static function parseAbsolute(string $url, bool $allowHttp): ?array
    {
        if (preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1) {
            return null;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        if (!in_array($scheme, $allowHttp ? ['https', 'http'] : ['https'], true)
            || preg_match('/\A[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?\z/D', $host) !== 1 || str_contains($host, '..')
            || !str_starts_with(strtolower($url), $scheme . '://')) {
            return null;
        }
        $result = ['scheme' => $scheme, 'host' => $host];
        if (isset($parts['port'])) {
            $result['port'] = $parts['port'];
        }
        if (isset($parts['path'])) {
            $result['path'] = $parts['path'];
        }
        if (isset($parts['query'])) {
            $result['query'] = $parts['query'];
        }

        return $result;
    }

    /** @param array{scheme: string, host: string, port?: int} $parts */
    private static function origin(array $parts): string
    {
        return $parts['scheme'] . '://' . $parts['host'] . ':' . ($parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80));
    }
}
