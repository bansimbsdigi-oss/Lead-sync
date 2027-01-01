<?php

namespace App\Filament\Resources\WebhookLogs\Schemas;

use App\Enums\WebhookSource;
use App\Filament\Support\CopyTextAction;
use App\Filament\Support\Display;
use App\Models\WebhookLog;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class WebhookLogInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Webhook')
                    ->icon(Heroicon::OutlinedInboxArrowDown)
                    ->columns(3)
                    ->schema([
                        TextEntry::make('source')
                            ->badge()
                            ->formatStateUsing(fn (string $state) => WebhookSource::tryFrom($state)?->getLabel() ?? $state)
                            ->color(fn (string $state) => WebhookSource::tryFrom($state)?->getColor() ?? 'gray')
                            ->icon(fn (string $state) => WebhookSource::tryFrom($state)?->getIcon()),
                        TextEntry::make('client.name')->label('Client')->placeholder('-'),
                        TextEntry::make('landingPage.name')->label('Landing page')->placeholder('-'),
                        TextEntry::make('created_at')->label('Received')->dateTime()->sinceTooltip(),
                        TextEntry::make('processed_at')->label('Processed')->dateTime()->sinceTooltip()->placeholder('Not yet'),
                        TextEntry::make('ip')->label('IP')->placeholder('-'),
                        TextEntry::make('error')->label('Problem')->color('danger')->placeholder('None')->columnSpanFull(),
                    ]),

                Section::make('Body')
                    ->icon(Heroicon::OutlinedCodeBracket)
                    ->headerActions([
                        CopyTextAction::make('copyBody', fn (WebhookLog $record) => Display::prettyJson($record->payload)),
                    ])
                    ->schema([
                        TextEntry::make('payload_json')
                            ->label('Body')
                            ->hiddenLabel()
                            ->state(fn (WebhookLog $record) => Display::json($record->payload))
                            ->html(),
                    ]),

                Section::make('Headers')
                    ->icon(Heroicon::OutlinedQueueList)
                    ->headerActions([
                        CopyTextAction::make('copyHeaders', fn (WebhookLog $record) => Display::prettyJson($record->headers)),
                    ])
                    ->collapsed()
                    ->schema([
                        TextEntry::make('headers_json')
                            ->label('')
                            ->state(fn (WebhookLog $record) => Display::json($record->headers))
                            ->html(),
                    ]),
            ]);
    }
}
