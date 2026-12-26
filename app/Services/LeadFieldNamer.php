<?php

namespace App\Services;

use App\Support\Utf8;
use Normalizer;

/** Turns a form's field names into clean ones, so "utmSource" and "UTM Source" are one field. */
class LeadFieldNamer
{
    private const MAX_LENGTH = 64;

    /** The clean snake_case name; '' if the name has no letters or digits. */
    public static function key(string $raw): string
    {
        $name = self::clean($raw);

        if (mb_strlen($name) <= self::MAX_LENGTH) {
            return $name;
        }

        // Too long: the hash keeps names that start the same apart.
        return rtrim(mb_substr($name, 0, self::MAX_LENGTH - 9), '_').'_'.self::hash(self::match($name));
    }

    /** Two names are the same field when this is equal. */
    public static function matchKey(string $raw): string
    {
        $match = self::match(self::clean($raw));

        return mb_strlen($match) <= self::MAX_LENGTH
            ? $match
            : mb_substr($match, 0, self::MAX_LENGTH - 8).self::hash($match);
    }

    /** The full snake_case name, not cut yet. */
    private static function clean(string $raw): string
    {
        $name = trim(Utf8::string($raw));

        // "é" typed as one character or as "e" + accent is the same letter.
        if (class_exists(Normalizer::class)) {
            $name = Normalizer::normalize($name, Normalizer::FORM_C) ?: $name;
        }

        // Split camelCase and acronyms: "utmSource" and "UTMSource" => "utm_Source".
        $name = preg_replace(['/(\p{Lu}+)(\p{Lu}\p{Ll})/u', '/([\p{Ll}\p{N}])(\p{Lu})/u'], '$1_$2', $name);

        // Marks (\p{M}) are part of the letters in Hindi and many other scripts.
        $name = preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '_', mb_strtolower($name));

        return trim($name, '_');
    }

    /** Drops "_", but not between two numbers: "q1_1" and "q11" differ. */
    private static function match(string $name): string
    {
        return preg_replace('/(?<!\p{N})_|_(?!\p{N})/u', '', $name);
    }

    private static function hash(string $match): string
    {
        return substr(sha1($match), 0, 8);
    }
}
