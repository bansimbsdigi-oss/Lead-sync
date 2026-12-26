<?php

namespace App\Services;

use App\Models\Client;
use App\Models\LandingPage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * "Send test lead" button: posts a clearly marked test lead to a Pabbly URL,
 * so the Pabbly workflow can be checked without a real form submission.
 */
class PabblyTester
{
    public function send(Client $client, ?LandingPage $page = null): PabblyResult
    {
        $url = $page?->pabblyUrl() ?? $client->pabbly_webhook_url;

        $payload = [
            'lead_id' => 0,
            'test' => true,
            'client' => $client->name,
            'landing_page' => $page?->name ?? 'TEST',
            'landing_page_url' => $page?->url,
            'name' => 'Lead Sync Test',
            'email' => 'test+leadsync@example.com',
            'phone' => '910000000000',
            'list' => $page?->list,
            'tag' => $page?->tag,
            'campaign' => $page?->campaign,
            'attempt' => 0,
            'submitted_at' => now()->toIso8601String(),
        ];

        if (! $url) {
            return new PabblyResult(null, $payload);
        }

        try {
            $response = Http::timeout((int) config('leadsync.pabbly_timeout'))->withoutRedirecting()->acceptJson()->post($url, $payload);

            return new PabblyResult($url, $payload, $response->status(), Str::limit($response->body(), 500));
        } catch (Throwable $e) {
            return new PabblyResult($url, $payload, error: Str::limit($e->getMessage(), 300));
        }
    }
}
