<?php

namespace App\Filament\Resources\WebhookLogs;

use App\Filament\Resources\WebhookLogs\Pages\ListWebhookLogs;
use App\Filament\Resources\WebhookLogs\Pages\ViewWebhookLog;
use App\Filament\Resources\WebhookLogs\Schemas\WebhookLogInfolist;
use App\Filament\Resources\WebhookLogs\Tables\WebhookLogsTable;
use App\Models\WebhookLog;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/** Every raw webhook received, for debugging field mapping and EngageFlow payloads. Read-only. */
class WebhookLogResource extends Resource
{
    // "Landing pages", not "Landing Pages": the same spelling as the menu.
    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $pluralModelLabel = 'Webhook logs';

    protected static ?string $model = WebhookLog::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static string|UnitEnum|null $navigationGroup = 'Logs';

    protected static ?string $navigationLabel = 'Webhook logs';

    /**
     * Webhooks of the last 24 hours that are not processed and need a look:
     * they have an error, were given up on, or have sat untouched long enough
     * to be stuck (the same age RetryStuckWebhooks uses).
     * The menu badge, the "Needs a look" tab and the filter all use this.
     */
    public static function needsALook(Builder $query): Builder
    {
        $staleBefore = now()->subMinutes((int) config('leadsync.webhook_stale_minutes'));

        return $query
            // Naming the sources lets the database use the (source, created_at) index.
            ->whereIn('source', [WebhookLog::SOURCE_LP, WebhookLog::SOURCE_ENGAGEFLOW])
            ->where('created_at', '>=', now()->subDay())
            ->whereNull('processed_at')
            ->where(fn (Builder $query) => $query
                ->whereNotNull('error')
                ->orWhereNotNull('gave_up_at')
                ->orWhere('updated_at', '<=', $staleBefore));
    }

    public static function getNavigationBadge(): ?string
    {
        $count = self::needsALook(WebhookLog::query())->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Webhooks from the last 24 hours that need a look';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function infolist(Schema $schema): Schema
    {
        return WebhookLogInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return WebhookLogsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWebhookLogs::route('/'),
            'view' => ViewWebhookLog::route('/{record}'),
        ];
    }
}
