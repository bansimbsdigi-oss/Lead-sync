<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessEngageflowLead;
use App\Models\Client;
use App\Models\WebhookLog;
use App\Services\EngageflowPayloadParser;
use App\Support\Utf8;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Receives "a lead exists in EngageFlow" from a client's EngageFlow.
 * The client was found and verified by VerifyEngageflowWebhook.
 */
class EngageflowWebhookController extends Controller
{
    private const KEPT_HEADERS = ['user-agent', 'content-type', 'x-forwarded-for'];

    public function __invoke(Request $request, EngageflowPayloadParser $parser): JsonResponse
    {
        /** @var Client $client */
        $client = $request->attributes->get('client');

        if (strlen($request->getContent()) > (int) config('leadsync.engageflow.max_body_kb') * 1024) {
            // No log row: it would count as a sign of life from EngageFlow.
            Log::warning("Lead Sync: refused an EngageFlow webhook over the size limit (client {$client->id}).");

            return response()->json(['status' => 'error', 'message' => 'Body too large.'], 413);
        }

        // The body only: a query string must never stand in for an unreadable body.
        $payload = $request->json()->all() ?: Arr::except($request->request->all(), 'secret');
        $type = (string) $request->header('Content-Type');

        if ($payload === [] && ($request->isJson() || $type === '' || str_starts_with($type, 'text/plain'))) {
            $payload = Utf8::decodeJson($request->getContent()); // JSON with bad bytes or a BOM
        }

        $payload = Utf8::array($payload);

        if ($payload === []) {
            return response()->json(['status' => 'error', 'message' => 'Empty body.'], 422);
        }

        // A signed call stays valid for ever, so the same body is only taken
        // once per window. A delivery that wasn't processed may be retried.
        // Without contact dates, a genuine second event can have the same body.
        $hours = (int) config('leadsync.engageflow.replay_window_hours');
        $seen = $hours > 0 && $request->attributes->get('signed') && $this->isDated($payload, $parser)
            ? 'ef-seen:'.$client->id.':'.hash('sha256', $request->getContent())
            : null;

        if ($seen && ($firstId = Cache::get($seen)) && WebhookLog::whereKey($firstId)->whereNotNull('processed_at')->exists()) {
            return response()->json(['status' => 'duplicate ignored']);
        }

        $log = WebhookLog::create([
            'source' => WebhookLog::SOURCE_ENGAGEFLOW,
            'client_id' => $client->id,
            'headers' => Utf8::array(collect($request->headers->all())
                ->only(self::KEPT_HEADERS)
                ->map(fn (array $values) => implode(', ', $values))
                ->all()),
            'payload' => $payload,
            'ip' => $request->ip(),
        ]);

        // Kept on the client: the log is pruned, "EngageFlow has posted" must not be.
        // A plain query: nothing else about the client changes. It must never stop the
        // webhook itself (during a deploy the column may not be there yet); the log covers it.
        rescue(fn () => Client::whereKey($client->id)->toBase()->update(['engageflow_last_heard_at' => now()]));

        if ($seen) {
            Cache::put($seen, $log->id, now()->addHours($hours));
        }

        ProcessEngageflowLead::dispatch($log->id);

        return response()->json(['status' => 'received']);
    }

    /** Does every contact in the body carry a date we can read? */
    private function isDated(array $payload, EngageflowPayloadParser $parser): bool
    {
        $records = $parser->parse($payload);

        return $records !== [] && ! in_array(null, array_column($records, 'engageflow_at'), true);
    }
}
