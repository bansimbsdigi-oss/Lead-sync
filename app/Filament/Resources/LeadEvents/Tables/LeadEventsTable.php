<?php

namespace App\Filament\Resources\LeadEvents\Tables;

use App\Enums\LeadEventType;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Support\FiltersAbove;
use App\Filament\Support\PeriodFilter;
use App\Filament\Support\ReceivedBetweenFilter;
use App\Models\LeadEvent;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class LeadEventsTable
{
    public static function configure(Table $table): Table
    {
        return FiltersAbove::apply($table)
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['client', 'landingPage', 'lead:id,created_at']))
            ->columns([
                TextColumn::make('created_at')
                    ->label('When')
                    ->dateTime()
                    ->sinceTooltip()
                    ->sortable(),
                TextColumn::make('event')
                    ->badge(),
                // Email under the name; a lead without a name shows it in the name's place.
                TextColumn::make('name')
                    ->label('Lead')
                    ->searchable(['name', 'email'], isIndividual: true)
                    ->description(fn (LeadEvent $record) => $record->name ? $record->email : null)
                    ->placeholder(fn (LeadEvent $record) => $record->email ?: '-'),
                TextColumn::make('phone')
                    ->searchable(query: fn (Builder $query, string $search) => LeadResource::wherePhoneMatches($query, $search), isIndividual: true)
                    // The whole term is one number: "+91 - 98765" must not be split into words.
                    ->splitIndividualSearchTerms(false)
                    ->copyable()
                    ->placeholder('-'),
                TextColumn::make('client.name')
                    ->label('Client')
                    ->searchable(isIndividual: true, isGlobal: false)
                    ->placeholder('(deleted)'),
                TextColumn::make('landingPage.name')
                    ->label('Landing page')
                    ->searchable(isIndividual: true, isGlobal: false)
                    ->placeholder('(deleted)')
                    ->toggleable(),
                TextColumn::make('detail')
                    ->searchable(isIndividual: true, isGlobal: false)
                    ->wrap()
                    ->limit(150)
                    ->tooltip(fn (?string $state) => mb_strlen((string) $state) > 150 ? $state : null)
                    ->placeholder('-'),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                FiltersAbove::client(),
                PeriodFilter::make(),
                SelectFilter::make('event')
                    ->options(LeadEventType::class)
                    ->multiple(),
                SelectFilter::make('landingPage')
                    ->label('Landing page')
                    ->attribute('landing_page_id')
                    ->options(fn () => LeadResource::landingPageOptions())
                    ->searchable(),
                ReceivedBetweenFilter::make('Date'),
            ])
            // Only while the lead exists (and is not a newer one with a reused number).
            ->recordUrl(fn (LeadEvent $record) => $record->lead && $record->lead->created_at->lte($record->created_at)
                ? LeadResource::getUrl('view', ['record' => $record->lead_id])
                : null)
            // Paused while a pop-up is open, so it isn't redrawn under the reader.
            ->poll(fn ($livewire) => filled($livewire->mountedActions) ? null : '30s')
            ->emptyStateHeading('No history to show')
            ->emptyStateDescription('What happens to leads is listed here: received, sent, synced, failed and deleted. If you searched or filtered, try clearing that.')
            ->emptyStateIcon(Heroicon::OutlinedClock);
    }
}
