<?php

namespace App\Filament\Resources\Leads\Schemas;

use App\Enums\LeadStatus;
use App\Filament\Support\Display;
use App\Models\Lead;
use App\Notifications\AlertNotification;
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
            LeadStatus::Failed => self::lastProblem($lead).' It is not tried again by itself: use Retry to send it again, or Send to Pabbly now to send it straight away.',
            LeadStatus::Invalid => 'It cannot be retried. Check the original submission below and the field mapping of its landing page.',
        };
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

        if (! $lead->engageflowHasSpoken()) {
            return ($lead->attempt_count
                ? 'No EngageFlow data has reached Lead Sync since it was last sent.'
                : 'No EngageFlow data has reached Lead Sync for this client yet.')
                .' It waits, and no try is counted, until EngageFlow sends data.';
        }

        $when = $lead->next_check_at?->isFuture()
            ? 'Next check: '.$lead->next_check_at->copy()->setTimezone(AlertNotification::timezone())
                ->format(Schema::make()->getDefaultDateTimeDisplayFormat()).'.'
            : 'It is due for a check, normally within a minute.';

        $then = $lead->attempt_count >= (int) config('leadsync.max_attempts')
            ? 'If EngageFlow has not confirmed it by then, it is marked Failed.'
            : 'If EngageFlow does not have it by then, it is sent to Pabbly'.($lead->attempt_count ? ' again.' : '.');

        $problem = $lead->status === LeadStatus::Sent ? self::lastProblem($lead) : '';

        return trim("{$problem} {$when} {$then}");
    }

    /** Why the latest send went wrong, without any address: webhook paths are secrets. */
    private static function lastProblem(Lead $lead): string
    {
        $error = $lead->syncAttempts->sortBy('id')->last()?->error;

        return $error ? 'Last send: '.Str::finish(Str::limit(Display::hideUrls($error), 300), '.') : '';
    }
}
