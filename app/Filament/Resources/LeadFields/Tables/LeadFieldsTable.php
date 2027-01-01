<?php

namespace App\Filament\Resources\LeadFields\Tables;

use App\Filament\Support\ReceivedBetweenFilter;
use App\Jobs\MergeLeadField;
use App\Models\Lead;
use App\Models\LeadField;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class LeadFieldsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('mergedInto')->withExists('mergedFrom'))
            // Follow a merge that is still running.
            ->poll(fn ($livewire) => filled($livewire->mountedActions) || ! LeadField::where('merging', true)->exists() ? null : '10s')
            ->columns([
                TextColumn::make('label')
                    ->label('Name')
                    ->searchable(isIndividual: true)
                    ->sortable(),
                TextColumn::make('key')
                    ->searchable(isIndividual: true)
                    ->sortable(),
                TextColumn::make('used_as')
                    ->label('Used as')
                    ->state(fn (LeadField $record) => $record->merging
                        ? 'Merging… (into '.self::usedAs($record).')'
                        : self::usedAs($record))
                    ->placeholder('-'),
                TextColumn::make('created_at')
                    ->label('Created')
                    ->date()
                    ->sinceTooltip()
                    ->sortable(),
            ])
            ->filters([
                TernaryFilter::make('merged')
                    ->label('Used as another field')
                    ->queries(
                        true: fn (Builder $q) => $q->whereNotNull('merged_into_id'),
                        false: fn (Builder $q) => $q->whereNull('merged_into_id'),
                    ),
                ReceivedBetweenFilter::make('Created'),
            ])
            ->defaultSort('label')
            ->recordActions([
                EditAction::make(),
                self::merge(),
                self::resumeMerge(),
                self::delete(),
            ])
            ->toolbarActions([
                self::deleteSelected(),
            ])
            ->emptyStateHeading('No lead fields yet')
            ->emptyStateDescription('Extra form fields show up here on their own as landing pages send them.')
            ->emptyStateIcon(Heroicon::OutlinedListBullet);
    }

    /** The name of the field this one was merged into, if it was. */
    private static function usedAs(LeadField $record): ?string
    {
        $target = $record->mergedInto;

        return $target?->merged_into_id === null ? $target?->label : $target->finalField()->label;
    }

    private static function merge(): Action
    {
        return Action::make('merge')
            ->label('Merge into…')
            ->icon(Heroicon::OutlinedArrowsPointingIn)
            ->color('warning')
            ->visible(fn (LeadField $record) => ! $record->merging)
            ->requiresConfirmation()
            ->modalHeading(fn (LeadField $record) => "Merge {$record->label}")
            ->modalDescription('Pick the field its values move to.')
            ->modalSubmitActionLabel('Merge')
            ->schema(fn (LeadField $record) => [
                Select::make('target_id')
                    ->label('Merge into')
                    ->options(fn () => LeadField::unmerged()
                        ->whereKeyNot($record->id)
                        ->orderBy('label')
                        ->get()
                        ->mapWithKeys(fn (LeadField $field) => [$field->id => "{$field->label} ({$field->key})"])
                        ->all())
                    ->searchable()
                    ->optionsLimit(1000)
                    ->required()
                    ->live(),
                Text::make(fn (Get $get): string => self::effects($record, LeadField::find($get('target_id')))),
            ])
            ->action(function (LeadField $record, array $data) {
                $target = LeadField::findOrFail($data['target_id']);

                try {
                    $record->mergeInto($target);
                } catch (InvalidArgumentException $e) {
                    Notification::make()->title('Could not merge')
                        ->body($e->getMessage())
                        ->danger()->send();

                    return;
                }

                Notification::make()->title("{$record->label} merged into {$target->label}")
                    ->body($record->fresh()->merging ? 'The stored values are being moved in the background.' : null)
                    ->success()->send();
            });
    }

    /** What a merge does, in plain words, for the confirm pop-up. */
    private static function effects(LeadField $from, ?LeadField $to): string
    {
        $target = $to?->label ?? 'the field you pick';
        $targetKey = $to?->key ?? 'the other name';

        // Both keys are letters, numbers and "_", so they are safe in a JSON path.
        $both = $to ? Lead::whereNotNull("fields->{$from->key}")->whereNotNull("fields->{$to->key}")->count() : null;
        $where = match ($both) {
            null => 'Where a lead has a value in both',
            0 => 'No lead has a value in both now; if one does',
            default => "{$both} lead(s) have a value in both",
        };

        return "All values of {$from->label} move to {$target}. "
            ."{$where}: {$target}'s value is kept, and a different {$from->label} value stays on the lead "
            ."under its old name \"{$from->key}\" (still shown and sent). "
            ."For every client, Pabbly then receives this field as \"{$targetKey}\" instead of \"{$from->key}\": "
            ."update any workflow that uses \"{$from->key}\". "
            ."New leads that send {$from->label} are saved as {$target}. This cannot be undone.";
    }

    /** For a merge whose job gave up (see "Crashed jobs"): moving again is safe. */
    private static function resumeMerge(): Action
    {
        return Action::make('resumeMerge')
            ->label('Resume merge')
            ->icon(Heroicon::OutlinedPlayCircle)
            ->color('warning')
            ->visible(fn (LeadField $record) => $record->merging)
            ->requiresConfirmation()
            ->modalDescription('Starts moving the values again. Only needed if this field stays on "Merging…".')
            ->successNotificationTitle('Merge queued again')
            ->action(function (LeadField $record, Action $action) {
                MergeLeadField::dispatch($record->id);
                $action->success();
            });
    }

    private const DELETE_DESCRIPTION = 'Only takes the field (and its column) off this list. The values stay on the leads '
        .'and are still sent to Pabbly. A form that sends it again adds it back.';

    private static function delete(): Action
    {
        return Action::make('deleteField')
            ->label('Delete')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->visible(fn (LeadField $record) => $record->isDeletable())
            ->requiresConfirmation()
            ->modalHeading(fn (LeadField $record) => "Delete {$record->label}?")
            ->modalDescription(self::DELETE_DESCRIPTION)
            ->successNotificationTitle('Field deleted')
            ->action(function (LeadField $record, Action $action) {
                if ($record->isDeletable()) {
                    $record->delete();
                    $action->success();
                }
            });
    }

    private static function deleteSelected(): BulkAction
    {
        return BulkAction::make('deleteField')
            ->label('Delete selected')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Delete the selected fields?')
            ->modalDescription(self::DELETE_DESCRIPTION.' Built-in fields and fields used in a merge are skipped.')
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records) {
                $deleted = $records->filter(fn (LeadField $field) => $field->isDeletable() && $field->delete())->count();
                $skipped = $records->count() - $deleted;

                Notification::make()->title("{$deleted} field(s) deleted")
                    ->body($skipped ? "{$skipped} skipped (built in, or used in a merge)." : null)
                    ->success()->send();
            });
    }
}
