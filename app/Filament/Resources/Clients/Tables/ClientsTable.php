<?php

namespace App\Filament\Resources\Clients\Tables;

use App\Enums\LeadStatus;
use App\Filament\Actions\DeleteClientAction;
use App\Filament\Support\ReceivedBetweenFilter;
use App\Models\Client;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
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
                'landingPages as pabbly_pages_count' => fn (Builder $q) => $q->whereNotNull('pabbly_webhook_url'),
                'leads as waiting_count' => fn (Builder $q) => $q->whereIn('status', LeadStatus::open()),
                'leads as failed_count' => fn (Builder $q) => $q->where('status', LeadStatus::Failed),
            ])->withSum('syncedTallies as synced_count', 'count'))
            ->columns([
                TextColumn::make('name')
                    ->searchable(isIndividual: true)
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
                self::sendsColumn(),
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
                ReceivedBetweenFilter::make('Created'),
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

    public const NO_ADDRESS = 'No Pabbly webhook address is set for this client or its landing pages: its leads cannot be sent. Add one (Edit).';

    /** The "Pabbly sends" badge: also on the dashboard. */
    public static function sendsColumn(): TextColumn
    {
        return TextColumn::make('pabbly_sends')
            ->label('Pabbly sends')
            ->state(fn (Client $record) => $record->sendsState())
            ->badge()
            ->formatStateUsing(fn (string $state) => self::sendsLabel($state))
            ->color(fn (string $state) => self::sendsColor($state))
            ->icon(fn (string $state) => match ($state) {
                'hold' => Heroicon::OutlinedHandRaised,
                'none' => Heroicon::OutlinedExclamationTriangle,
                default => Heroicon::OutlinedPaperAirplane,
            })
            ->tooltip(fn (Client $record) => match ($record->sendsState()) {
                'hold' => $record->hold_reason ?: 'Leads are collected and matched, but not sent to Pabbly',
                'none' => self::NO_ADDRESS,
                default => null,
            });
    }

    public static function sendsLabel(string $state): string
    {
        return ['hold' => 'On hold', 'none' => 'No Pabbly address'][$state] ?? 'Sending';
    }

    public static function sendsColor(string $state): string
    {
        return ['hold' => 'warning', 'none' => 'danger'][$state] ?? 'success';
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
                // Nowhere to send yet: released, every lead would use up its tries and fail.
                ->disabled(fn (Client $record) => ! $record->hasPabblyAddress())
                ->tooltip(fn (Client $record) => match (true) {
                    $record->hasPabblyAddress() => null,
                    // Only this hold is released when the address is saved (see Client).
                    $record->hold_reason === Client::NO_PABBLY_HOLD => 'Add a Pabbly webhook address first (Edit). The hold is then released by itself.',
                    default => 'Add a Pabbly webhook address first (Edit). Then press Release hold.',
                })
                ->requiresConfirmation()
                ->modalHeading(fn (Client $record) => "Release the hold for {$record->name}?")
                ->modalDescription(fn (Client $record) => trim(($record->hold_reason && $record->hold_reason !== Client::NO_PABBLY_HOLD ? "Put on hold automatically. {$record->hold_reason} " : '')
                    .'The waiting leads are then sent to Pabbly'.($record->is_active ? '.' : ' once the client is turned on.')))
                ->successNotificationTitle('Hold released')
                ->action(function (Client $record, Action $action) {
                    if (! $record->hasPabblyAddress()) {
                        Notification::make()->title('Not released: no Pabbly webhook address is set.')->warning()->send();

                        return;
                    }

                    $record->update(['hold_sends' => false]);
                    $action->success();
                }),
        ];
    }
}
