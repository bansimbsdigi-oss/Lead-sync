<?php

namespace App\Console\Commands;

use App\Jobs\ProcessEngageflowLead;
use App\Jobs\ProcessLpLead;
use App\Models\WebhookLog;
use App\Notifications\WebhooksNotProcessedNotification;
use App\Services\AlertRecipients;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Safety net for webhooks we answered "received" but could not process
 * (a database error, a lock timeout, a crashed worker). Each is queued again
 * up to leadsync.webhook_retries times; after that the team is alerted.
 * Processing twice is harmless: the jobs skip a log that is already processed.
 */
class RetryStuckWebhooks extends Command
{
    protected $signature = 'webhooks:retry
        {--given-up : Also try again, right now, the webhooks it already gave up on (after fixing the cause)}';

    protected $description = 'Queue again the webhooks whose processing failed, and alert about the ones that keep failing';

    public function handle(AlertRecipients $recipients): int
    {
        $maxRetries = (int) config('leadsync.webhook_retries');
        $queued = 0;
        $givingUp = collect();

        if ($this->option('given-up')) {
            WebhookLog::whereNull('processed_at')->whereNotNull('gave_up_at')->chunkById(200, function ($logs) use (&$queued) {
                foreach ($logs as $log) {
                    $log->update(['gave_up_at' => null, 'retries' => 0]);
                    $this->queue($log);
                    $queued++;
                }
            });
        }

        WebhookLog::stuck()->with('client')->chunkById(200, function ($logs) use ($maxRetries, &$queued, $givingUp) {
            foreach ($logs as $log) {
                if ($log->retries >= $maxRetries) {
                    $givingUp->push($log);

                    continue;
                }

                $this->queue($log);
                $queued++;
            }
        });

        $gaveUp = $givingUp->isNotEmpty() && $this->alertTeam($givingUp, $recipients) ? $givingUp->count() : 0;

        $this->info("Queued again {$queued}, gave up on {$gaveUp}.");

        return self::SUCCESS;
    }

    private function queue(WebhookLog $log): void
    {
        $log->update(['retries' => $log->retries + 1]); // also restarts the stale timer

        match ($log->source) {
            WebhookLog::SOURCE_LP => ProcessLpLead::dispatch($log->id),
            WebhookLog::SOURCE_ENGAGEFLOW => ProcessEngageflowLead::dispatch($log->id),
        };
    }

    /** Marks them given up only once the alert went out, so a failed alert is tried again next run. */
    private function alertTeam(Collection $logs, AlertRecipients $recipients): bool
    {
        $team = $recipients->team();

        if ($team) {
            // Each channel on its own: one that works is enough to mark them.
            if (! $recipients->deliver($team, new WebhooksNotProcessedNotification($logs))) {
                $this->error('Could not send the alert: the next run tries again (see the log).');

                return false;
            }
        } elseif ($recipients->configured()) {
            // Someone should hear of these: keep them until the setting is fixed.
            Log::error('Lead Sync: webhooks could not be processed and none of the alert addresses is valid (LEADSYNC_ALERT_EMAILS): not marked given up.', [
                'webhook_log_ids' => $logs->pluck('id')->all(),
            ]);
            $this->error('No valid alert address: fix LEADSYNC_ALERT_EMAILS. The next run tries again.');

            return false;
        } else {
            Log::error('Lead Sync: webhooks could not be processed and no alert recipients are set.', [
                'webhook_log_ids' => $logs->pluck('id')->all(),
            ]);
        }

        WebhookLog::whereKey($logs->pluck('id')->all())->update(['gave_up_at' => now()]);

        return true;
    }
}
