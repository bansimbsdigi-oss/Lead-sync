<?php

namespace App\Console\Commands;

use App\Enums\LeadStatus;
use App\Jobs\ProcessEngageflowLead;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\SyncAttempt;
use App\Models\WebhookLog;
use App\Notifications\AlertNotification;
use App\Notifications\ClientHealthNotification;
use App\Services\AlertRecipients;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Hourly. Looks for things that quietly stopped working:
 *   - Pabbly accepts a client's leads, but EngageFlow's webhook has gone quiet
 *   - many EngageFlow contacts are dated outside the allowed time
 *   - a landing page that used to get leads has had none for days (broken form?)
 *   - leads waiting because their client is on hold or switched off
 * Each problem is reported at most once per cooldown.
 */
#[Signature('leads:health-check')]
#[Description('Warn about quiet EngageFlow webhooks or landing pages, and leads left waiting')]
class CheckClientHealth extends Command
{
    public function handle(AlertRecipients $recipients): int
    {
        $team = $recipients->team();

        if (! $team) {
            Log::warning('Lead Sync: the hourly health check is skipped because no alert recipients are set.');
            $this->warn('No team alert recipients are set; skipping.');

            return self::SUCCESS;
        }

        $warned = 0;

        foreach (Client::with('landingPages')->get() as $client) {
            // One client's error must not stop the check for the others.
            try {
                /** @var array<string, string> $problems cooldown key => message */
                // A switched-off client gets no other warnings.
                $problems = array_filter([
                    "leads-waiting:{$client->id}" => $this->leadsWaiting($client),
                    ...$client->is_active ? [
                        "engageflow-quiet:{$client->id}" => $this->engageflowQuiet($client),
                        "engageflow-misdated:{$client->id}" => $this->engageflowMisdated($client),
                        ...$client->landingPages->where('is_active', true)
                            ->mapWithKeys(fn (LandingPage $page) => ["lp-quiet:{$page->id}" => $this->pageQuiet($page)])
                            ->all(),
                    ] : [],
                ]);
                $problems = array_filter($problems, fn (string $key) => ! $this->coolingDown($key), ARRAY_FILTER_USE_KEY);

                if (! $problems) {
                    continue;
                }

                // The cooldown starts only once someone was told.
                if ($recipients->deliver($team, new ClientHealthNotification($client, array_values($problems)))) {
                    array_map($this->startCooldown(...), array_keys($problems));
                    $warned++;
                } else {
                    $this->error("Could not send the health warning for {$client->name}: tried again next hour.");
                }
            } catch (Throwable $e) {
                report($e);
                $this->error("Health check failed for {$client->name}: {$e->getMessage()}");
            }
        }

        $this->info("Health warnings sent for {$warned} client(s).");

        return self::SUCCESS;
    }

    /** Nothing is sent while a client is on hold or off: don't let that be forgotten. */
    private function leadsWaiting(Client $client): ?string
    {
        if ($client->is_active && ! $client->hold_sends) {
            return null;
        }

        $hours = max(1, (int) config('leadsync.alerts.held_leads_hours'));
        $open = $client->leads()->whereIn('status', LeadStatus::open());
        $oldest = (clone $open)->min('created_at');

        if (! $oldest || Carbon::parse($oldest, config('app.timezone'))->gt(now()->subHours($hours))) {
            return null;
        }

        $why = $client->is_active
            ? 'the client is on hold. Reason: '.($client->hold_reason ?: 'put on hold by hand (no reason saved)')
            : 'the client is switched off';

        return "{$open->count()} lead(s) are waiting and not being sent, the oldest for more than {$hours} hours, because {$why}";
    }

    private function engageflowQuiet(Client $client): ?string
    {
        // On hold: nothing is sent to Pabbly, so EngageFlow has nothing to report.
        if ($client->hold_sends) {
            return null;
        }

        $hours = (int) config('leadsync.alerts.engageflow_silent_hours');
        $since = now()->subHours($hours);

        // A lead that was only just sent can't have been confirmed yet.
        $wait = (int) config('leadsync.alerts.engageflow_wait_minutes',
            (int) config('leadsync.grace_minutes') + (int) config('leadsync.breaker.expect_confirmation_minutes'));

        $engageflowSpoke = WebhookLog::where('source', WebhookLog::SOURCE_ENGAGEFLOW)
            ->where('client_id', $client->id)
            ->where('created_at', '>=', $since)
            ->exists();

        if ($engageflowSpoke) {
            // It works again: the next silence is a new problem, not a repeat.
            Cache::forget("alert:health:engageflow-quiet:{$client->id}");

            return null;
        }

        // Only what Pabbly accepted can be expected back from EngageFlow. Sends
        // from before a hold was released don't count, so right after a release
        // there is nothing to expect yet.
        $from = $client->hold_released_at?->gt($since) ? $client->hold_released_at : $since;
        $sent = SyncAttempt::query()
            ->whereBetween('sent_at', [$from, now()->subMinutes($wait)])
            ->whereBetween('status_code', [200, 299])
            ->whereNull('error')
            ->whereHas('lead', fn ($q) => $q->where('client_id', $client->id))
            ->exists();

        if (! $sent) {
            return null;
        }

        return "Leads were sent to Pabbly, but no EngageFlow webhook arrived in the last {$hours} hours. "
            .'Check that EngageFlow\'s webhook for this client is switched on and points to our URL.';
    }

    /** Many contacts matching leads but dated wrong: likely EngageFlow's clock or "updated_at". */
    private function engageflowMisdated(Client $client): ?string
    {
        $count = (int) Cache::get(ProcessEngageflowLead::misdatedKey($client->id, now()));

        // The first run of a day also reports what built up late the day before.
        if (now()->hour === 0) {
            $count = max($count, (int) Cache::get(ProcessEngageflowLead::misdatedKey($client->id, now()->subDay())));
        }

        if ($count < max(1, (int) config('leadsync.alerts.misdated_contacts_threshold'))) {
            return null;
        }

        return "Many EngageFlow contacts are outside the allowed time ({$count} in a day): check EngageFlow's clock / updated_at.";
    }

    private function pageQuiet(LandingPage $page): ?string
    {
        // Never longer than the webhook log is kept, or there is nothing left to measure from.
        $days = min(
            (int) config('leadsync.alerts.lp_silent_days'),
            max(8, (int) config('leadsync.keep_webhook_logs_days')) - 1,
        );
        $lastLeadAt = WebhookLog::where('source', WebhookLog::SOURCE_LP)
            ->where('landing_page_id', $page->id)
            ->max('created_at');

        // Only pages that used to get leads; a brand new page isn't "quiet".
        if (! $lastLeadAt || now()->subDays($days)->lt($lastLeadAt)) {
            return null;
        }

        $name = AlertNotification::neutraliseLinks($page->name);

        return "Landing page \"{$name}\" has had no leads for {$days}+ days (last one "
            .Carbon::parse($lastLeadAt)->diffForHumans().'). Check that its form still posts to our webhook.';
    }

    /** Already reported within the cooldown. */
    private function coolingDown(string $key): bool
    {
        return Cache::has("alert:health:{$key}");
    }

    private function startCooldown(string $key): void
    {
        Cache::put("alert:health:{$key}", true, now()->addHours((int) config('leadsync.alerts.health_cooldown_hours')));
    }
}
