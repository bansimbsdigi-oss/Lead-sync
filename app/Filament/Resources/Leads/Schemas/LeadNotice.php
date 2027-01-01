<?php

namespace App\Filament\Resources\Leads\Schemas;

use App\Enums\LeadStatus;
use App\Filament\Support\Display;
use App\Models\Lead;
use App\Notifications\AlertNotification;
use App\Services\LeadSender;
use Carbon\CarbonInterface;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

/** Top of the lead page: its status, what that means and what happens next. */
class LeadNotice
{
    public static function make(): Callout
    {
        return Callout::make(fn (Lead $record) => $record->status->getLabel())
            ->description(fn (Lead $record) => self::text($record))
            ->icon(fn (Lead $record) => $record->status->getIcon())
            ->color(fn (Lead $record) => $record->status->getColor());
    }

    public static function text(Lead $lead): string
    {
        return implode(' ', array_filter([$lead->status->getDescription(), self::next($lead)]));
    }

    private static function next(Lead $lead): ?string
    {
        return match ($lead->status) {
            LeadStatus::Pending, LeadStatus::Sent => self::waiting($lead),
            LeadStatus::Synced => 'Nothing more to do.',
            LeadStatus::Failed => self::lastProblem($lead).' It is not tried again by itself: '.self::failedNext($lead),
            LeadStatus::Invalid => 'It cannot be retried. Check the original submission below and the field mapping of its landing page.',
        };
    }

    /** What to do with a failed lead: what must be fixed first, if anything. */
    private static function failedNext(Lead $lead): string
    {
        $fix = match (true) {
            ! $lead->client?->is_active => 'Turn the client on',
            // Before the hold: a client with no address is on hold because of it.
            ! $lead->hasPabblyAddress() => 'Add a Pabbly webhook address to its landing page or client',
            (bool) $lead->client->hold_sends => 'Release the hold on its client',
            default => null,
        };

        return $fix === null
            ? 'use Retry to send it again, or Send to Pabbly now to send it straight away.'
            : "{$fix} first, then use Retry to send it again.";
    }

    private static function waiting(Lead $lead): string
    {
        // The every-minute check leaves these alone (see Lead::scopeDueForCheck).
        if (! $lead->client?->is_active) {
            return 'Its client is turned off: it is not checked or sent until the client is turned on.';
        }

        if ($lead->client->hold_sends) {
            return 'Its client is on hold: it is not checked or sent until the hold is released.';
        }

        // As the every-minute check does: a lead with tries left waits for an address.
        if ($lead->attempt_count < (int) config('leadsync.max_attempts') && ! $lead->hasPabblyAddress()) {
            return 'No Pabbly webhook address is set for its landing page or client. It waits, and no try is counted, until one is added.';
        }

        $last = $lead->attempt_count ? $lead->syncAttempts->sortBy([['sent_at', 'asc'], ['id', 'asc']])->last() : null;
        $outOfTries = $lead->attempt_count >= (int) config('leadsync.max_attempts');
        $problem = $lead->status === LeadStatus::Sent ? self::lastProblem($lead) : '';

        if (! $lead->engageflowHasSpoken()) {
            return self::waitingForData($lead, $last?->sent_at, $outOfTries);
        }

        $when = $lead->next_check_at?->isFuture()
            ? 'Next check: '.self::time($lead->next_check_at).'.'
            : 'It is due for a check, normally within a minute.';

        $then = $outOfTries
            ? 'If EngageFlow has not confirmed it by then, it is marked Failed.'
            : 'If EngageFlow does not have it by then, it is sent to Pabbly'.($lead->attempt_count ? ' again.' : '.');

        return trim("{$problem} {$when} {$then}");
    }

    /**
     * Nothing to judge the lead by yet: never sent and EngageFlow silent for the client, or
     * nothing new since an accepted send. The limit is the one in Lead::engageflowHasSpoken().
     */
    private static function waitingForData(Lead $lead, ?CarbonInterface $sentAt, bool $outOfTries): string
    {
        $hours = self::maxWaitHours();

        if (! $sentAt) {
            $latest = ($lead->wait_restarted_at ?? $lead->created_at ?? now())->copy()->addHours($hours);

            return 'No EngageFlow data has reached Lead Sync for this client yet. It is sent to Pabbly when data arrives, '
                .'or at '.self::time($latest)." at the latest (after {$hours} hours of waiting).";
        }

        $due = $sentAt->copy()->addMinutes(LeadSender::waitMinutes($lead->attempt_count));
        $step = $outOfTries ? 'marked Failed' : 'sent to Pabbly again';
        $from = $due->isFuture() ? ' after '.self::time($due) : '';

        return "No EngageFlow data since the last send. If it is not confirmed, it is {$step}{$from} once EngageFlow "
            .'sends new data, or at '.self::time($due->copy()->addHours($hours))." at the latest ({$hours} hours later).";
    }

    /** "engageflow_max_wait_hours", read as Lead::engageflowHasSpoken() reads it. */
    public static function maxWaitHours(): int
    {
        $hours = (int) config('leadsync.engageflow_max_wait_hours');

        return $hours > 0 ? $hours : 24;
    }

    private static function time(CarbonInterface $time): string
    {
        return $time->copy()->setTimezone(AlertNotification::timezone())
            ->format(Schema::make()->getDefaultDateTimeDisplayFormat());
    }

    /** Why the latest send went wrong, without any address: webhook paths are secrets. */
    private static function lastProblem(Lead $lead): string
    {
        $error = $lead->syncAttempts->sortBy('id')->last()?->error;

        return $error ? 'Last send: '.Str::finish(Str::limit(Display::hideUrls($error), 300), '.') : '';
    }
}
