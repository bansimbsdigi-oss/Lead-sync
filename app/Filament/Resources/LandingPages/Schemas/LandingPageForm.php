<?php

namespace App\Filament\Resources\LandingPages\Schemas;

use App\Filament\Resources\LandingPages\Tables\LandingPagesTable;
use App\Filament\Support\HiddenAttribute;
use App\Models\LandingPage;
use App\Rules\SafeWebhookUrl;
use App\Services\FieldMapper;
use Closure;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\StateCasts\KeyValueStateCast;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class LandingPageForm
{
    /** Fields our side understands; the mapping's right-hand values must be one of these. */
    public const TARGETS = ['name', 'email', 'phone', 'first_name', 'last_name'];

    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(1)->components(self::components(withClient: true));
    }

    /** Also used by the landing pages list inside a client (no client picker there). */
    public static function components(bool $withClient): array
    {
        return [
            Section::make('Landing page')
                ->icon(Heroicon::OutlinedWindow)
                ->columns(2)
                ->schema(array_values(array_filter([
                    $withClient ? Select::make('client_id')
                        ->label('Client')
                        ->relationship('client', 'name')
                        ->searchable()
                        ->preload()
                        ->required()
                        // A page stays with its client: its waiting leads would otherwise be
                        // sent to the other client's Pabbly. Disabled fields are not saved.
                        ->disabled(fn (?LandingPage $record) => (bool) $record?->exists)
                        ->helperText(fn (?LandingPage $record) => $record?->exists
                            ? 'Cannot be changed. Add a new page for another client, and turn this one off.'
                            : 'Whose page this is. It cannot be changed later.') : null,
                    TextInput::make('name')
                        ->helperText('A name your team will recognise, such as "Webinar sign-up".')
                        ->required()
                        ->maxLength(255),
                    TextInput::make('url')
                        ->label('Page URL')
                        ->url()
                        ->maxLength(2048)
                        // Saved addresses are left alone, so the page's other settings stay editable.
                        ->rule(fn (?LandingPage $record) => function (string $attribute, $value, Closure $fail) use ($record) {
                            if ($value === $record?->url) {
                                return;
                            }

                            if (! preg_match('#^https?://#i', (string) $value)) {
                                $fail('The page address must start with http:// or https://.');
                            } elseif (LandingPage::urlKey($value) === null) {
                                $fail('Leads could never be matched to this address: use one with a domain name, such as https://coach.com/webinar.');
                            }
                        })
                        ->helperText('Leads sent to the client\'s shared webhook are filed under this page by this address '
                            .'(ignoring www, https and ?utm=... parts).')
                        ->rule(fn (Get $get, ?LandingPage $record, $livewire) => function (string $attribute, $value, Closure $fail) use ($get, $record, $livewire) {
                            $key = LandingPage::urlKey($value);
                            $clientId = $record?->client_id ?? $get('client_id')
                                ?? (method_exists($livewire, 'getOwnerRecord') ? $livewire->getOwnerRecord()?->getKey() : null);

                            if ($key && $clientId && LandingPage::where('client_id', $clientId)->where('url_key', $key)
                                ->when($record, fn ($q) => $q->whereKeyNot($record->id))->exists()) {
                                $fail('Another landing page of this client already has this address.');
                            }
                        }),
                    Toggle::make('is_active')
                        ->label('Active')
                        ->helperText(fn (?LandingPage $record) => $record?->url_key === LandingPage::UNKNOWN_KEY
                            ? LandingPagesTable::UNKNOWN_OFF_WARNING
                            : 'Turned off: this page will refuse new leads.')
                        ->default(true)
                        ->inline(false),
                ]))),

            Section::make('Field mapping')
                ->icon(Heroicon::OutlinedArrowsRightLeft)
                ->description('Only needed when the form uses unusual field names. Common names (email, phone, mobile, '
                    .'full_name, first_name...) are found automatically. Nested fields: contact.mobile')
                ->schema([
                    KeyValue::make('field_mapping')
                        ->label('Form fields to our fields')
                        ->helperText('One row per unusual field: its name in your form, then which of our fields it is.')
                        ->keyLabel('Form field name')
                        ->valueLabel('Our field: '.implode(', ', self::TARGETS))
                        ->addActionLabel('Add field')
                        // The rows as typed: once made into name => field, a repeated name is gone.
                        ->rule(fn () => function (string $attribute, mixed $value, Closure $fail) {
                            $names = [];

                            foreach (is_array($value) && array_is_list($value) ? $value : [] as $row) {
                                $name = trim((string) ($row['key'] ?? ''));
                                // Compared as FieldMapper reads them: case, spaces and "_" don't count.
                                $same = FieldMapper::normalizeKey($name);

                                if ($name !== '' && isset($names[$same])) {
                                    $fail("\"{$name}\" is listed twice. Keep one row for it.");
                                }

                                $names[$same] = true;
                            }
                        })
                        ->rule(fn () => function (string $attribute, mixed $value, Closure $fail) {
                            // The browser sends rows of key and value; stored mappings are key => value.
                            foreach (app(KeyValueStateCast::class)->get($value) as $source => $target) {
                                if (! in_array($target, self::TARGETS, true)) {
                                    $fail("\"{$source}\" must map to one of: ".implode(', ', self::TARGETS).'.');
                                }
                            }
                        }),
                ]),

            Section::make('Sending to EngageFlow (via Pabbly)')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->columns(3)
                ->schema([
                    HiddenAttribute::load(TextInput::make('pabbly_webhook_url'))
                        ->label('Pabbly webhook URL for this page only')
                        ->helperText(fn (?LandingPage $record) => 'Leave empty to use the client\'s Pabbly URL.'
                            .($record?->client?->hold_sends ? ' This page\'s client is on hold: nothing is sent until the hold is released (Clients).' : '')
                            .($record?->client && ! $record->client->is_active ? ' This page\'s client is turned off: nothing is sent until it is turned on.' : ''))
                        ->autocomplete('new-password')
                        ->url()
                        ->rule(fn (?LandingPage $record) => new SafeWebhookUrl(saved: HiddenAttribute::read($record, 'pabbly_webhook_url')))
                        ->password()
                        ->revealable()
                        ->maxLength(2000)
                        ->columnSpanFull(),
                    TextInput::make('list')->helperText('Passed to Pabbly as "list".')->maxLength(255),
                    TextInput::make('tag')->helperText('Passed to Pabbly as "tag".')->maxLength(255),
                    TextInput::make('campaign')->helperText('Passed to Pabbly as "campaign".')->maxLength(255),
                ]),
        ];
    }
}
