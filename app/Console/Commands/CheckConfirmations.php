<?php

namespace App\Console\Commands;

use App\Enums\LeadStatus;
use App\Models\Client;
use App\Models\SyncAttempt;
use App\Models\WebhookLog;
use App\Notifications\AlertNotification;
use App\Notifications\ClientAutoHeldNotification;
use App\Services\AlertRecipients;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Circuit breaker. Only an EngageFlow confirmation stops a lead from being
 * sent again, so if EngageFlow goes silent (webhook off, secret changed,
 * Pabbly workflow paused) every lead is sent 3 times and then fails.
 *
 * Every few minutes: if Pabbly accepted several of a client's leads a while
 * ago, none is confirmed, and EngageFlow has sent nothing since, put the
 * client's sends on hold and tell the team once.
 */
#[Signature('leads:check-confirmations')]
#[Description('Put a client on hold when Pabbly accepts leads but EngageFlow confirms none')]
class CheckConfirmations extends Command
{
    public function handle(AlertRecipients $recipients): int
    {
        $this->retryHoldAlerts($recipients);

        if (! config('leadsync.breaker.enabled')) {
            return self::SUCCESS;
        }

        $held = 0;

        foreach (Client::where('is_active', true)->where('hold_sends', false)->get() as $client) {
            try {
                if ($this->trip($client, $recipients)) {
                    $held++;
                }
            } catch (Throwable $e) {
                report($e);
                $this->error("Confirmation check failed for {$client->name}: {$e->getMessage()}");
            }
        }

        $this->info("Clients put on hold: {$held}.");

        return self::SUCCESS;
    }

    /** A hold whose alert never got through: keep telling the team until it does. */
    private function retryHoldAlerts(AlertRecipients $recipients): void
    {
        foreach (Client::all() as $client) {
            try {
                $key = "leadsync:breaker:unalerted:{$client->id}";

                if (! $client->hold_sends) {
                    Cache::forget($key); // lifted meanwhile
                } elseif (($alert = Cache::get($key))
                    && $recipients->deliver($recipients->team(), new ClientAutoHeldNotification($client, ...$alert))) {
                    Cache::forget($key);
                }
            } catch (Throwable $e) {
                report($e);
                $this->error("Could not send the hold alert for {$client->name}: {$e->getMessage()}");
            }
        }
    }

    /** Sends made before a hold was released don't count against the client again. */
    private function countFrom(Client $client): Carbon
    {
        $from = now()->subMinutes((int) config('leadsync.breaker.window_minutes'));

        return $client->hold_released_at?->gt($from) ? $client->hold_released_at : $from;
    }

    private function trip(Client $client, AlertRecipients $recipients): bool
    {
        $expect = (int) config('leadsync.breaker.expect_confirmation_minutes');

        // Sends Pabbly accepted that EngageFlow should have confirmed by now.
        $accepted = SyncAttempt::query()
            ->whereBetween('sent_at', [$this->countFrom($client), now()->subMinutes($expect)])
            ->whereBetween('status_code', [200, 299])
            ->whereNull('error')
            ->whereHas('lead', fn ($q) => $q->where('client_id', $client->id));

        // Only those sent since EngageFlow was last heard from: an older lead it
        // never confirmed, followed by signs of life, says nothing about now.
        $lastHeard = $this->lastHeardFrom($client);
        $unconfirmed = (clone $accepted)->whereHas('lead', fn ($q) => $q->where('status', '!=', LeadStatus::Synced))
            ->when($lastHeard, fn ($q) => $q->where('sent_at', '>', $lastHeard));

        $leadIds = (clone $unconfirmed)->distinct()->pluck('lead_id');

        if ($leadIds->count() < (int) config('leadsync.breaker.min_leads')) {
            return false;
        }

        $firstSentAt = Carbon::parse((clone $unconfirmed)->min('sent_at'), config('app.timezone'));

        // Only a confirmation since that send shows EngageFlow still works: an
        // earlier one says nothing about a webhook that has stopped since.
        $anyConfirmed = $client->leads()
            ->whereKey((clone $accepted)->select('lead_id'))
            ->where('status', LeadStatus::Synced)
            ->where(fn ($q) => $q->whereNull('synced_at')->orWhere('synced_at', '>=', $firstSentAt))
            ->exists();
        // Confirmed leads are deleted by default: the daily tally still shows
        // when the last confirmation arrived.
        $anyConfirmed = $anyConfirmed || $client->syncedTallies()
            ->where('count', '>', 0)
            ->where('updated_at', '>=', $firstSentAt)
            ->exists();

        $engageflowSpoke = WebhookLog::where('source', WebhookLog::SOURCE_ENGAGEFLOW)
            ->where('client_id', $client->id)
            ->where('created_at', '>=', $firstSentAt)
            ->exists();

        if ($anyConfirmed || $engageflowSpoke) {
            return false;
        }

        $client->update([
            'hold_sends' => true,
            'hold_reason' => "Automatic, {$this->stamp(now())}: Pabbly accepted {$leadIds->count()} lead(s) but EngageFlow confirmed none "
                ."and sent no webhook since the first of those sends ({$this->stamp($firstSentAt)}).",
        ]);

        // Noted before sending, so a failed (or interrupted) alert is sent by a later run.
        $alert = [$leadIds->count(), $this->stamp($firstSentAt)];
        Cache::forever("leadsync:breaker:unalerted:{$client->id}", $alert);

        Log::warning("Lead Sync: {$client->name} put on hold: {$leadIds->count()} accepted sends, no EngageFlow confirmation.");

        if ($recipients->deliver($recipients->team(), new ClientAutoHeldNotification($client, ...$alert))) {
            Cache::forget("leadsync:breaker:unalerted:{$client->id}");
        } else {
            Log::error("Lead Sync: could not tell anyone that {$client->name} was put on hold: the next run tries again.");
        }

        $this->warn("{$client->name}: put on hold.");

        return true;
    }

    /** The latest confirmation or EngageFlow webhook for this client. */
    private function lastHeardFrom(Client $client): ?Carbon
    {
        $times = array_filter([
            WebhookLog::where('source', WebhookLog::SOURCE_ENGAGEFLOW)->where('client_id', $client->id)->max('created_at'),
            $client->leads()->where('status', LeadStatus::Synced)->max('synced_at'),
            $client->syncedTallies()->where('count', '>', 0)->max('updated_at'),
        ]);

        return $times ? Carbon::parse(max($times), config('app.timezone')) : null;
    }

    private function stamp(Carbon $time): string
    {
        return $time->copy()->setTimezone(AlertNotification::timezone())->format('d M H:i');
    }
}
