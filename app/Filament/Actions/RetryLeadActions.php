<?php

namespace App\Filament\Actions;

use App\Filament\Resources\Leads\Schemas\LeadNotice;
use App\Models\Lead;
use App\Services\LeadRetrier;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Livewire\Component;

/** "Retry" for one lead, and for many selected leads. */
class RetryLeadActions
{
    private const DESCRIPTION = 'Gives the lead a fresh set of tries: it goes back to Waiting and is checked '
        .'against EngageFlow (then sent to Pabbly if needed) within a minute.';

    private const NO_ADDRESS = 'No Pabbly webhook address is set: the lead waits until one is added. No try is counted until then.';

    public static function single(): Action
    {
        return Action::make('retry')
            ->label('Retry')
            ->icon(Heroicon::OutlinedArrowPath)
            ->color('warning')
            ->visible(fn (Lead $record) => app(LeadRetrier::class)->canRetry($record))
            ->requiresConfirmation()
            ->modalDescription(function (Lead $record) {
                // As it will be after the retry: with no tries used.
                $retried = clone $record;
                $retried->attempt_count = 0;
                $retried->wait_restarted_at = now();

                $reason = self::waitingFor($retried);

                return $reason === null ? self::DESCRIPTION
                    : 'Gives the lead a fresh set of tries: it goes back to Waiting. '.$reason;
            })
            ->action(function (Lead $record, LeadRetrier $retrier, Component $livewire) {
                $done = $retrier->retry($record);
                $livewire->dispatch('refresh-sidebar'); // the "Failed" badge in the menu

                if (! $done) {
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
            ->modalDescription(fn () => self::DESCRIPTION.' If no EngageFlow data has arrived for a lead\'s client, '
                .'it waits for it, for '.self::maxWait().' at most, and no try is counted until then. Synced and invalid leads are skipped.')
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records, LeadRetrier $retrier, ?Component $livewire = null) {
                $started = now();
                $retried = collect();
                $tried = 0;

                foreach ($records as $lead) {
                    if ($started->diffInSeconds(now()) >= SendLeadActions::BULK_SECONDS) {
                        break;
                    }

                    if ($retrier->retry($lead)) {
                        $retried->push($lead);
                    }

                    $tried++;
                }

                $skipped = $tried - $retried->count();
                $left = $records->count() - $tried;
                $reasons = $retried->map(fn (Lead $lead) => self::waitingFor($lead))->filter();
                $noData = $reasons->filter(fn (string $reason) => $reason === self::noData())->count();
                $noAddress = $reasons->filter(fn (string $reason) => $reason === self::NO_ADDRESS)->count();
                $waiting = $reasons->count() - $noData - $noAddress;
                $livewire?->dispatch('refresh-sidebar');

                $notes = array_filter([
                    $skipped ? "{$skipped} skipped (synced, invalid, already confirmed or busy)." : null,
                    $waiting ? "{$waiting} will only be sent once their client is turned on and not on hold." : null,
                    $noData ? "{$noData} will wait until EngageFlow data arrives for their client, or for ".self::maxWait().' at most. No try is counted until then.' : null,
                    $noAddress ? "{$noAddress} will wait until a Pabbly webhook address is added. No try is counted until then." : null,
                    $left ? SendLeadActions::leftNote($left, 'retried', 'retry') : null,
                ]);

                Notification::make()->title("{$retried->count()} lead(s) queued for a retry")
                    ->body($notes ? implode(' ', $notes) : null)
                    ->status($left ? 'warning' : 'success')
                    ->send();
            });
    }

    /** The longest wait for EngageFlow data, as words: "24 hours". */
    private static function maxWait(): string
    {
        return LeadNotice::maxWaitHours().' hours';
    }

    private static function noData(): string
    {
        return 'The lead waits until EngageFlow data arrives for its client, or for '.self::maxWait().' at most. No try is counted until then.';
    }

    /** Why a retried lead won't be sent yet, or null if nothing stops it. */
    private static function waitingFor(Lead $lead): ?string
    {
        return match (true) {
            ! $lead->client?->is_active => 'The client is turned off: the lead will be sent when the client is turned on.',
            // Before the hold: a client with no address is on hold because of it.
            ! $lead->hasPabblyAddress() => self::NO_ADDRESS,
            (bool) $lead->client->hold_sends => 'The client is on hold: the lead will be sent when the hold is released.',
            ! $lead->engageflowHasSpoken() => self::noData(),
            default => null,
        };
    }
}
