<?php

namespace App\Listeners;

use App\Events\PabblyWebhookBroken;
use App\Models\Client;
use App\Notifications\PabblyWebhookBrokenNotification;
use App\Services\AlertRecipients;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Alerts the team straight away when a Pabbly webhook looks broken.
 * At most once per Pabbly address per cooldown, so a busy client doesn't flood the inbox.
 */
class SendPabblyWebhookBrokenAlert implements ShouldQueue
{
    public function __construct(private AlertRecipients $recipients) {}

    public function handle(PabblyWebhookBroken $event): void
    {
        // Only the event's plain data: the lead may be matched and deleted by now.
        $team = $this->recipients->team();

        if (! $team) {
            Log::warning("Lead Sync: client {$event->clientId}'s Pabbly webhook looks broken and no alert recipients are set.", [
                'problem' => $event->problem,
            ]);

            return;
        }

        // Per address: one shared by many pages alerts once, two broken ones twice.
        $key = "alert:pabbly-broken:client:{$event->clientId}:url:{$event->urlHash}";

        if (Cache::has($key)) {
            return; // already reported recently
        }

        $delivered = $this->recipients->deliver($team, new PabblyWebhookBrokenNotification(
            Client::find($event->clientId) ?? new Client(['name' => $event->clientName]),
            $event->landingPageName,
            $event->problem,
        ));

        // The cooldown starts only once someone was told: if sending failed,
        // the next broken send tries again.
        if ($delivered) {
            Cache::put($key, true, now()->addMinutes((int) config('leadsync.alerts.broken_webhook_cooldown_minutes')));
        }
    }
}
