<?php

namespace App\Filament\Resources\Clients\Pages;

use App\Filament\Actions\DeleteClientAction;
use App\Filament\Actions\SendTestLeadAction;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Clients\Tables\ClientsTable;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Enums\Width;

class ViewClient extends ViewRecord
{
    protected static string $resource = ClientResource::class;

    protected Width|string|null $maxContentWidth = Width::FiveExtraLarge;

    protected function getHeaderActions(): array
    {
        return [
            ...ClientsTable::switchActions(),
            SendTestLeadAction::make(),
            EditAction::make(),
            DeleteClientAction::make(),
        ];
    }
}
