<?php

namespace App\Filament\Resources\Clients\Pages;

use App\Enums\LeadStatus;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Support\ChangedFields;
use App\Filament\Support\HiddenAttribute;
use App\Models\Client;
use Closure;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;

class EditClient extends EditRecord
{
    protected static string $resource = ClientResource::class;

    protected Width|string|null $maxContentWidth = Width::FiveExtraLarge;

    /** @var array<string, string> the record as this form showed it (see ChangedFields) */
    #[Locked]
    public array $loaded = [];

    protected function afterFill(): void
    {
        $this->loaded = ChangedFields::snapshot($this->getRecord());
    }

    /**
     * Save only what was changed here: a form opened before an automatic hold,
     * or before someone else's change, must not undo it.
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        return ChangedFields::only($data, $this->loaded);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        HiddenAttribute::forgetUnreadable($record, $data);

        return parent::handleRecordUpdate($record, $data);
    }

    protected function afterSave(): void
    {
        // Show the record as it is now.
        $this->getRecord()->refresh();
        $this->fillForm();
    }

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            // Deleting a client deletes all its leads and history for good.
            // Not while it is active with leads still waiting. Switched off,
            // it can go: its name then has to be typed.
            DeleteAction::make()
                ->disabled(fn (Client $record) => self::stillSending($record))
                ->tooltip(fn (Client $record) => self::stillSending($record)
                    ? 'This client has leads still being sent: turn it off first (then it can be deleted), or wait until they finish.' : null)
                ->modalDescription(fn (Client $record) => sprintf(
                    'This permanently deletes %s, its %d landing page(s), %d lead(s) (%d still waiting to be sent or confirmed), '
                        .'their send history, synced counts and EngageFlow records. Its webhook addresses stop working. '
                        .'Webhook logs are kept until they are cleaned up. It cannot be undone. '
                        .'To stop it without losing anything, turn it off instead.',
                    $record->name,
                    $record->landingPages()->count(),
                    $record->leads()->count(),
                    self::waitingLeads($record),
                ))
                ->schema(fn (Client $record) => $record->is_active ? [] : [
                    TextInput::make('confirm_name')
                        ->label("Type the client's name to confirm: {$record->name}")
                        ->required()
                        ->rule(fn () => function (string $attribute, $value, Closure $fail) use ($record) {
                            if (trim((string) $value) !== trim($record->name)) {
                                $fail('That is not the client\'s name.');
                            }
                        }),
                ])
                ->before(function (DeleteAction $action, Client $record) {
                    if (self::stillSending($record)) {
                        Notification::make()->title('This client has leads still being sent.')->warning()->send();
                        $action->cancel();
                    }
                }),
        ];
    }

    private static function stillSending(Client $client): bool
    {
        return $client->is_active && self::waitingLeads($client) > 0;
    }

    private static function waitingLeads(Client $client): int
    {
        return $client->leads()->whereIn('status', LeadStatus::open())->count();
    }
}
