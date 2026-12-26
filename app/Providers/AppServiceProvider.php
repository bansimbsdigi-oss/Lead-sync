<?php

namespace App\Providers;

use App\Http\Middleware\VerifyEngageflowWebhook;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // A failed query's message goes to the log: keep the values (emails,
        // phones, form data) out of it.
        foreach (array_keys(config('database.connections', [])) as $connection) {
            config(["database.connections.{$connection}.mask_bindings_in_exception_messages" => true]);
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Behind a host's proxy or CDN the request may look like http: keep links,
        // redirects and the admin login form on https when APP_URL is https.
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        // Incoming webhooks: per sender IP, generous enough for busy campaigns.
        // Limited per webhook URL, not per IP: EngageFlow (and many form tools)
        // send every client's webhooks from the same few servers.
        RateLimiter::for('webhooks', function (Request $request) {
            if ($clientKey = $request->route('clientKey')) {
                // A call with the right secret is only counted against the real
                // EngageFlow's allowance. Refused calls have their own, per
                // sender: the sender's IP can be faked, so filling it up must
                // never block a call that proves itself.
                $clientKey = strtolower($clientKey);

                if (VerifyEngageflowWebhook::authentic($request)) {
                    return Limit::perMinute((int) config('leadsync.engageflow_rate_limit'))->by('ef:'.$clientKey);
                }

                return Limit::perMinute((int) config('leadsync.webhook_rate_limit'))->by('ef-refused:'.$clientKey.'|'.$request->ip());
            }

            if ($clientLpKey = $request->route('clientLpKey')) {
                return Limit::perMinute((int) config('leadsync.client_webhook_rate_limit'))->by('lpc:'.strtolower($clientLpKey));
            }

            if ($lpKey = $request->route('lpKey')) {
                return Limit::perMinute((int) config('leadsync.webhook_rate_limit'))->by('lp:'.strtolower($lpKey));
            }

            return Limit::perMinute((int) config('leadsync.webhook_rate_limit'))->by('ip:'.$request->ip());
        });
    }
}
