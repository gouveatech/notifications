<?php

declare(strict_types=1);

namespace GouveaTech\Notifications\Validation;

use GouveaTech\Notifications\Exception\InvalidNotificationException;

/**
 * Validates data that crosses a trust boundary as JSON: notification data, webhook payloads, queued envelopes.
 * Only null, booleans, integers, finite floats, valid UTF-8 strings and arrays with string or list keys are
 * accepted, within explicit byte, depth and node limits. Objects, resources and closures are refused, so nothing
 * that could carry behaviour is ever stored or serialized. Error messages never repeat the refused value.
 */
final class JsonData
{
    public const MAX_DEPTH = 16;
    public const MAX_NODES = 2_000;

    private function __construct()
    {
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    public static function validate(array $data, int $maxBytes, string $label, int $maxDepth = self::MAX_DEPTH, int $maxNodes = self::MAX_NODES): array
    {
        $nodes = 0;
        self::walk($data, 1, $maxDepth, $maxNodes, $nodes, $label);
        try {
            $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        } catch (\JsonException $e) {
            throw new InvalidNotificationException($label . ' cannot be encoded as JSON.', 0, $e);
        }
        if (strlen($json) > $maxBytes) {
            throw new InvalidNotificationException(sprintf('%s exceeds %d bytes as JSON.', $label, $maxBytes));
        }

        return $data;
    }

    /**
     * Decodes a JSON document produced by this library and validates it again with the same limits.
     *
     * @return array<mixed>
     */
    public static function decode(string $json, int $maxBytes, string $label): array
    {
        if (strlen($json) > $maxBytes) {
            throw new InvalidNotificationException(sprintf('%s exceeds %d bytes as JSON.', $label, $maxBytes));
        }
        try {
            $data = json_decode($json, true, self::MAX_DEPTH + 1, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $e) {
            throw new InvalidNotificationException($label . ' is not valid JSON.', 0, $e);
        }
        if (!is_array($data)) {
            throw new InvalidNotificationException($label . ' must be a JSON object or array.');
        }

        return self::validate($data, $maxBytes, $label);
    }

    /** @param array<mixed> $data */
    public static function encode(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    private static function walk(mixed $value, int $depth, int $maxDepth, int $maxNodes, int &$nodes, string $label): void
    {
        if (++$nodes > $maxNodes) {
            throw new InvalidNotificationException(sprintf('%s has more than %d values.', $label, $maxNodes));
        }
        if ($value === null || is_bool($value) || is_int($value)) {
            return;
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new InvalidNotificationException($label . ' contains a non-finite number.');
            }

            return;
        }
        if (is_string($value)) {
            if (preg_match('//u', $value) !== 1) {
                throw new InvalidNotificationException($label . ' contains invalid UTF-8.');
            }

            return;
        }
        if (!is_array($value)) {
            throw new InvalidNotificationException($label . ' may only contain scalars, null and arrays.');
        }
        if ($depth > $maxDepth) {
            throw new InvalidNotificationException(sprintf('%s is nested deeper than %d levels.', $label, $maxDepth));
        }
        $list = array_is_list($value);
        foreach ($value as $key => $item) {
            if (!$list && !is_string($key)) {
                throw new InvalidNotificationException($label . ' objects must use string keys.');
            }
            if (is_string($key) && (preg_match('//u', $key) !== 1 || strlen($key) > 128)) {
                throw new InvalidNotificationException($label . ' contains an invalid key.');
            }
            self::walk($item, $depth + 1, $maxDepth, $maxNodes, $nodes, $label);
        }
    }
}
