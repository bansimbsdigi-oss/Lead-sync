<?php

namespace App\Filament\Actions;

use App\Models\Lead;
use App\Services\LeadRetrier;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;

/** "Retry" for one lead, and for many selected leads. */
class RetryLeadActions
{
    private const DESCRIPTION = 'Gives the lead a fresh set of tries: it goes back to Pending and is checked '
        .'against EngageFlow (then sent to Pabbly if needed) within a minute.';

    public static function single(): Action
    {
        return Action::make('retry')
            ->label('Retry')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('warning')
            ->visible(fn (Lead $record) => app(LeadRetrier::class)->canRetry($record))
            ->requiresConfirmation()
            ->modalDescription(self::DESCRIPTION)
            ->action(function (Lead $record, LeadRetrier $retrier) {
                if (! $retrier->retry($record)) {
                    Notification::make()->title('Could not retry this lead right now')
                        ->body('It was confirmed meanwhile, or a send is still running. Refresh and try again.')
                        ->warning()->send();

                    return;
                }

                Notification::make()->title('Lead queued for a retry')
                    ->body(self::waitingFor($record))
                    ->success()->send();
            });
    }

    public static function bulk(): BulkAction
    {
        return BulkAction::make('retry')
            ->label('Retry selected')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('warning')
            ->requiresConfirmation()
            ->modalDescription(self::DESCRIPTION.' Synced and invalid leads are skipped.')
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records, LeadRetrier $retrier) {
                $retried = $records->filter(fn (Lead $lead) => $retrier->retry($lead));
                $skipped = $records->count() - $retried->count();
                $waiting = $retried->filter(fn (Lead $lead) => self::waitingFor($lead) !== null)->count();

                $notes = array_filter([
                    $skipped ? "{$skipped} skipped (synced, invalid, already confirmed or busy)." : null,
                    $waiting ? "{$waiting} will only be sent once their client is turned on and not on hold." : null,
                ]);

                Notification::make()->title("{$retried->count()} lead(s) queued for a retry")
                    ->body($notes ? implode(' ', $notes) : null)
                    ->success()->send();
            });
    }

    /** Why a retried lead won't be sent yet, or null if nothing stops it. */
    private static function waitingFor(Lead $lead): ?string
    {
        return match (true) {
            ! $lead->client?->is_active => 'The client is turned off: the lead will be sent when the client is turned on.',
            (bool) $lead->client->hold_sends => 'The client is on hold: the lead will be sent when the hold is released.',
            default => null,
        };
    }
}
