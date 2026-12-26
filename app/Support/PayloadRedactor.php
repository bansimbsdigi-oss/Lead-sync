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
        return self::walk($payload, [], self::secretNames());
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
            }
        }

        return $data;
    }
}
