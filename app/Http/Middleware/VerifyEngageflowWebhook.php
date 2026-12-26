<?php

namespace App\Http\Middleware;

use App\Models\Client;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Finds the client from {clientKey} and checks the request really comes from
 * their EngageFlow. Accepted proofs (when the client has a secret saved):
 *   - an HMAC-SHA256 signature of the raw body ("sha256=" prefix optional), or
 *   - the plain secret in a header (or the "secret" query parameter, if allowed in config).
 */
class VerifyEngageflowWebhook
{
    public function handle(Request $request, Closure $next): Response
    {
        $client = self::client($request);

        if (! $client) {
            return response()->json(['status' => 'error', 'message' => 'Unknown client.'], 404);
        }

        // A turned-off client's EngageFlow webhooks are still accepted: they only
        // record what is in EngageFlow, so turning the client back on is safe.

        if (! self::verified($request, $client->engageflow_webhook_secret)) {
            return response()->json(['status' => 'error', 'message' => 'Invalid webhook secret or signature.'], 401);
        }

        $request->attributes->set('client', $client);
        $request->attributes->set('signed', self::signed($request, $client->engageflow_webhook_secret));

        return $next($request);
    }

    /** Does the call carry a good proof? Asked by the rate limiter, which runs first. */
    public static function authentic(Request $request): bool
    {
        $client = self::client($request);

        return $client !== null && self::verified($request, $client->engageflow_webhook_secret);
    }

    private static function client(Request $request): ?Client
    {
        if (! $request->attributes->has('ef_client')) {
            $key = (string) $request->route('clientKey');
            $client = Client::where('client_key', $key)->first();

            // The database may ignore letter case; the key must match exactly.
            $request->attributes->set('ef_client', $client && hash_equals((string) $client->client_key, $key) ? $client : null);
        }

        return $request->attributes->get('ef_client');
    }

    private static function verified(Request $request, ?string $secret): bool
    {
        if (! $secret) {
            return ! config('leadsync.engageflow.require_secret');
        }

        if (self::signed($request, $secret)) {
            return true;
        }

        $plain = $request->header(config('leadsync.engageflow.secret_header'))
            ?? (config('leadsync.engageflow.allow_query_secret') ? $request->query('secret') : null);

        // ?secret[]=... arrives as an array: simply wrong.
        return is_string($plain) && $plain !== '' && hash_equals($secret, $plain);
    }

    private static function signed(Request $request, ?string $secret): bool
    {
        // PHP gives no raw body for multipart posts: a signature of "" would
        // then vouch for any fields.
        $multipart = str_starts_with(strtolower(trim((string) $request->header('Content-Type'))), 'multipart/');

        if (! $secret || $multipart || $request->getContent() === '') {
            return false;
        }

        $signature = (string) $request->header(config('leadsync.engageflow.signature_header'), '');
        $signature = strtolower(preg_replace('/^sha256=/i', '', trim($signature)));

        return $signature !== '' && hash_equals(hash_hmac('sha256', $request->getContent(), $secret), $signature);
    }
}
