<?php

namespace App\Filament\Support;

/**
 * Webhook addresses as they are given to other tools: always on APP_URL, not
 * on whatever host name the admin happened to open the panel with.
 */
class WebhookUrl
{
    public static function make(string $route, string $key): string
    {
        return rtrim((string) config('app.url'), '/').route($route, $key, absolute: false);
    }

    /** Was the panel opened on another address than APP_URL? Then APP_URL may be wrong. */
    public static function differsFromThisSite(): bool
    {
        $app = parse_url((string) config('app.url'));
        $here = parse_url(request()->getSchemeAndHttpHost());
        $port = fn (array|false $u) => $u['port'] ?? (($u['scheme'] ?? '') === 'https' ? 443 : 80);

        return ! $app || ! $here || empty($app['host'])
            || strtolower($app['host']) !== strtolower($here['host'] ?? '')
            || $port($app) !== $port($here);
    }
}
