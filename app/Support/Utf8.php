<?php

namespace App\Support;

/**
 * Makes incoming text safe to save. Old forms and mailers sometimes send
 * Latin-1 ("Jos\xE9") or a character cut in half, and saving that as JSON
 * fails, which would lose the lead before anything is stored.
 */
class Utf8
{
    /** A whole multi-byte UTF-8 character (skipped), else one stray byte (matched). */
    private const STRAY_BYTE = '/(?:[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}'
        .'|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2})(*SKIP)(*FAIL)'
        .'|[\x80-\xFF]/';

    /** A \uD800-\uDFFF escape without its other half; "\\" and whole pairs are skipped. */
    private const LONE_SURROGATE = '~\\\\\\\\(*SKIP)(*FAIL)|\\\\u[Dd][89ABab][0-9A-Fa-f]{2}\\\\u[Dd][C-Fc-f][0-9A-Fa-f]{2}(*SKIP)(*FAIL)'
        .'|\\\\u[Dd][89A-Fa-f][0-9A-Fa-f]{2}~';

    /** Valid UTF-8 stays as it is; only the bytes that aren't are read as Windows-1252. */
    public static function string(string $value): string
    {
        if (mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        return preg_replace_callback(
            self::STRAY_BYTE,
            fn (array $m) => mb_convert_encoding($m[0], 'UTF-8', 'Windows-1252'),
            $value,
        );
    }

    /**
     * Cleans every key and string value, at any depth. Numbers too large to
     * store (1e999 decodes to INF, which can't be saved as JSON) become text.
     */
    public static function array(array $data): array
    {
        $clean = [];

        foreach ($data as $key => $value) {
            $key = is_string($key) ? self::string($key) : $key;

            $clean[$key] = match (true) {
                is_string($value) => self::string($value),
                is_array($value) => self::array($value),
                is_float($value) && ! is_finite($value) => (string) $value,
                default => $value,
            };
        }

        return $clean;
    }

    /** A JSON body that can't be decoded as sent (bad bytes, a leading BOM): clean it, then decode. */
    public static function decodeJson(string $body): array
    {
        if (str_starts_with($body, "\xEF\xBB\xBF")) {
            $body = substr($body, 3);
        }

        $body = self::string($body);
        $decoded = json_decode($body, true);

        // Half an emoji ("\ud83d" alone) makes the whole JSON unreadable.
        if (json_last_error() === JSON_ERROR_UTF16) {
            $decoded = json_decode(preg_replace(self::LONE_SURROGATE, '\\ufffd', $body), true);
        }

        return is_array($decoded) ? $decoded : [];
    }
}
