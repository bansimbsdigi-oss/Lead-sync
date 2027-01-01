<?php

namespace App\Filament\Actions;

use App\Enums\LeadStatus;
use App\Models\Lead;
use App\Services\LeadSender;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Livewire\Component;

/** "Send to Pabbly now" for a failed lead, and for many selected leads. */
class SendLeadActions
{
    private const DESCRIPTION = 'The lead is sent to Pabbly right now, without waiting. It then shows as Sent '
        .'and waits for EngageFlow to confirm it as usual.';

    /** Working through many leads stops after this many seconds, before the page times out. */
    public const BULK_SECONDS = 20;

    public static function single(): Action
    {
        return Action::make('sendNow')
            ->label('Send to Pabbly now')
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->color('info')
            ->visible(fn (Lead $record) => $record->status === LeadStatus::Failed)
            ->requiresConfirmation()
            ->modalHeading('Send this lead to Pabbly now?')
            ->modalDescription(self::DESCRIPTION)
            ->action(function (Lead $record, LeadSender $sender, Component $livewire) {
                $outcome = $sender->sendByHand($record, auth()->user());
                $livewire->dispatch('refresh-sidebar'); // the "Failed" badge in the menu

                Notification::make()->title($outcome['title'])
                    ->body($outcome['body'])
                    ->status($outcome['ok'] ? 'success' : 'danger')
                    ->send();
            });
    }

    public static function bulk(): BulkAction
    {
        return BulkAction::make('sendNow')
            ->label('Send selected to Pabbly')
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->color('info')
            ->requiresConfirmation()
            ->modalHeading('Send the selected leads to Pabbly now?')
            ->modalDescription(self::DESCRIPTION.' Only failed leads are sent; others are skipped.')
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records, LeadSender $sender, Component $livewire) {
                $failed = $records->filter(fn (Lead $lead) => $lead->status === LeadStatus::Failed);
                $started = now();
                $sent = $tried = 0;
                $problems = [];

                foreach ($failed as $lead) {
                    if ($started->diffInSeconds(now()) >= self::BULK_SECONDS) {
                        break;
                    }

                    $outcome = $sender->sendByHand($lead, auth()->user());
                    $tried++;

                    if ($outcome['ok']) {
                        $sent++;
                    } else {
                        $problems[] = $outcome['body'];
                    }
                }

                $livewire->dispatch('refresh-sidebar');

                $skipped = $records->count() - $failed->count();
                $left = $failed->count() - $tried;

                $notes = array_filter([
                    $problems ? count($problems).' not accepted: '.implode(' ', array_slice(array_unique($problems), 0, 3)) : null,
                    $skipped ? "{$skipped} skipped (not failed)." : null,
                    $left ? self::leftNote($left, 'sent', 'send') : null,
                ]);

                Notification::make()->title("Pabbly accepted {$sent} lead(s)")
                    ->body($notes ? implode(' ', $notes) : null)
                    ->status($problems || $left ? 'warning' : 'success')
                    ->send();
            });
    }

    /** What to say about the leads a bulk action did not get to. */
    public static function leftNote(int $left, string $done, string $do): string
    {
        return "{$left} not {$done} yet, to keep the page from timing out: select them and {$do} again.";
    }
}
