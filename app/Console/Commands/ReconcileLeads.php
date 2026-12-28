<?php

namespace App\Console\Commands;

use App\Jobs\SendLeadToPabbly;
use App\Models\Lead;
use App\Services\LeadMatcher;
use App\Services\SystemHealth;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Runs every minute. For each PENDING/SENT lead whose check time has come:
 *   in EngageFlow now?   → SYNCED
 *   no EngageFlow data?  → wait (no try made or counted)
 *   tries left?          → send to Pabbly (again)
 *   no tries left?       → FAILED (Phase 5 sends the alert)
 */
#[Signature('leads:reconcile')]
#[Description('Check waiting leads: confirm, resend to Pabbly, or mark failed')]
class ReconcileLeads extends Command
{
    /** How long a lead stays claimed while its send job waits in the queue. */
    public const CLAIM_MINUTES = 2;

    public function handle(LeadMatcher $matcher, SystemHealth $health): int
    {
        $counts = ['synced' => 0, 'sent' => 0, 'failed' => 0, 'waiting' => 0, 'skipped' => 0, 'errors' => 0];
        $maxAttempts = (int) config('leadsync.max_attempts');

        Lead::dueForCheck()->chunkById(200, function ($leads) use ($matcher, $maxAttempts, &$counts) {
            foreach ($leads as $lead) {
                // Don't wait for a busy lead (a webhook or a send is on it): next minute.
                // One lead's error must not stop the run for all the others.
                try {
                    $outcome = Cache::lock("lead:{$lead->id}", 10)->get(
                        fn () => $this->check($lead, $matcher, $maxAttempts)
                    );
                } catch (Throwable $e) {
                    report($e);
                    $this->error("Lead {$lead->id}: {$e->getMessage()}");
                    $counts['errors']++;

                    continue;
                }

                $counts[$outcome ?: 'skipped']++;

                // Queued only after the lock is released: the job takes the same lock.
                if ($outcome === 'sent') {
                    SendLeadToPabbly::dispatch($lead->id, $lead->attempt_count);
                }
            }
        });

        $matcher->forgetOldUsedContacts();

        // Proof for /health that the lead check really finished, not just started.
        $health->recordReconcileSuccess();

        $this->info(sprintf(
            'Synced %d, sent to Pabbly %d, failed %d, waiting for EngageFlow data %d, skipped (busy or changed) %d.',
            $counts['synced'], $counts['sent'], $counts['failed'], $counts['waiting'], $counts['skipped'],
        ).($counts['errors'] ? " Errors: {$counts['errors']} (see the log)." : ''));

        return self::SUCCESS;
    }

    private function check(Lead $lead, LeadMatcher $matcher, int $maxAttempts): string
    {
        try {
            $lead->refresh();
        } catch (ModelNotFoundException) {
            return 'skipped'; // confirmed and deleted since we picked it
        }

        if ($lead->isClosed() || $lead->next_check_at?->isFuture()) {
            return 'skipped'; // changed since we picked it
        }

        if ($efLead = $matcher->findInEngageflow($lead)) {
            $lead->markSynced($efLead);

            return 'synced';
        }

        // No EngageFlow data yet (ever, or since the latest send): nothing to
        // judge the lead by, so no try is made or counted. Looked at again later.
        if (! $lead->engageflowHasSpoken()) {
            $lead->update(['next_check_at' => now()->addMinutes(max(1, (int) config('leadsync.engageflow_recheck_minutes')))]);

            return 'waiting';
        }

        if ($lead->attempt_count >= $maxAttempts) {
            $lead->markFailed();

            return 'failed';
        }

        // Claim it so the next run doesn't queue it twice. If the send job
        // never runs, the lead comes back after the claim (no try is used).
        $lead->update(['next_check_at' => now()->addMinutes(self::CLAIM_MINUTES)]);

        return 'sent';
    }
}
