<?php

namespace App\Filament\Resources\Leads\Schemas;

use App\Enums\LeadStatus;
use App\Filament\Support\Display;
use App\Models\EngageflowLead;
use App\Models\Lead;
use App\Models\LeadField;
use App\Models\LeadSource;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class LeadInfolist
{
    public static function configure(Schema $schema): Schema
    {
        $labels = null;

        // Read once per page, and only if there is a field to name.
        $named = function (?array $fields) use (&$labels): array {
            $labels ??= $fields ? LeadField::pluck('label', 'key')->all() : null;

            $named = [];

            foreach ($fields ?? [] as $key => $value) {
                $named[] = [$labels[$key] ?? (string) $key, is_scalar($value) ? (string) $value : json_encode($value)];
            }

            return $named;
        };

        return $schema
            ->columns(1)
            ->components([
                LeadNotice::make(),

                Section::make('Lead')
                    ->icon(Heroicon::OutlinedUser)
                    ->columns(3)
                    ->schema([
                        TextEntry::make('name')->placeholder('-'),
                        TextEntry::make('email')->copyable()->placeholder('-'),
                        TextEntry::make('phone')->copyable()->placeholder('-'),
                        TextEntry::make('client.name')->label('Client'),
                        TextEntry::make('landingPage.name')->label('First landing page')->placeholder('(deleted)'),
                        TextEntry::make('created_at')->label('Received')->dateTime()->sinceTooltip(),
                    ]),

                Section::make('Form fields')
                    ->icon(Heroicon::OutlinedListBullet)
                    ->columns(3)
                    ->visible(fn (Lead $record) => (bool) $record->fields)
                    ->schema(fn (Lead $record) => self::fieldEntries($named($record->fields))),

                Section::make('Sync status')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->columns(4)
                    ->schema([
                        TextEntry::make('status')
                            ->badge()
                            ->tooltip(fn (LeadStatus $state) => $state->getDescription()),
                        TextEntry::make('attempt_count')->label('Tries used'),
                        TextEntry::make('next_check_at')->label('Next check')->dateTime()->sinceTooltip()->placeholder('-'),
                        TextEntry::make('synced_at')->label('Synced at')->dateTime()->sinceTooltip()->placeholder('-'),
                        TextEntry::make('engageflow_id')->label('EngageFlow id')->copyable()->placeholder('-'),
                        TextEntry::make('engageflow_received')
                            ->label('EngageFlow webhook received')
                            ->state(fn (Lead $record) => $record->engageflow_id
                                ? EngageflowLead::where('client_id', $record->client_id)
                                    ->where('engageflow_id', $record->engageflow_id)->value('received_at')
                                : null)
                            ->dateTime()->sinceTooltip()
                            ->placeholder('-'),
                        TextEntry::make('engageflow_at')
                            ->label('EngageFlow date')
                            ->state(fn (Lead $record) => $record->engageflow_id
                                ? EngageflowLead::where('client_id', $record->client_id)
                                    ->where('engageflow_id', $record->engageflow_id)->value('engageflow_at')
                                : null)
                            ->dateTime()->sinceTooltip()
                            ->placeholder('-'),
                        TextEntry::make('notified_at')->label('Alert sent')->dateTime()->sinceTooltip()->placeholder('-'),
                    ]),

                Section::make('Sends to Pabbly')
                    ->icon(Heroicon::OutlinedPaperAirplane)
                    ->schema([
                        RepeatableEntry::make('syncAttempts')
                            ->label('')
                            ->table([
                                TableColumn::make('Try'),
                                TableColumn::make('Sent'),
                                TableColumn::make('Pabbly answer'),
                                TableColumn::make('Problem'),
                            ])
                            ->schema([
                                TextEntry::make('attempt_no'),
                                TextEntry::make('sent_at')->dateTime()->sinceTooltip(),
                                TextEntry::make('status_code')->placeholder('no answer'),
                                TextEntry::make('error')->formatStateUsing(fn (string $state) => Display::hideUrls($state))->placeholder('-'),
                            ])
                            ->placeholder('Not sent to Pabbly yet.'),
                    ]),

                Section::make('Landing pages submitted on')
                    ->icon(Heroicon::OutlinedGlobeAlt)
                    ->schema([
                        RepeatableEntry::make('sources')
                            ->label('')
                            ->table([
                                TableColumn::make('Landing page'),
                                TableColumn::make('Email given'),
                                TableColumn::make('Phone given'),
                                TableColumn::make('Submitted'),
                                TableColumn::make('Form fields'),
                            ])
                            ->schema([
                                TextEntry::make('landingPage.name')->placeholder('(deleted)'),
                                TextEntry::make('email')->placeholder('-'),
                                TextEntry::make('phone')->placeholder('-'),
                                TextEntry::make('submitted_at')->dateTime()->sinceTooltip(),
                                TextEntry::make('fields')
                                    ->state(fn (LeadSource $record) => array_map(
                                        fn (array $field) => "{$field[0]}: {$field[1]}",
                                        $named($record->fields),
                                    ))
                                    ->listWithLineBreaks()
                                    ->limitList(3)
                                    ->expandableLimitedList()
                                    ->placeholder('-'),
                            ]),
                    ]),

                Section::make('Original submission')
                    ->icon(Heroicon::OutlinedCodeBracket)
                    ->collapsed()
                    ->schema([
                        TextEntry::make('raw')
                            ->label('')
                            ->state(fn (Lead $record) => Display::json($record->raw_payload))
                            ->html(),
                    ]),
            ]);
    }

    /**
     * @param  array<array{0: string, 1: string}>  $fields  label and value
     * @return array<TextEntry>
     */
    private static function fieldEntries(array $fields): array
    {
        return array_map(
            fn (array $field, int $i) => TextEntry::make("field_{$i}")
                ->label($field[0])
                ->state($field[1])
                ->placeholder('-'),
            $fields,
            array_keys($fields),
        );
    }
}
