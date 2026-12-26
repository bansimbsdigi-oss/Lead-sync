<?php

namespace App\Filament\Resources\Leads\Tables;

use App\Enums\LeadStatus;
use App\Filament\Actions\DeleteLeadActions;
use App\Filament\Actions\RetryLeadActions;
use App\Filament\Actions\SendLeadActions;
use App\Filament\Support\ReceivedBetweenFilter;
use App\Models\Lead;
use App\Models\LeadField;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class LeadsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            // Without the original submission: it can be large, and the list reloads often.
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->select(array_map($query->getModel()->qualifyColumn(...), [
                    'id', 'client_id', 'landing_page_id', 'name', 'email', 'phone', 'fields', 'status', 'attempt_count',
                    'first_sent_at', 'next_check_at', 'engageflow_id', 'synced_at', 'notified_at', 'created_at', 'updated_at',
                ]))
                ->with(['client', 'landingPage']))
            ->columns([
                TextColumn::make('created_at')
                    ->label('Received')
                    ->dateTime()
                    ->sinceTooltip()
                    ->sortable(),
                // Email under the name; a lead without a name shows it in the name's place.
                TextColumn::make('name')
                    ->searchable(['name', 'email'])
                    ->description(fn (Lead $record) => $record->email)
                    ->placeholder(fn (Lead $record) => $record->email ?: '-'),
                TextColumn::make('email')
                    ->copyable()
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('phone')
                    ->searchable()
                    ->copyable()
                    ->placeholder('-'),
                TextColumn::make('client.name')
                    ->label('Client')
                    ->sortable(),
                TextColumn::make('landingPage.name')
                    ->label('Landing page')
                    ->placeholder('(deleted)')
                    ->toggleable(),
                TextColumn::make('status')
                    ->badge()
                    ->tooltip(fn (LeadStatus $state) => $state->getDescription())
                    ->sortable(),
                TextColumn::make('attempt_count')
                    ->label('Tries')
                    ->alignCenter(),
                TextColumn::make('next_check_at')
                    ->label('Next check')
                    ->since()
                    ->dateTimeTooltip()
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('synced_at')
                    ->label('Synced at')
                    ->dateTime()
                    ->sinceTooltip()
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                ...self::fieldColumns(),
            ])
            // The list of form fields can get long.
            ->columnManagerMaxHeight('24rem')
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->options(LeadStatus::class)
                    ->multiple(),
                SelectFilter::make('client')
                    ->relationship('client', 'name')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('landingPage')
                    ->label('Landing page')
                    ->relationship('landingPage', 'name')
                    ->searchable()
                    ->preload(),
                ReceivedBetweenFilter::make(),
            ])
            // Paused while a pop-up is open, so it isn't redrawn under the reader.
            ->poll(fn ($livewire) => filled($livewire->mountedActions) ? null : '30s')
            ->emptyStateHeading('No leads to show')
            ->emptyStateDescription('Leads appear here when a landing page sends one. If you searched or filtered, try clearing that.')
            ->emptyStateIcon(Heroicon::OutlinedUserGroup)
            ->recordActions([
                ViewAction::make(),
                SendLeadActions::single(),
                RetryLeadActions::single(),
                DeleteLeadActions::single(),
            ])
            ->toolbarActions([
                SendLeadActions::bulk(),
                RetryLeadActions::bulk(),
                DeleteLeadActions::bulk(),
            ]);
    }

    /**
     * One column per form field, hidden until switched on.
     *
     * @return array<TextColumn>
     */
    private static function fieldColumns(): array
    {
        return LeadField::unmerged()
            ->orderBy('label')
            ->orderBy('id')
            ->get()
            // Named by id: a key is free text, and a name with a dot means a relation.
            ->map(fn (LeadField $field) => TextColumn::make("field_{$field->id}")
                ->label($field->label)
                ->state(fn (Lead $record) => $record->fieldValue($field->key))
                ->limit(40)
                ->tooltip(fn (?string $state) => mb_strlen((string) $state) > 40 ? $state : null)
                ->placeholder('-')
                ->toggleable(isToggledHiddenByDefault: true))
            ->all();
    }
}
