<?php

namespace App\Filament\Actions;

use App\Enums\LeadEventType;
use App\Enums\LeadStatus;
use App\Models\Lead;
use App\Models\LeadEvent;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

/** "Delete" for leads that are given up on (Failed, Invalid): one, or many selected. */
class DeleteLeadActions
{
    private const STATUSES = [LeadStatus::Failed, LeadStatus::Invalid];

    private const DESCRIPTION = 'Permanently deletes the lead with its sign-ups and send history. It cannot be undone. '
        .'A short record (name, email, phone) stays in Sync history, and the original submission '
        .'stays in the webhook logs, until they are cleaned up.';

    public static function single(): Action
    {
        return Action::make('deleteLead')
            ->label('Delete')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->visible(fn (Lead $record) => in_array($record->status, self::STATUSES, true))
            ->requiresConfirmation()
            ->modalHeading('Delete this lead?')
            ->modalDescription(self::DESCRIPTION)
            ->successNotificationTitle('Lead deleted')
            ->action(function (Lead $record, Action $action, Component $livewire) {
                $deleted = self::delete($record);
                $livewire->dispatch('refresh-sidebar'); // the "Failed" badge in the menu

                if (! $deleted) {
                    Notification::make()->title('Could not delete this lead')
                        ->body('It changed meanwhile, or a send is still running. Refresh and try again.')
                        ->warning()->send();

                    return;
                }

                $action->success();
            });
    }

    public static function bulk(): BulkAction
    {
        return BulkAction::make('deleteLead')
            ->label('Delete selected')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Delete the selected leads?')
            ->modalDescription(self::DESCRIPTION.' Only failed and invalid leads are deleted; others are skipped.')
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records, Component $livewire) {
                $started = now();
                $deleted = $tried = 0;

                foreach ($records as $lead) {
                    if ($started->diffInSeconds(now()) >= SendLeadActions::BULK_SECONDS) {
                        break;
                    }

                    $deleted += (int) self::delete($lead);
                    $tried++;
                }

                $skipped = $tried - $deleted;
                $left = $records->count() - $tried;
                $livewire->dispatch('refresh-sidebar');

                $notes = array_filter([
                    $skipped ? "{$skipped} skipped (not failed or invalid, or busy)." : null,
                    $left ? SendLeadActions::leftNote($left, 'deleted', 'delete') : null,
                ]);

                Notification::make()->title("{$deleted} lead(s) deleted")
                    ->body($notes ? implode(' ', $notes) : null)
                    ->status($left ? 'warning' : 'success')
                    ->send();
            });
    }

    private static function delete(Lead $lead): bool
    {
        // The lead's lock: not while it is being retried or sent.
        return (bool) Cache::lock("lead:{$lead->id}", 10)->get(fn () => DB::transaction(function () use ($lead) {
            $current = Lead::whereKey($lead->id)->lockForUpdate()->first();

            if (! $current || ! in_array($current->status, self::STATUSES, true)) {
                return false;
            }

            $by = auth()->user();
            LeadEvent::record($current, LeadEventType::Deleted, $by ? "Deleted by {$by->name}" : 'Deleted by hand', $by);

            // Its sign-ups and send attempts go with it (cascading foreign keys).
            return $current->delete();
        }));
    }
}
