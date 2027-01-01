<?php

namespace App\Filament\Resources\WebhookLogs\Tables;

use App\Enums\WebhookSource;
use App\Filament\Resources\WebhookLogs\WebhookLogResource;
use App\Filament\Support\FiltersAbove;
use App\Filament\Support\PeriodFilter;
use App\Filament\Support\ReceivedBetweenFilter;
use App\Models\WebhookLog;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class WebhookLogsTable
{
    public static function configure(Table $table): Table
    {
        return FiltersAbove::apply($table)
            // Without the body and headers: they can be large, and the list reloads often.
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->select(array_map($query->getModel()->qualifyColumn(...), [
                    'id', 'source', 'client_id', 'landing_page_id', 'ip', 'processed_at', 'error', 'created_at', 'updated_at',
                ]))
                ->with(['client', 'landingPage']))
            ->columns([
                TextColumn::make('created_at')
                    ->label('Received')
                    ->dateTime()
                    ->sinceTooltip()
                    ->sortable(),
                TextColumn::make('source')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => WebhookSource::tryFrom($state)?->getLabel() ?? $state)
                    ->color(fn (string $state) => WebhookSource::tryFrom($state)?->getColor() ?? 'gray')
                    ->icon(fn (string $state) => WebhookSource::tryFrom($state)?->getIcon()),
                TextColumn::make('client.name')
                    ->label('Client')
                    ->searchable(isIndividual: true, isGlobal: false)
                    ->placeholder('-'),
                TextColumn::make('landingPage.name')
                    ->label('Landing page')
                    ->searchable(isIndividual: true, isGlobal: false)
                    ->placeholder('-'),
                IconColumn::make('processed')
                    ->label('Processed')
                    ->state(fn (WebhookLog $record) => filled($record->processed_at))
                    ->boolean(),
                TextColumn::make('error')
                    ->searchable(isIndividual: true)
                    ->limit(60)
                    ->tooltip(fn (WebhookLog $record) => $record->error)
                    ->placeholder('-')
                    ->color('danger'),
                TextColumn::make('ip')
                    ->label('IP')
                    ->searchable(isIndividual: true)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                FiltersAbove::client(),
                PeriodFilter::make(),
                SelectFilter::make('source')->options(WebhookSource::class),
                TernaryFilter::make('processed')
                    ->label('Processed')
                    ->queries(
                        true: fn (Builder $q) => $q->whereNotNull('processed_at'),
                        false: fn (Builder $q) => $q->whereNull('processed_at'),
                    ),
                TernaryFilter::make('has_error')
                    ->label('Has a problem')
                    ->queries(
                        true: fn (Builder $q) => $q->whereNotNull('error'),
                        false: fn (Builder $q) => $q->whereNull('error'),
                    ),
                Filter::make('needs_a_look')
                    ->label('Needs a look (last 24 hours)')
                    ->toggle()
                    ->query(fn (Builder $query) => WebhookLogResource::needsALook($query)),
                ReceivedBetweenFilter::make(),
            ])
            // Paused while a pop-up is open, so it isn't redrawn under the reader.
            ->poll(fn ($livewire) => filled($livewire->mountedActions) ? null : '30s')
            ->emptyStateHeading('No webhooks to show')
            ->emptyStateDescription('Every webhook received is listed here. If you searched or filtered, try clearing that.')
            ->emptyStateIcon(Heroicon::OutlinedInboxArrowDown)
            ->recordActions([
                ViewAction::make(),
            ]);
    }
}
