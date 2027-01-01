<?php

namespace App\Support;

use App\Services\LeadFieldNamer;
use Closure;

/**
 * Removes passwords, card data and other secrets (leadsync.ignored_field_keys
 * and ignored_field_contains)
 * from a raw form submission before it is saved. Keys are kept, so the field
 * extractor still recognises and skips them.
 */
class PayloadRedactor
{
    public const MASK = '[removed]';

    /** An entry such as Elementor's {id, type, title, value} is named by one of these. */
    private const LABELS = ['id', 'type', 'title', 'name', 'key'];

    private const VALUES = ['value', 'raw_value'];

    public static function redact(array $payload): array
    {
        // A body kept as raw text (it couldn't be read) is masked as text.
        if (is_string($payload['_unreadable_body'] ?? null)) {
            $payload['_unreadable_body'] = self::redactText($payload['_unreadable_body']);
        }

        return self::walk($payload, [], self::secretNames());
    }

    /**
     * Masks secrets in text that can't be parsed: the values of secret-looking
     * names in "name": value, name=value, <name>value</name> and "Name: value"
     * line forms, and card numbers (13 to 19 digits that pass the Luhn check,
     * maybe spaced, dashed or dotted).
     */
    public static function redactText(string $text): string
    {
        $isSecret = self::secretNames();

        // "password": ["abc"] or {...}, up to the bracket that closes it.
        $text = self::maskContainers($text, $isSecret);

        // "password": "abc" (also single quoted, cut off, or an unquoted value).
        $text = preg_replace_callback(
            '~(["\'])((?:(?!\1)[^\\\\\r\n]){1,100}+)\1(\s*+:\s*+)("[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+"?|\'[^\'\\\\]*+(?:\\\\.[^\'\\\\]*+)*+\'?|[^,}\]\s\[{]++)~s',
            fn (array $m) => $isSecret($m[2]) ? $m[1].$m[2].$m[1].$m[3].'"'.self::MASK.'"' : $m[0],
            $text,
        );

        // <password>abc</password>, also as CDATA.
        $text = $text === null ? null : preg_replace_callback(
            '~<([\p{L}_][\w.:\-]{0,99}+)((?:\s[^<>]*+)?)>(<!\[CDATA\[(?:[^\]]++|\](?!\]>))*+(?:\]\]>)?|[^<]++)~',
            fn (array $m) => $isSecret($m[1]) ? "<{$m[1]}{$m[2]}>".self::MASK : $m[0],
            $text,
        );

        // Password: abc, at the start of a line or after a comma; the rest of the line goes.
        $text = $text === null ? null : preg_replace_callback(
            '~[^\r\n]++~',
            fn (array $m) => self::maskLine($m[0], $isSecret),
            $text,
        );

        // password=abc, up to the next "&" or line end.
        $text = $text === null ? null : preg_replace_callback(
            '~([^=&?;,\s"\'{}]{1,100}+)=([^&\r\n]++)~',
            fn (array $m) => $isSecret(urldecode($m[1])) ? $m[1].'='.self::MASK : $m[0],
            $text,
        );

        // Card numbers, whatever they are called. "+" and "%20" are encoded spaces.
        $text = $text === null ? null : preg_replace_callback(
            '~(?<!%)(?<!%2)(?:(?<=%20)|(?<!\d))\d(?:(?:[ +\-.]|%20)?+\d){12,}+~',
            fn (array $m) => self::maskCards($m[0]),
            $text,
        );

        // A pattern that failed must not let the raw text through.
        return $text ?? self::MASK;
    }

    /** @param  Closure(string): bool  $isSecret */
    private static function maskContainers(string $text, Closure $isSecret): ?string
    {
        $pattern = '~(["\'])((?:(?!\1)[^\\\\\r\n]){1,100}+)\1\s*+:\s*+(?=[\[{])~';

        if (preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            return null;
        }

        $out = '';
        $done = 0;

        foreach ($matches as $match) {
            $start = $match[0][1] + strlen($match[0][0]);

            if ($start >= $done && $isSecret($match[2][0])) {
                $out .= substr($text, $done, $start - $done).'"'.self::MASK.'"';
                $done = self::closingBracket($text, $start);
            }
        }

        return $out.substr($text, $done);
    }

    /** Where the list or object starting at $start ends; the end of the text if it is cut off. */
    private static function closingBracket(string $text, int $start): int
    {
        // Brackets inside quoted values don't count.
        $token = '~"(?:[^"\\\\]++|\\\\.)*+"?|\'(?:[^\'\\\\]++|\\\\.)*+\'?|[\[\]{}]~s';
        $depth = 0;
        $at = $start;

        while (preg_match($token, $text, $m, PREG_OFFSET_CAPTURE, $at) === 1) {
            [$found, $offset] = $m[0];
            $at = $offset + strlen($found);
            $depth += match ($found) {
                '[', '{' => 1,
                ']', '}' => -1,
                default => 0,
            };

            if ($depth === 0) {
                return $at;
            }
        }

        return strlen($text);
    }

    /** @param  Closure(string): bool  $isSecret */
    private static function maskLine(string $line, Closure $isSecret): string
    {
        preg_match_all('~(?<![^,;|])([^:,;|"\'{}<>=&]{1,100}+):[ \t]*+~', $line, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        foreach ($matches as $match) {
            $end = $match[0][1] + strlen($match[0][0]);

            if ($end < strlen($line) && $isSecret(trim($match[1][0]))) {
                return substr($line, 0, $end).self::MASK;
            }
        }

        return $line;
    }

    /**
     * A run of digits: masks each card number in it. The whole run, or part of
     * it made of groups of three digits or more ("4111 1111 1111 1111 123").
     */
    private static function maskCards(string $run): string
    {
        // Digit groups at the even places, the separators between them at the odd ones.
        $parts = preg_split('~(%20|[ +\-.])~', $run, -1, PREG_SPLIT_DELIM_CAPTURE);
        $count = count($parts);
        $out = '';

        for ($i = 0; $i < $count; $i += 2) {
            $digits = '';
            $end = null;
            $grouped = true;

            for ($j = $i; $j < $count && strlen($digits) + strlen($parts[$j]) <= 19; $j += 2) {
                $digits .= $parts[$j];
                $grouped = $grouped && strlen($parts[$j]) >= 3;

                if (strlen($digits) >= 13 && ($grouped || ($i === 0 && $j === $count - 1)) && self::passesLuhn($digits)) {
                    $end = $j;
                }
            }

            if ($end !== null) {
                $i = $end;
            }

            $out .= ($end === null ? $parts[$i] : self::MASK).($parts[$i + 1] ?? '');
        }

        return $out;
    }

    private static function passesLuhn(string $digits): bool
    {
        $sum = 0;

        foreach (str_split(strrev($digits)) as $place => $digit) {
            $value = (int) $digit * ($place % 2 ? 2 : 1);
            $sum += $value > 9 ? $value - 9 : $value;
        }

        return $sum % 10 === 0;
    }

    /**
     * A value that is itself JSON (a form that encodes twice) is masked inside;
     * unchanged if it holds no secret.
     *
     * @param  Closure(string): bool  $isSecret
     */
    private static function inside(string $value, Closure $isSecret): string
    {
        $start = ltrim($value)[0] ?? '';

        // Only what looks like JSON: a message such as "[Token: paid] call me" is left alone.
        if (preg_match('/^\s*(?:\{\s*["\']|\[\s*[\{\["]|")/', $value) !== 1) {
            return $value;
        }

        $decoded = json_decode($value, true);

        if (is_array($decoded)) {
            $clean = self::walk($decoded, [], $isSecret);
        } elseif (is_string($decoded)) {
            $clean = self::inside($decoded, $isSecret);
        } else {
            // Broken JSON: masked as text. A quoted sentence is left alone.
            return $start === '"' ? $value : self::redactText($value);
        }

        if ($clean === $decoded) {
            return $value;
        }

        // A value that cannot be written back as JSON is masked as text, not lost.
        return json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: self::redactText($value);
    }

    /**
     * Is a field of this name a secret? Also used by LeadFieldExtractor.
     *
     * @return Closure(string): bool
     */
    public static function secretNames(): Closure
    {
        $exact = array_flip(array_map(LeadFieldNamer::matchKey(...), config('leadsync.ignored_field_keys', [])));
        $parts = array_filter(array_map(LeadFieldNamer::matchKey(...), config('leadsync.ignored_field_contains', [])));

        return function (string $name) use ($exact, $parts): bool {
            if (isset($exact[LeadFieldNamer::matchKey($name)])) {
                return true;
            }

            $words = explode('_', LeadFieldNamer::key($name));

            foreach ($parts as $part) {
                // A short one across two words would catch "CV copy".
                foreach (strlen($part) > 3 ? [implode('', $words)] : $words as $text) {
                    if (str_contains($text, $part)) {
                        return true;
                    }
                }
            }

            return false;
        };
    }

    /**
     * @param  list<string>  $path
     * @param  Closure(string): bool  $isSecret
     */
    private static function walk(array $data, array $path, Closure $isSecret): array
    {
        $secretEntry = false;

        foreach (self::LABELS as $label) {
            if (is_string($data[$label] ?? null) && $isSecret($data[$label])) {
                $secretEntry = true;
            }
        }

        foreach ($data as $key => $value) {
            $names = [...$path, (string) $key];

            // By its own name, or joined like the extractor does: card[number] is "card_number".
            $secret = ($secretEntry && in_array($key, self::VALUES, true))
                || $isSecret((string) $key)
                || ($path !== [] && $isSecret(implode('_', $names)));

            if ($secret) {
                $data[$key] = in_array($value, [null, '', []], true) ? $value : self::MASK;
            } elseif (is_array($value)) {
                $data[$key] = self::walk($value, $names, $isSecret);
            } elseif (is_string($value) && $key !== '_unreadable_body') {
                $data[$key] = self::inside($value, $isSecret);
            }
        }

        return $data;
    }
}
