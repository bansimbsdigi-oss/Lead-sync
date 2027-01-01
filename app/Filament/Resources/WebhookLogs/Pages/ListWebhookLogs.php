<?php

namespace App\Filament\Resources\WebhookLogs\Pages;

use App\Filament\Resources\WebhookLogs\WebhookLogResource;
use App\Filament\Support\IgnoresBadTableInput;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

class ListWebhookLogs extends ListRecords
{
    use IgnoresBadTableInput;

    protected static string $resource = WebhookLogResource::class;

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        return [
            'all' => Tab::make('All')->icon(Heroicon::OutlinedQueueList),
            // The same webhooks the menu badge counts.
            'attention' => Tab::make('Needs a look')
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->badge(fn () => WebhookLogResource::getNavigationBadge())
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => WebhookLogResource::needsALook($query)),
        ];
    }
}
