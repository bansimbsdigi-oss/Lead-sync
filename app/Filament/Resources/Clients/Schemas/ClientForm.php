<?php

namespace App\Filament\Resources\Clients\Schemas;

use App\Filament\Support\HiddenAttribute;
use App\Models\Client;
use App\Rules\SafeWebhookUrl;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;

class ClientForm
{
    private const MIN_SECRET_LENGTH = 24;

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Client')
                    ->icon(Heroicon::OutlinedBuildingOffice2)
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->helperText('Shown in lists, alerts and on the dashboard.')
                            ->required()
                            ->maxLength(255),
                        Toggle::make('is_active')
                            ->label('Active')
                            ->helperText('Turned off: leads are still collected and EngageFlow confirmations recorded, but nothing is sent to Pabbly until it is back on.')
                            ->default(true)
                            ->inline(false),
                        Toggle::make('hold_sends')
                            ->label('Hold Pabbly sends')
                            ->helperText(fn ($record) => $record?->hold_reason
                                ? ($record->hold_reason === Client::NO_PABBLY_HOLD
                                    ? $record->hold_reason
                                    : 'Put on hold automatically. '.$record->hold_reason.' Turn this off once Pabbly and EngageFlow work again.')
                                : 'For setting up a new client: leads are collected and matched, but nothing is sent '
                                    .'to Pabbly until you turn this off. Then the waiting leads are sent.')
                            ->inline(false),
                    ]),

                Section::make('Pabbly')
                    ->icon(Heroicon::OutlinedPaperAirplane)
                    ->description('Optional for now. Where this client\'s unconfirmed leads are sent. A landing page can override it. '
                        .'Left empty, the client starts on hold: leads are collected and wait until you add the address.')
                    ->schema([
                        HiddenAttribute::load(TextInput::make('pabbly_webhook_url'))
                            ->label('Pabbly webhook URL')
                            ->helperText('The "Webhook by Pabbly" trigger address of this client\'s workflow. It must start with https://.')
                            ->url()
                            ->rule(fn (?Client $record) => new SafeWebhookUrl(saved: HiddenAttribute::read($record, 'pabbly_webhook_url')))
                            ->password()
                            ->revealable()
                            ->autocomplete('new-password') // never the browser's saved sign-in password
                            ->maxLength(2000)
                            ->placeholder('https://connect.pabbly.com/workflow/sendwebhookdata/...'),
                    ]),

                Section::make('EngageFlow webhook')
                    ->icon(Heroicon::OutlinedKey)
                    ->description('EngageFlow must send this secret with every webhook: in the X-Webhook-Secret header, '
                        .'or as an HMAC-SHA256 signature in X-Engageflow-Signature.')
                    ->schema([
                        HiddenAttribute::load(TextInput::make('engageflow_webhook_secret'))
                            ->label('Webhook secret')
                            ->helperText('Copy exactly this value into EngageFlow. At least 24 characters, no spaces. Changes apply once you save.')
                            ->password()
                            ->revealable()
                            ->autocomplete('new-password')
                            // An unreadable one can stay: the old APP_KEY may still be put back.
                            ->required(fn (?Client $record) => ! HiddenAttribute::unreadable($record, 'engageflow_webhook_secret'))
                            ->maxLength(255)
                            // Only a changed secret is checked and trimmed: a saved one keeps working as it is.
                            ->rule(fn (?Client $record) => function (string $attribute, $value, Closure $fail) use ($record) {
                                if ($value === HiddenAttribute::read($record, 'engageflow_webhook_secret')) {
                                    return;
                                }

                                $secret = trim((string) $value);

                                if (preg_match('/\s/u', $secret)) {
                                    $fail('The secret cannot contain spaces.');
                                } elseif (mb_strlen($secret) < self::MIN_SECRET_LENGTH) {
                                    $fail('The secret must be at least '.self::MIN_SECRET_LENGTH.' characters.');
                                }
                            })
                            ->dehydrateStateUsing(fn (?string $state, ?Client $record) => $state === null
                                || $state === HiddenAttribute::read($record, 'engageflow_webhook_secret') ? $state : trim($state))
                            ->default(fn () => Str::random(48))
                            ->suffixAction(
                                Action::make('generateSecret')
                                    ->icon(Heroicon::OutlinedArrowPath)
                                    ->tooltip('Generate a new secret (EngageFlow must be updated too)')
                                    // Only a saved secret is in use, so only editing needs the warning.
                                    ->requiresConfirmation(fn (string $operation) => $operation === 'edit')
                                    ->modalHeading(fn (string $operation) => $operation === 'edit' ? 'Generate a new secret?' : null)
                                    ->modalDescription(fn (string $operation) => $operation === 'edit'
                                        ? 'It only takes effect when you save, and EngageFlow must then be updated with the new secret.' : null)
                                    ->action(fn (Set $set) => $set('engageflow_webhook_secret', Str::random(48)))
                            ),
                    ]),

                Section::make('Client alerts')
                    ->icon(Heroicon::OutlinedBellAlert)
                    ->description('Optional. Our team always gets every alert; this sends the client a copy about their own leads '
                        .'(only when client alerts are turned on in the app settings).')
                    ->columns(2)
                    ->schema([
                        Select::make('notify_channel')
                            ->label('Channel')
                            ->options(['mail' => 'Email'])
                            ->helperText('How the client gets its copy of alerts.')
                            ->requiredWith('notify_to')
                            ->validationMessages(['required_with' => 'Choose a channel, or clear the email: without a channel no copy is sent.'])
                            ->placeholder('None'),
                        TextInput::make('notify_to')
                            ->label('Email')
                            ->helperText('Needed when a channel is chosen.')
                            ->email()
                            ->requiredWith('notify_channel'),
                    ]),
            ]);
    }
}
