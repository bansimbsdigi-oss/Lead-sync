<?php

namespace App\Jobs;

use App\Models\Lead;
use App\Services\LeadSender;
use App\Services\PabblyResult;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends one lead to Pabbly and schedules the next EngageFlow check.
 *
 * Every send counts as a try, whatever Pabbly answers: only EngageFlow's
 * webhook proves the lead arrived. The queue never retries this job itself
 * (that would count tries twice); leads:reconcile decides when to resend.
 */
class SendLeadToPabbly implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * The lead's try count when this job was queued. If it has changed, another
     * job already made this try: skip. Declared with a default (not promoted in
     * the constructor) so jobs queued by an older version, which don't have
     * it, still load after a deploy.
     */
    public ?int $afterAttempts = null;

    public function __construct(public int $leadId, ?int $afterAttempts = null)
    {
        $this->afterAttempts = $afterAttempts;
    }

    public function handle(LeadSender $sender): void
    {
        // Lock held across the HTTP call, so EngageFlow's webhook can't confirm
        // the lead halfway through a send (it waits, then sees the new state).
        Cache::lock("lead:{$this->leadId}", (int) config('leadsync.pabbly_timeout') + 15)
            ->block(10, fn () => $this->send($sender));
    }

    private function send(LeadSender $sender): void
    {
        $lead = Lead::with('client', 'landingPage.client')->find($this->leadId);

        if (! $lead || $lead->isClosed() || $lead->attempt_count >= (int) config('leadsync.max_attempts')) {
            return; // confirmed, failed or deleted while waiting in the queue
        }

        if ($this->afterAttempts !== null && $lead->attempt_count !== $this->afterAttempts) {
            return; // a duplicate job (the queue was slow and the claim ran out): this try was already made
        }

        if ($lead->client->hold_sends || ! $lead->client->is_active) {
            return; // put on hold or turned off while queued: no try used, sent once switched back
        }

        if (! $lead->hasPabblyAddress()) {
            $sender->waitForAddress($lead); // removed while queued, or this page never had one

            return;
        }

        $sender->send($lead);
    }

    /**
     * The job crashed (database error, code bug...). Count it as a try with the
     * error, so the lead moves on to its next try and finally Failed + alert,
     * instead of being queued again forever. A send that was never started
     * because another process held the lead is not counted.
     */
    public function failed(Throwable $e): void
    {
        $message = PabblyResult::redact($e->getMessage());

        Log::error("Lead {$this->leadId}: the send job crashed: {$message}");

        if ($e instanceof LockTimeoutException) {
            return; // nothing was sent; reconcile queues it again after the claim
        }

        try {
            // The same lock as every other status change, and the row read
            // again inside a transaction: it may have been confirmed meanwhile.
            Cache::lock("lead:{$this->leadId}", 10)->block(10, fn () => DB::transaction(fn () => $this->recordCrash($message)));
        } catch (Throwable $inner) {
            report($inner); // reconcile picks the lead up after the claim
        }
    }

    private function recordCrash(string $message): void
    {
        $lead = Lead::whereKey($this->leadId)->lockForUpdate()->first();

        if (! $lead || $lead->isClosed() || ($this->afterAttempts !== null && $lead->attempt_count !== $this->afterAttempts)) {
            return; // the try was recorded after all, or the lead is done
        }

        app(LeadSender::class)->recordCrash($lead, $message);
    }
}
