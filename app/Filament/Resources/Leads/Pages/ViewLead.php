<?php

namespace App\Filament\Resources\Leads\Pages;

use App\Filament\Actions\DeleteLeadActions;
use App\Filament\Actions\RetryLeadActions;
use App\Filament\Actions\SendLeadActions;
use App\Filament\Resources\Leads\LeadResource;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Enums\Width;

class ViewLead extends ViewRecord
{
    protected static string $resource = LeadResource::class;

    protected Width|string|null $maxContentWidth = Width::FiveExtraLarge;

    protected function getHeaderActions(): array
    {
        return [
            SendLeadActions::single(),
            RetryLeadActions::single(),
            DeleteLeadActions::single()->successRedirectUrl(LeadResource::getUrl('index')),
        ];
    }
}
