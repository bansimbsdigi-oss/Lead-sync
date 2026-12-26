<?php

namespace App\Filament\Resources\Clients\Schemas;

use App\Enums\LeadStatus;
use App\Filament\Support\Display;
use App\Filament\Support\HiddenAttribute;
use App\Filament\Support\WebhookUrl;
use App\Models\Client;
use App\Models\WebhookLog;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class ClientInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Callout::make('Pabbly sends are on hold')
                    ->warning()
                    ->description(fn (Client $record) => $record->hold_reason
                        ?: 'Leads are collected and matched, but not sent to Pabbly until the hold is released.')
                    ->visible(fn (Client $record) => $record->hold_sends),
                Callout::make('This client is turned off')
                    ->danger()
                    ->description('Leads are still collected, but nothing is sent to Pabbly until the client is turned on.')
                    ->visible(fn (Client $record) => ! $record->is_active),

                Section::make('Landing page webhook')
                    ->icon(Heroicon::OutlinedGlobeAlt)
                    ->description('One webhook for all of this client\'s landing pages. Put it in every page\'s form, '
                        .'and send the page address with each lead (a field named page_url). Each lead is filed under '
                        .'the landing page with that address; a new address creates the landing page automatically.')
                    ->schema([
                        TextEntry::make('lp_webhook_url')
                            ->label('Webhook URL')
                            ->state(fn (Client $record) => $record->lp_webhook_key ? WebhookUrl::make('webhooks.client-lp', $record->lp_webhook_key) : null)
                            ->placeholder('Not created yet. Ask your developer to update the app.')
                            ->copyable(),
                    ]),

                Section::make('EngageFlow webhook')
                    ->icon(Heroicon::OutlinedKey)
                    ->description('Paste these into this client\'s EngageFlow webhook settings.')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('engageflow_url')
                            ->label('Webhook URL')
                            ->state(fn (Client $record) => WebhookUrl::make('webhooks.engageflow', $record->client_key))
                            ->copyable()
                            ->columnSpanFull(),
                        TextEntry::make('engageflow_secret')
                            ->label('Secret')
                            ->state(fn (Client $record) => HiddenAttribute::unreadable($record, 'engageflow_webhook_secret')
                                ? HiddenAttribute::UNREADABLE
                                : Display::masked($record->engageflow_webhook_secret))
                            ->copyable(fn (Client $record) => filled(HiddenAttribute::read($record, 'engageflow_webhook_secret')))
                            ->copyableState(fn (Client $record) => HiddenAttribute::read($record, 'engageflow_webhook_secret')),
                        TextEntry::make('last_engageflow_webhook')
                            ->label('Last EngageFlow webhook')
                            ->state(fn (Client $record) => WebhookLog::where('source', WebhookLog::SOURCE_ENGAGEFLOW)
                                ->where('client_id', $record->id)->max('created_at'))
                            ->since()
                            ->dateTimeTooltip()
                            ->placeholder('Never'),
                    ]),

                Section::make('Settings')
                    ->icon(Heroicon::OutlinedCog6Tooth)
                    ->columns(3)
                    ->schema([
                        TextEntry::make('name'),
                        IconEntry::make('is_active')->label('Active')->boolean(),
                        TextEntry::make('hold_sends')
                            ->label('Pabbly sends')
                            ->badge()
                            ->formatStateUsing(fn (bool $state) => $state ? 'On hold' : 'Sending')
                            ->color(fn (bool $state) => $state ? 'warning' : 'success'),
                        TextEntry::make('pabbly')
                            ->label('Pabbly webhook URL')
                            ->state(fn (Client $record) => HiddenAttribute::unreadable($record, 'pabbly_webhook_url')
                                ? HiddenAttribute::UNREADABLE
                                : Display::masked($record->pabbly_webhook_url)),
                        TextEntry::make('notify_to')
                            ->label('Client alert email')
                            ->placeholder('None'),
                        TextEntry::make('created_at')->dateTime()->sinceTooltip(),
                    ]),

                Section::make('Leads')
                    ->icon(Heroicon::OutlinedInboxStack)
                    ->columns(5)
                    ->schema(collect(LeadStatus::cases())->map(fn (LeadStatus $status) => TextEntry::make("count_{$status->value}")
                        ->label($status->getLabel())
                        ->state(fn (Client $record) => $status === LeadStatus::Synced
                            ? (int) $record->syncedTallies()->sum('count') // matched leads are deleted; counted here
                            : $record->leads()->where('status', $status)->count())
                        ->badge()
                        ->color($status->getColor())
                    )->all()),
            ]);
    }
}
