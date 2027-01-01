<?php

namespace App\Filament\Resources\Clients\Pages;

use App\Filament\Actions\DeleteClientAction;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Support\ChangedFields;
use App\Filament\Support\HiddenAttribute;
use App\Models\Client;
use Filament\Actions\ViewAction;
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
        $data = ChangedFields::only($data, $this->loaded);

        $record = $this->getRecord();
        $hasAddress = array_key_exists('pabbly_webhook_url', $data)
            ? filled($data['pabbly_webhook_url']) || $record->landingPages()->whereNotNull('pabbly_webhook_url')->exists()
            : $record->hasPabblyAddress();

        if (! $hasAddress && ! ($data['hold_sends'] ?? $record->hold_sends)) {
            // Nowhere to send: not on hold, every lead would use up its tries and fail.
            $data['hold_sends'] = true;
            $data['hold_reason'] = Client::NO_PABBLY_HOLD;

            Notification::make()
                ->title('Sends are on hold: no Pabbly webhook address')
                ->body('Leads are collected and wait. Add the address and the hold is released by itself.')
                ->warning()
                ->send();
        } elseif (filled($data['pabbly_webhook_url'] ?? null) && $record->hold_reason === Client::NO_PABBLY_HOLD) {
            // Held only because it had no Pabbly address: now it has one, so the waiting leads can go.
            $data['hold_sends'] = false;
        }

        return $data;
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
            DeleteClientAction::make(),
        ];
    }
}
