<?php

namespace App\Filament\Support;

use Illuminate\Support\HtmlString;

/** Small display helpers shared by the admin screens. */
class Display
{
    /** Pretty-printed, escaped JSON in a scrollable box. */
    public static function json(mixed $data): HtmlString
    {
        $json = self::prettyJson($data);

        return new HtmlString(
            '<pre style="white-space: pre-wrap; word-break: break-all; font-size: 12px; max-height: 24rem; overflow: auto;">'
            .e($json).'</pre>'
        );
    }

    /** Indented JSON with slashes and non-English text left readable. */
    public static function prettyJson(mixed $data): string
    {
        return (string) json_encode($data ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** The address if it is safe to make a link of (http or https), otherwise null. */
    public static function webUrl(?string $url): ?string
    {
        return $url !== null && preg_match('#^https?://#i', $url) ? $url : null;
    }

    /** Replaces every URL in a message by its host: webhook paths are secrets. */
    public static function hideUrls(?string $text): ?string
    {
        return $text === null ? null : preg_replace_callback(
            '#[a-z][a-z0-9+.-]*://[^\s"\'<>]+#i',
            fn (array $match) => parse_url($match[0], PHP_URL_HOST) ?: '[address hidden]',
            $text,
        );
    }

    /** "••••••••abcd": shows a secret is set without showing it. */
    public static function masked(?string $secret): string
    {
        return $secret ? str_repeat('•', 8).substr($secret, -4) : 'Not set';
    }
}
