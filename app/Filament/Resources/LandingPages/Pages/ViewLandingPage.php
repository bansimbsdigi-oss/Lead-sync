<?php

namespace App\Filament\Resources\LandingPages\Pages;

use App\Filament\Actions\SendTestLeadAction;
use App\Filament\Resources\LandingPages\LandingPageResource;
use App\Filament\Resources\LandingPages\Tables\LandingPagesTable;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Enums\Width;

class ViewLandingPage extends ViewRecord
{
    protected static string $resource = LandingPageResource::class;

    protected Width|string|null $maxContentWidth = Width::FiveExtraLarge;

    protected function getHeaderActions(): array
    {
        return [
            ...LandingPagesTable::switchActions(),
            SendTestLeadAction::make(),
            EditAction::make(),
        ];
    }
}
