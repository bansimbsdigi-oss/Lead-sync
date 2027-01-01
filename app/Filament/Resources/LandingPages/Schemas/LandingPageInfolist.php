<?php

namespace App\Filament\Resources\LandingPages\Schemas;

use App\Enums\LeadStatus;
use App\Filament\Support\Display;
use App\Filament\Support\HiddenAttribute;
use App\Filament\Support\WebhookUrl;
use App\Models\LandingPage;
use App\Models\WebhookLog;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\KeyValueEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class LandingPageInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Form webhook')
                    ->icon(Heroicon::OutlinedGlobeAlt)
                    ->description('Set the landing page form to POST its submissions to this URL.')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('webhook_url')
                            ->label('Webhook URL')
                            ->state(fn (LandingPage $record) => WebhookUrl::make('webhooks.lp', $record->lp_key))
                            ->copyable()
                            ->columnSpanFull(),
                        TextEntry::make('last_lead')
                            ->label('Last submission')
                            ->state(fn (LandingPage $record) => WebhookLog::where('source', WebhookLog::SOURCE_LP)
                                ->where('landing_page_id', $record->id)->max('created_at'))
                            ->since()
                            ->dateTimeTooltip()
                            ->placeholder('Never'),
                        IconEntry::make('is_active')->label('Active')->boolean(),
                    ]),

                Section::make('Settings')
                    ->icon(Heroicon::OutlinedCog6Tooth)
                    ->columns(3)
                    ->schema([
                        TextEntry::make('client.name')->label('Client'),
                        TextEntry::make('name'),
                        TextEntry::make('url')->label('Page URL')->url(fn (?string $state) => Display::webUrl($state))->openUrlInNewTab()->placeholder('-'),
                        TextEntry::make('pabbly')
                            ->label('Pabbly webhook URL')
                            ->state(fn (LandingPage $record) => match (true) {
                                HiddenAttribute::unreadable($record, 'pabbly_webhook_url') => HiddenAttribute::UNREADABLE,
                                (bool) $record->pabbly_webhook_url => Display::masked($record->pabbly_webhook_url).' (own)',
                                default => 'Uses the client\'s',
                            }),
                        TextEntry::make('list')->placeholder('-'),
                        TextEntry::make('tag')->placeholder('-'),
                        TextEntry::make('campaign')->placeholder('-'),
                        KeyValueEntry::make('field_mapping')
                            ->label('Field mapping')
                            ->keyLabel('Form field')
                            ->valueLabel('Our field')
                            ->placeholder('Automatic')
                            ->columnSpanFull(),
                    ]),

                // Confirmed leads are deleted by default and only counted per client, so a
                // page has no "Synced" figure then.
                Section::make(fn () => config('leadsync.delete_matched_leads')
                    ? 'Leads not yet confirmed (first submitted here)'
                    : 'Leads (first submitted here)')
                    ->icon(Heroicon::OutlinedInboxStack)
                    ->columns(5)
                    ->schema(collect(LeadStatus::cases())->map(fn (LeadStatus $status) => TextEntry::make("count_{$status->value}")
                        ->label($status->getLabel())
                        ->state(fn (LandingPage $record) => $record->leads()->where('status', $status)->count())
                        ->badge()
                        ->color($status->getColor())
                        ->visible(fn () => $status !== LeadStatus::Synced || ! config('leadsync.delete_matched_leads'))
                    )->all()),
            ]);
    }
}
