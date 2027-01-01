<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessLpLead;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\WebhookLog;
use App\Services\LandingPageResolver;
use App\Support\PayloadRedactor;
use App\Support\Utf8;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Receives a form submission from a landing page, either at the page's own
 * webhook or at its client's shared one (which works out the page from the
 * submitted page address).
 *
 * It only saves the raw request and queues the work, so the form gets a fast
 * reply. ProcessLpLead does the mapping, cleaning and saving.
 */
class LpWebhookController extends Controller
{
    /** Headers worth keeping for debugging; everything else (cookies, auth) is dropped. */
    private const KEPT_HEADERS = ['user-agent', 'content-type', 'referer', 'origin', 'x-forwarded-for'];

    /** POST /api/webhooks/lp/{lpKey}: one landing page's own webhook. */
    public function __invoke(Request $request, string $lpKey): JsonResponse
    {
        $page = LandingPage::with('client')->where('lp_key', $lpKey)->first();

        // The database may ignore letter case; the key must match exactly.
        if (! $page || ! hash_equals((string) $page->lp_key, $lpKey)) {
            return response()->json(['status' => 'error', 'message' => 'Unknown landing page.'], 404);
        }

        if ($this->tooLarge($request)) {
            return $this->reject($request, $page->client_id, $page->id, 413, 'Submission too large.');
        }

        $payload = $this->payload($request);

        if ($this->tooComplex($payload)) {
            return $this->reject($request, $page->client_id, $page->id, 422, 'Submission has too many fields or is nested too deeply.');
        }

        return $this->receive($request, $payload, $page);
    }

    /** POST /api/webhooks/leads/{clientLpKey}: one webhook for all of a client's pages. */
    public function client(Request $request, LandingPageResolver $resolver, string $clientLpKey): JsonResponse
    {
        $client = Client::where('lp_webhook_key', $clientLpKey)->first();

        if (! $client || ! hash_equals((string) $client->lp_webhook_key, $clientLpKey)) {
            return response()->json(['status' => 'error', 'message' => 'Unknown client webhook.'], 404);
        }

        if ($this->tooLarge($request)) {
            return $this->reject($request, $client->id, null, 413, 'Submission too large.');
        }

        $payload = $this->payload($request);

        if ($this->tooComplex($payload)) {
            return $this->reject($request, $client->id, null, 422, 'Submission has too many fields or is nested too deeply.');
        }

        if ($payload === []) {
            return $this->refuse($request, $client->id);
        }

        $page = $resolver->resolve($client, $payload, $request)->setRelation('client', $client);

        return $this->receive($request, $payload, $page);
    }

    private function receive(Request $request, array $payload, LandingPage $page): JsonResponse
    {

        // A turned-off page is retired on purpose. A turned-off client's leads are
        // still collected (forms don't retry, so a refusal would lose them); they
        // just aren't sent to Pabbly until the client is back on.
        if (! $page->is_active) {
            return response()->json(['status' => 'error', 'message' => 'This landing page is disabled.'], 410);
        }

        if ($payload === []) {
            return $this->refuse($request, $page->client_id, $page->id);
        }

        // Passwords and card data are never saved (the lead copies this payload).
        $log = $this->log($request, $page->client_id, $page->id, PayloadRedactor::redact($payload));

        ProcessLpLead::dispatch($log->id);

        return response()->json(['status' => 'received']);
    }

    /**
     * 422 for a submission with nothing readable in it. A body that was sent but
     * couldn't be read is still logged (marked processed, so it isn't retried),
     * so the lead can be recovered by hand.
     */
    private function refuse(Request $request, int $clientId, ?int $pageId = null): JsonResponse
    {
        $body = trim($request->getContent());

        if (! in_array($body, ['', '{}', '[]', 'null'], true)) {
            // Masked before it is cut, so a cut can't leave half a secret unrecognised.
            $readable = PayloadRedactor::redactText(Utf8::string($body));

            $this->log($request, $clientId, $pageId, ['_unreadable_body' => mb_strcut($readable, 0, 10000, '8bit')], [
                'processed_at' => now(),
                'error' => 'The submission could not be read (not valid form data or JSON).',
            ]);
        }

        return response()->json(['status' => 'error', 'message' => 'Empty submission.'], 422);
    }

    /** Refused for its size or shape: a short log row without the body, so it shows in the panel. */
    private function reject(Request $request, int $clientId, ?int $pageId, int $status, string $message): JsonResponse
    {
        $this->log($request, $clientId, $pageId, ['_refused' => $message], [
            'processed_at' => now(),
            'error' => $message,
        ]);

        return response()->json(['status' => 'error', 'message' => $message], $status);
    }

    /** Uploaded files are not saved, so for multipart posts only the fields count. */
    private function tooLarge(Request $request): bool
    {
        $multipart = str_starts_with(strtolower((string) $request->header('Content-Type')), 'multipart/');
        $size = $multipart ? 0 : strlen($request->getContent());

        if ($size === 0) {
            $fields = $request->request->all();
            array_walk_recursive($fields, function (mixed $value, int|string $key) use (&$size) {
                $size += strlen((string) $key) + (is_scalar($value) ? strlen((string) $value) : 0);
            });
        }

        return $size > (int) config('leadsync.max_lp_body_kb') * 1024;
    }

    private function tooComplex(array $payload): bool
    {
        $left = (int) config('leadsync.max_lp_keys');
        $maxDepth = (int) config('leadsync.max_lp_depth');

        $walk = function (array $data, int $depth) use (&$walk, &$left, $maxDepth): bool {
            if ($depth > $maxDepth || ($left -= count($data)) < 0) {
                return true;
            }

            foreach ($data as $value) {
                if (is_array($value) && $walk($value, $depth + 1)) {
                    return true;
                }
            }

            return false;
        };

        return $walk($payload, 1);
    }

    private function log(Request $request, int $clientId, ?int $pageId, array $payload, array $extra = []): WebhookLog
    {
        return WebhookLog::create([
            'source' => WebhookLog::SOURCE_LP,
            'client_id' => $clientId,
            'landing_page_id' => $pageId,
            'headers' => Utf8::array(collect($request->headers->all())
                ->only(self::KEPT_HEADERS)
                ->map(fn (array $values) => implode(', ', $values))
                ->all()),
            'payload' => $payload,
            'ip' => $request->ip(),
            ...$extra,
        ]);
    }

    /**
     * The submitted fields, from the body only: a query string on the webhook
     * URL must never stand in for a body that can't be read. JSON is also
     * accepted as text/plain or without a content type (sendBeacon, no-cors).
     */
    private function payload(Request $request): array
    {
        // Uploaded files are not saved: only that the field was there.
        $files = $request->allFiles();
        array_walk_recursive($files, function (mixed &$file) {
            $file = [];
        });

        $payload = $request->isJson()
            ? $request->json()->all()
            : array_replace_recursive($request->request->all(), $files);

        $type = (string) $request->header('Content-Type');

        // JSON posted as "form data" (jQuery's default type with JSON.stringify).
        if (str_starts_with(strtolower($type), 'application/x-www-form-urlencoded')) {
            $body = $request->getContent();
            $start = ltrim(str_starts_with($body, "\xEF\xBB\xBF") ? substr($body, 3) : $body);

            if (($start[0] ?? '') === '{' || ($start[0] ?? '') === '[') {
                $json = Utf8::decodeJson(trim($body));
                unset($json['_method']);
                $payload = $json ?: $payload;
            }
        }

        if ($payload === [] && ($request->isJson() || $type === '' || str_starts_with($type, 'text/plain'))) {
            $payload = Utf8::decodeJson($request->getContent()); // also bad bytes or a BOM
        }

        return Utf8::array($payload);
    }
}
