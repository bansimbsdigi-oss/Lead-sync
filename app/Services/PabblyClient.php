<?php

namespace App\Services;

use App\Models\Lead;
use App\Support\Utf8;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Sends one lead to its Pabbly webhook (the LP's URL, otherwise the client's). */
class PabblyClient
{
    /**
     * The JSON the Pabbly workflow maps to EngageFlow fields: the fixed keys
     * first, then every other field of the form, sorted by key.
     */
    public function payload(Lead $lead, int $attempt): array
    {
        $lead->loadMissing('client', 'landingPage');
        $page = $lead->landingPage;

        $payload = [
            'lead_id' => $lead->id,
            'client' => $lead->client->name,
            'landing_page' => $page?->name,
            'landing_page_url' => $page?->url,
            'name' => $lead->name,
            'email' => $lead->email,
            'phone' => $lead->phone,
            'list' => $page?->list,
            'tag' => $page?->tag,
            'campaign' => $page?->campaign,
            'attempt' => $attempt,
            // The latest sign-up, not the first one.
            'submitted_at' => ($lead->sources()->latest('submitted_at')->first()?->submitted_at ?? $lead->created_at)?->toIso8601String(),
        ];

        return $this->withFields($payload, $lead->fields ?? []);
    }

    /**
     * A field named like a fixed key (or "test") is sent as "lp_<key>". An LP
     * can't fake our lead number: "lead_ref" and "leadsync_id" are not sent,
     * and "lead_id" (and other lead number names) are sent as "form_<key>".
     * Names are compared by match key, so every spelling counts.
     */
    private function withFields(array $payload, array $fields): array
    {
        $reserved = [...array_keys($payload), 'test'];
        $never = array_map(LeadFieldNamer::matchKey(...), ['lead_ref', 'leadsync_id']);
        // The last part of each name EngageFlow's webhook reads our number from.
        $ourNumber = array_map(
            fn (string $name) => LeadFieldNamer::matchKey(Str::afterLast($name, '.')),
            ['lead_id', ...config('leadsync.engageflow.lead_ref_keys', [])],
        );
        ksort($fields, SORT_STRING);

        foreach ($fields as $key => $value) {
            $name = (string) $key;

            $matchKey = LeadFieldNamer::matchKey($name);

            if (in_array($matchKey, $never, true)) {
                continue;
            }

            $prefix = match (true) {
                in_array($matchKey, $ourNumber, true) => 'form_',
                in_array($name, $reserved, true) => 'lp_',
                default => null,
            };

            if ($prefix) {
                do {
                    $name = $prefix.$name;
                } while (array_key_exists($name, $fields) || array_key_exists($name, $payload));
            }

            $payload[$name] = $value;
        }

        return $payload;
    }

    public function send(Lead $lead, int $attempt): PabblyResult
    {
        $url = $lead->pabblyUrl();
        $payload = $this->payload($lead, $attempt);

        if (! $url) {
            return new PabblyResult(null, $payload);
        }

        try {
            $response = Http::timeout((int) config('leadsync.pabbly_timeout'))
                ->withoutRedirecting()
                ->acceptJson()
                ->post($url, $payload);

            return new PabblyResult($url, $payload, $response->status(), Str::limit(Utf8::string($response->body()), 2000));
        } catch (ConnectionException $e) {
            return new PabblyResult($url, $payload, error: Str::limit($e->getMessage(), 500));
        } catch (Throwable $e) {
            // Still a crash, but without the secret URL in logs and failed jobs.
            throw new RuntimeException(PabblyResult::redact($e->getMessage(), $url));
        }
    }
}
