<?php

namespace App\Filament\Resources\Clients\Tables;

use App\Enums\LeadStatus;
use App\Filament\Actions\DeleteClientAction;
use App\Models\Client;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ClientsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withCount([
                'landingPages',
                'leads as waiting_count' => fn (Builder $q) => $q->whereIn('status', LeadStatus::open()),
                'leads as failed_count' => fn (Builder $q) => $q->where('status', LeadStatus::Failed),
            ])->withSum('syncedTallies as synced_count', 'count'))
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('landing_pages_count')
                    ->label('Pages')
                    ->sortable(),
                TextColumn::make('waiting_count')
                    ->label('In progress')
                    ->badge()
                    ->color('info'),
                TextColumn::make('synced_count')
                    ->label('Synced')
                    ->tooltip('Confirmed by EngageFlow, all time')
                    ->formatStateUsing(fn ($state) => (int) $state)
                    ->default(0)
                    ->badge()
                    ->color('success'),
                TextColumn::make('failed_count')
                    ->label('Failed')
                    ->badge()
                    ->color(fn (int $state) => $state > 0 ? 'danger' : 'gray'),
                TextColumn::make('is_active')
                    ->label('Active')
                    ->badge()
                    ->formatStateUsing(fn (bool $state) => $state ? 'Active' : 'Off')
                    ->color(fn (bool $state) => $state ? 'success' : 'gray')
                    ->icon(fn (bool $state) => $state ? Heroicon::OutlinedCheckCircle : Heroicon::OutlinedPauseCircle),
                TextColumn::make('hold_sends')
                    ->label('Pabbly sends')
                    ->badge()
                    ->formatStateUsing(fn (bool $state) => $state ? 'On hold' : 'Sending')
                    ->color(fn (bool $state) => $state ? 'warning' : 'success')
                    ->icon(fn (bool $state) => $state ? Heroicon::OutlinedHandRaised : Heroicon::OutlinedPaperAirplane)
                    ->tooltip(fn (Client $record) => $record->hold_sends
                        ? ($record->hold_reason ?: 'Leads are collected and matched, but not sent to Pabbly') : null),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sinceTooltip()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('Active')
                    ->trueLabel('Active')
                    ->falseLabel('Off'),
                TernaryFilter::make('hold_sends')
                    ->label('On hold')
                    ->trueLabel('On hold')
                    ->falseLabel('Sending'),
            ])
            ->defaultSort('name')
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                ActionGroup::make([...self::switchActions(), DeleteClientAction::make()]),
            ])
            ->emptyStateHeading('No clients yet')
            ->emptyStateDescription('Add a client to get its webhooks and start collecting leads.')
            ->emptyStateIcon(Heroicon::OutlinedBuildingOffice2);
    }

    /**
     * Also used by the client's view page. Each action sets one fixed value, never "the opposite of now": a hold
     * applied automatically while a pop-up is open must not be undone by it.
     * Saving the model does the rest (see Client::booted()).
     *
     * @return list<Action>
     */
    public static function switchActions(): array
    {
        return [
            Action::make('turnOn')
                ->label('Turn on')
                ->icon(Heroicon::OutlinedPlayCircle)
                ->color('success')
                ->visible(fn (Client $record) => ! $record->is_active)
                ->requiresConfirmation()
                ->modalHeading(fn (Client $record) => "Turn on {$record->name}?")
                ->modalDescription('Leads are sent to Pabbly again, including the ones waiting (unless sends are on hold).')
                ->successNotificationTitle('Client turned on')
                ->action(function (Client $record, Action $action) {
                    $record->update(['is_active' => true]);
                    $action->success();
                }),
            Action::make('turnOff')
                ->label('Turn off')
                ->icon(Heroicon::OutlinedPauseCircle)
                ->color('danger')
                ->visible(fn (Client $record) => $record->is_active)
                ->requiresConfirmation()
                ->modalHeading(fn (Client $record) => "Turn off {$record->name}?")
                ->modalDescription('Leads are still collected and EngageFlow confirmations recorded, but nothing is sent to Pabbly until the client is back on.')
                ->successNotificationTitle('Client turned off')
                ->action(function (Client $record, Action $action) {
                    $record->update(['is_active' => false]);
                    $action->success();
                }),
            Action::make('holdSends')
                ->label('Hold sends')
                ->icon(Heroicon::OutlinedHandRaised)
                ->color('warning')
                ->visible(fn (Client $record) => ! $record->hold_sends)
                ->requiresConfirmation()
                ->modalHeading(fn (Client $record) => "Hold Pabbly sends for {$record->name}?")
                ->modalDescription('Leads are still collected and matched, but nothing is sent to Pabbly until you release the hold.')
                ->successNotificationTitle('Sends are on hold')
                ->action(function (Client $record, Action $action) {
                    $record->update(['hold_sends' => true]);
                    $action->success();
                }),
            Action::make('releaseHold')
                ->label('Release hold')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->color('success')
                ->visible(fn (Client $record) => $record->hold_sends)
                ->requiresConfirmation()
                ->modalHeading(fn (Client $record) => "Release the hold for {$record->name}?")
                ->modalDescription(fn (Client $record) => trim(($record->hold_reason ? "Put on hold automatically. {$record->hold_reason} " : '')
                    .'The waiting leads are then sent to Pabbly'.($record->is_active ? '.' : ' once the client is turned on.')))
                ->successNotificationTitle('Hold released')
                ->action(function (Client $record, Action $action) {
                    $record->update(['hold_sends' => false]);
                    $action->success();
                }),
        ];
    }
}
