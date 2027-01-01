<?php

namespace App\Services;

use App\Enums\LeadEventType;
use App\Enums\LeadStatus;
use App\Events\PabblyUnreachable;
use App\Events\PabblyWebhookBroken;
use App\Models\Lead;
use App\Models\LeadEvent;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Makes one send of a lead to Pabbly and records it: for the send job, and for
 * "Send to Pabbly now" in the admin panel.
 */
class LeadSender
{
    public function __construct(private PabblyClient $pabbly) {}

    /**
     * One try. The caller holds the lead's lock ("lead:{id}") and has checked
     * that the lead may be sent. $by is the admin who sent it by hand.
     */
    public function send(Lead $lead, ?User $by = null): PabblyResult
    {
        $attempt = $lead->attempt_count + 1;
        $result = $this->pabbly->send($lead, $attempt);

        // Together: a crash in between can't leave a second history row for this try.
        DB::transaction(function () use ($lead, $result, $attempt, $by) {
            $lead->syncAttempts()->create([
                'attempt_no' => $attempt,
                'pabbly_url_used' => $result->url,
                'request_payload' => $result->payload,
                'status_code' => $result->statusCode,
                'response_body' => $result->body,
                'error' => $result->accepted() ? null : $result->summary(),
                'sent_at' => now(),
            ]);

            $this->countTry($lead, $attempt);

            LeadEvent::record(
                $lead,
                $result->accepted() ? LeadEventType::Sent : LeadEventType::SendFailed,
                self::detail($attempt, Str::limit($result->summary(), 300), $by),
                $by,
            );
        });

        if (! $result->accepted()) {
            Log::warning("Lead {$lead->id} try {$attempt}: {$result->summary()}", ['client_id' => $lead->client_id]);
        }

        if ($result->urlLooksBroken()) {
            PabblyWebhookBroken::dispatch($lead, $result);
        } elseif ($result->error !== null) {
            PabblyUnreachable::dispatch($lead, $result); // never reached Pabbly
        }

        return $result;
    }

    /**
     * Nowhere to send this lead (no address on its page or client): it waits,
     * with no try made or counted, and is looked at again later. The team is
     * told unless $alert is false (already done for this client).
     */
    public function waitForAddress(Lead $lead, bool $alert = true): void
    {
        $lead->update(['next_check_at' => now()->addMinutes(max(1, (int) config('leadsync.engageflow_recheck_minutes')))]);

        if ($alert) {
            PabblyWebhookBroken::dispatch($lead, new PabblyResult(null, []));
        }
    }

    /**
     * A send that crashed still counts as a try. The caller holds the lead's
     * lock, and passes the lead as it is now, inside a transaction.
     */
    public function recordCrash(Lead $lead, string $message, ?User $by = null): void
    {
        $attempt = $lead->attempt_count + 1;
        $error = 'Lead Sync crashed while sending (it may or may not have reached Pabbly): '.mb_substr($message, 0, 500);

        $lead->syncAttempts()->create([
            'attempt_no' => $attempt,
            'error' => $error,
            'sent_at' => now(),
        ]);

        $this->countTry($lead, $attempt);

        LeadEvent::record($lead, LeadEventType::SendFailed, self::detail($attempt, Str::limit($error, 300), $by), $by);
    }

    /**
     * "Send to Pabbly now": a Failed lead gets a fresh set of tries, and try 1
     * is made at once.
     *
     * @return array{ok: bool, title: string, body: ?string} what to tell the admin
     */
    public function sendByHand(Lead $lead, ?User $by): array
    {
        try {
            return Cache::lock("lead:{$lead->id}", (int) config('leadsync.pabbly_timeout') + 15)
                ->block(3, fn () => $this->sendFailedLead($lead, $by));
        } catch (LockTimeoutException) {
            return self::outcome(false, 'Not sent: this lead is busy', 'Something else is working on it. Try again in a moment.');
        } catch (ModelNotFoundException) {
            return self::outcome(false, 'Not sent: this lead is gone', 'It was confirmed or deleted meanwhile.');
        }
    }

    /** @return array{ok: bool, title: string, body: ?string} */
    private function sendFailedLead(Lead $lead, ?User $by): array
    {
        $lead->refresh()->load('client', 'landingPage.client');

        try {
            $refusal = match (true) {
                $lead->status !== LeadStatus::Failed => "It is not Failed any more (it is now {$lead->status->getLabel()}). Refresh the page.",
                ! $lead->client->is_active => 'Its client is turned off. Turn the client on first.',
                (bool) $lead->client->hold_sends => 'Its client is on hold. Release the hold first.',
                ! preg_match('#^https?://#i', (string) $lead->pabblyUrl()) => 'No usable Pabbly webhook address is set for its client or landing page.',
                default => null,
            };
        } catch (DecryptException) {
            // Saved under another APP_KEY.
            $refusal = 'The Pabbly webhook address cannot be read. Enter it again in the client or landing page settings.';
        }

        if ($refusal !== null) {
            return self::outcome(false, 'Not sent', $refusal);
        }

        // A fresh set of tries, like Retry. Not saved on its own: it is stored
        // together with the record of this send.
        $lead->attempt_count = 0;
        $lead->notified_at = null;

        try {
            $result = $this->send($lead, $by);
        } catch (Throwable $e) {
            $message = PabblyResult::redact($e->getMessage(), $lead->pabblyUrl());
            Log::error("Lead {$lead->id}: the send by hand crashed: {$message}");

            // Still Failed: the try was not recorded yet.
            DB::transaction(function () use ($lead, $message, $by) {
                $current = Lead::whereKey($lead->id)->lockForUpdate()->first();

                if ($current?->status === LeadStatus::Failed) {
                    $current->attempt_count = 0;
                    $current->notified_at = null;
                    $this->recordCrash($current, $message, $by);
                }
            });

            $lead->refresh();

            return self::outcome(false, 'Something went wrong while sending', 'It may or may not have reached Pabbly. '.Str::limit($message, 200));
        }

        if ($result->accepted()) {
            return self::outcome(true, "Pabbly accepted the lead (HTTP {$result->statusCode})", 'It now waits for EngageFlow to confirm it.');
        }

        return self::outcome(false, 'Pabbly did not accept the lead', Str::limit($result->summary(), 200).' It is tried again after the wait.');
    }

    /** @return array{ok: bool, title: string, body: ?string} */
    private static function outcome(bool $ok, string $title, ?string $body): array
    {
        return compact('ok', 'title', 'body');
    }

    private static function detail(int $attempt, string $text, ?User $by): string
    {
        return ($by ? "Sent by hand by {$by->name}. " : '')."Try {$attempt}: {$text}";
    }

    private function countTry(Lead $lead, int $attempt): void
    {
        $lead->update([
            'status' => LeadStatus::Sent,
            'attempt_count' => $attempt,
            'first_sent_at' => $lead->roundFirstSentAt(),
            'next_check_at' => now()->addMinutes(self::waitMinutes($attempt)),
        ]);
    }

    /** Minutes to wait for EngageFlow after this try (the last value repeats). */
    public static function waitMinutes(int $attempt): int
    {
        $waits = config('leadsync.wait_minutes');

        return (int) ($waits[$attempt - 1] ?? end($waits));
    }
}
