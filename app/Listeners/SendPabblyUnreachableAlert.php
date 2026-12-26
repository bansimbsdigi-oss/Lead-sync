<?php

namespace App\Listeners;

use App\Events\PabblyUnreachable;
use App\Models\Client;
use App\Notifications\PabblyUnreachableNotification;
use App\Services\AlertRecipients;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Warns the team when Lead Sync keeps failing to reach Pabbly (3 sends within
 * 15 minutes), instead of only when leads fail an hour later. At most once per
 * cooldown for the whole app.
 */
class SendPabblyUnreachableAlert implements ShouldQueue
{
    private const COOLDOWN_KEY = 'alert:pabbly-unreachable';

    private const COUNT_KEY = 'alert:pabbly-unreachable:count';

    /** One slow request isn't an outage: alert from this many within the window. */
    public const THRESHOLD = 3;

    public const WINDOW_MINUTES = 15;

    public function __construct(private AlertRecipients $recipients) {}

    public function handle(PabblyUnreachable $event): void
    {
        if (Cache::has(self::COOLDOWN_KEY)) {
            return; // already reported recently
        }

        if ($this->recentFailures() < self::THRESHOLD) {
            return; // maybe a blip: wait for more
        }

        $team = $this->recipients->team();

        if (! $team) {
            Log::warning('Lead Sync: Pabbly is unreachable and no alert recipients are set.', ['error' => $event->error]);

            return;
        }

        $delivered = $this->recipients->deliver($team, new PabblyUnreachableNotification(
            Client::find($event->clientId) ?? new Client(['name' => $event->clientName]),
            $event->error,
        ));

        if ($delivered) {
            Cache::forget(self::COUNT_KEY);
            Cache::put(self::COOLDOWN_KEY, true, now()->addMinutes((int) config('leadsync.alerts.broken_webhook_cooldown_minutes')));
        }
    }

    /** Adds this failure; returns how many fell within the last WINDOW_MINUTES (a sliding window). */
    private function recentFailures(): int
    {
        return Cache::lock(self::COUNT_KEY.':lock', 10)->block(5, function () {
            $from = now()->subMinutes(self::WINDOW_MINUTES)->getTimestamp();
            $times = array_filter((array) Cache::get(self::COUNT_KEY, []), fn ($time) => $time >= $from);
            $times = array_slice([...array_values($times), now()->getTimestamp()], -self::THRESHOLD);

            Cache::put(self::COUNT_KEY, $times, now()->addMinutes(self::WINDOW_MINUTES));

            return count($times);
        });
    }
}
