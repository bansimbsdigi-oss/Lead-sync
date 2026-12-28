<?php

namespace App\Filament\Resources\Clients\Pages;

use App\Filament\Actions\DeleteClientAction;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Support\ChangedFields;
use App\Filament\Support\HiddenAttribute;
use App\Models\Client;
use Filament\Actions\ViewAction;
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

        // Held only because it had no Pabbly address: now it has one, so the waiting leads can go.
        if (filled($data['pabbly_webhook_url'] ?? null) && $this->getRecord()->hold_reason === Client::NO_PABBLY_HOLD) {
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
