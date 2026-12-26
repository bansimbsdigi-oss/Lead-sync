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
}
