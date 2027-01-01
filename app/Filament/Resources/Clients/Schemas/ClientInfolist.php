<?php

namespace App\Filament\Resources\Clients\Schemas;

use App\Enums\LeadStatus;
use App\Filament\Resources\Clients\Tables\ClientsTable;
use App\Filament\Support\Display;
use App\Filament\Support\HiddenAttribute;
use App\Filament\Support\WebhookUrl;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\WebhookLog;
use Filament\Actions\Action;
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
                Callout::make('No Pabbly webhook address')
                    ->danger()
                    ->description(ClientsTable::NO_ADDRESS.' Until then its leads wait, and no try is counted.')
                    ->visible(fn (Client $record) => $record->sendsState() === 'none'),
                Callout::make('Some landing pages have no Pabbly address')
                    ->warning()
                    ->description(fn (Client $record) => 'Leads from these pages wait until an address is added: '
                        .self::listNames(self::pagesWithoutAddress($record)))
                    ->visible(fn (Client $record) => self::pagesWithoutAddress($record) !== []),
                Callout::make('Check the webhook addresses below')
                    ->warning()
                    ->description(fn () => 'They are built from the APP_URL setting ('.config('app.url').'), but you opened this panel at '
                        .request()->getSchemeAndHttpHost().'. If APP_URL is wrong, other tools cannot reach these addresses: ask your developer to correct it.')
                    ->visible(fn () => WebhookUrl::differsFromThisSite()),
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
                            // The full secret is only sent to the browser on request.
                            ->suffixAction(self::showSecretAction()),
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
                        TextEntry::make('pabbly_sends')
                            ->label('Pabbly sends')
                            ->state(fn (Client $record) => $record->sendsState())
                            ->badge()
                            ->formatStateUsing(fn (string $state) => ClientsTable::sendsLabel($state))
                            ->color(fn (string $state) => ClientsTable::sendsColor($state)),
                        TextEntry::make('pabbly')
                            ->label('Pabbly webhook URL')
                            ->state(fn (Client $record) => HiddenAttribute::unreadable($record, 'pabbly_webhook_url')
                                ? HiddenAttribute::UNREADABLE
                                : Display::masked($record->pabbly_webhook_url)),
                        TextEntry::make('notify_to')
                            ->label('Client alert email')
                            // Without a channel no copy is sent, whatever address is saved.
                            ->state(fn (Client $record) => $record->notify_channel ? $record->notify_to : null)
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

    private static function showSecretAction(): Action
    {
        return Action::make('showSecret')
            ->label('Show secret')
            ->icon(Heroicon::OutlinedEye)
            ->visible(fn (Client $record) => filled(HiddenAttribute::read($record, 'engageflow_webhook_secret')))
            ->modalHeading('EngageFlow secret')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close')
            ->schema(fn (Client $record) => [
                TextEntry::make('secret')
                    ->hiddenLabel()
                    ->state(HiddenAttribute::read($record, 'engageflow_webhook_secret'))
                    ->helperText('Click it to copy.')
                    ->copyable(),
            ]);
    }

    /**
     * When the client has no address of its own and only some of its landing pages have one:
     * the names of the pages without. Otherwise empty.
     *
     * @return list<string>
     */
    private static function pagesWithoutAddress(Client $record): array
    {
        // The stored values: whether one is set needs no decrypting.
        if (filled($record->getAttributes()['pabbly_webhook_url'] ?? null)) {
            return [];
        }

        $pages = $record->loadMissing('landingPages')->landingPages;
        $without = $pages->filter(fn (LandingPage $page) => blank($page->getAttributes()['pabbly_webhook_url'] ?? null));

        return $without->count() < $pages->count() ? $without->sortBy('name')->pluck('name')->values()->all() : [];
    }

    /** @param  list<string>  $names */
    private static function listNames(array $names): string
    {
        $more = count($names) - 5;

        return implode(', ', array_slice($names, 0, 5)).($more > 0 ? " and {$more} more" : '');
    }
}
