<?php

namespace App\Console\Commands;

use App\Enums\LeadStatus;
use App\Models\Client;
use App\Models\Lead;
use App\Models\WebhookLog;
use App\Notifications\LeadsFailedDigestNotification;
use App\Notifications\LeadsFailedNotification;
use App\Services\AlertRecipients;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Sends one summary per client about leads that became FAILED or INVALID
 * since the last run, then marks them as reported.
 */
#[Signature('leads:notify-failures')]
#[Description('Send one alert per client about newly failed or unusable leads')]
class NotifyFailedLeads extends Command
{
    public function handle(AlertRecipients $recipients): int
    {
        $leads = Lead::query()
            ->whereIn('status', [LeadStatus::Failed, LeadStatus::Invalid])
            ->whereNull('notified_at')
            ->with(['client', 'landingPage', 'syncAttempts'])
            ->oldest()
            ->get();

        if ($leads->isEmpty()) {
            $this->info('Nothing to report.');

            return self::SUCCESS;
        }

        $team = $recipients->team();
        $reported = 0;
        $byClient = $leads->groupBy('client_id');

        // Many clients at once: one team alert for all, then each client's own copy.
        if ($team && $byClient->count() > (int) config('leadsync.alerts.digest_over_clients')) {
            return $this->sendDigest($recipients, $team, $byClient, $leads->count());
        }

        foreach ($byClient as $clientLeads) {
            /** @var Client $client */
            $client = $clientLeads->first()->client;
            $clientContact = $recipients->client($client);

            if (! $team && ! $clientContact) {
                continue;
            }

            if (! $this->send($recipients, $client, $clientLeads, $team, $clientContact)) {
                $this->error("Could not send the alert for {$client->name}: the next run tries again (see the log).");

                continue; // leave them unreported
            }

            $this->markReported($clientLeads);
            $reported += $clientLeads->count();
        }

        if (! $team) {
            Log::warning('Lead Sync: failed leads are waiting but no alert recipients are set (LEADSYNC_ALERT_EMAILS / LEADSYNC_SLACK_WEBHOOK_URL).');
            $this->warn('No team alert recipients are set: set LEADSYNC_ALERT_EMAILS or LEADSYNC_SLACK_WEBHOOK_URL in .env.');
        }

        $this->info("Reported {$reported} of {$leads->count()} lead(s).");

        return self::SUCCESS;
    }

    /**
     * The team first: if every team channel fails, nothing is marked and the
     * client isn't told yet (so they aren't told twice). True once reported.
     */
    private function send(AlertRecipients $recipients, Client $client, Collection $leads, ?AnonymousNotifiable $team, ?AnonymousNotifiable $clientContact): bool
    {
        $failed = $leads->where('status', LeadStatus::Failed)->values();
        $invalid = $leads->where('status', LeadStatus::Invalid)->values();

        if ($team && ! $recipients->deliver($team, new LeadsFailedNotification($client, $failed, $invalid, $this->engageflowSilent($client)))) {
            return false;
        }

        $clientTold = $recipients->deliver($clientContact, new LeadsFailedNotification($client, $failed, $invalid, forClient: true));

        return $team !== null || $clientTold;
    }

    /** @param Collection<int, Collection<int, Lead>> $byClient */
    private function sendDigest(AlertRecipients $recipients, AnonymousNotifiable $team, Collection $byClient, int $total): int
    {
        $rows = $byClient->map(fn (Collection $clientLeads) => [
            'client' => $clientLeads->first()->client->name,
            'failed' => $clientLeads->where('status', LeadStatus::Failed)->count(),
            'invalid' => $clientLeads->where('status', LeadStatus::Invalid)->count(),
            'engageflow_silent' => $this->engageflowSilent($clientLeads->first()->client),
        ])->values()->all();

        if (! $recipients->deliver($team, new LeadsFailedDigestNotification($rows))) {
            $this->error('Could not send the combined alert: the next run tries again (see the log).');

            return self::SUCCESS; // leave them unreported
        }

        foreach ($byClient as $clientLeads) {
            $client = $clientLeads->first()->client;
            $recipients->deliver($recipients->client($client), new LeadsFailedNotification(
                $client,
                $clientLeads->where('status', LeadStatus::Failed)->values(),
                $clientLeads->where('status', LeadStatus::Invalid)->values(),
                forClient: true,
            ));
            $this->markReported($clientLeads);
        }

        $this->info("Reported {$total} lead(s) for {$byClient->count()} clients in one team alert.");

        return self::SUCCESS;
    }

    /** Not one retried while its alert was going out: if it fails again, that is news. */
    private function markReported(Collection $leads): void
    {
        Lead::whereKey($leads->modelKeys())
            ->whereIn('status', [LeadStatus::Failed, LeadStatus::Invalid])
            ->update(['notified_at' => now()]);
    }

    private function engageflowSilent(Client $client): bool
    {
        return ! WebhookLog::where('source', WebhookLog::SOURCE_ENGAGEFLOW)
            ->where('client_id', $client->id)
            ->where('created_at', '>=', now()->subHours((int) config('leadsync.alerts.engageflow_silent_hours')))
            ->exists();
    }
}
