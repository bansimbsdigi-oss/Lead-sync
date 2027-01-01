<?php

namespace App\Filament\Resources\Clients\Pages;

use App\Filament\Resources\Clients\ClientResource;
use App\Models\Client;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Enums\Width;

class CreateClient extends CreateRecord
{
    protected static string $resource = ClientResource::class;

    protected Width|string|null $maxContentWidth = Width::FiveExtraLarge;

    /**
     * No Pabbly address yet: the client starts on hold, so its leads wait
     * instead of using up their tries. Adding the address releases the hold.
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        // A hold switched on by hand keeps no reason: it is not released by itself later.
        if (blank($data['pabbly_webhook_url'] ?? null) && ! ($data['hold_sends'] ?? false)) {
            $data['hold_sends'] = true;
            $data['hold_reason'] = Client::NO_PABBLY_HOLD;
        }

        return $data;
    }
}
