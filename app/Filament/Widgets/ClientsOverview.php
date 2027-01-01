<?php

namespace App\Filament\Widgets;

use App\Enums\LeadStatus;
use App\Filament\Resources\Clients\ClientResource;
use App\Filament\Resources\Clients\Tables\ClientsTable;
use App\Models\Client;
use App\Models\WebhookLog;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/** One row per active client: lead counts and when each webhook last spoke. */
class ClientsOverview extends TableWidget
{
    protected static ?int $sort = 3;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        $lastWebhook = fn (string $source) => WebhookLog::query()
            ->selectRaw('max(created_at)')
            ->whereColumn('webhook_logs.client_id', 'clients.id')
            ->where('source', $source);

        return $table
            ->heading('Clients')
            ->description('Active clients only. Synced today counts the UTC day.')
            ->emptyStateHeading('No active clients')
            ->emptyStateDescription('Add a client, or turn one on, to see its leads here.')
            ->emptyStateIcon(Heroicon::OutlinedBuildingOffice2)
            ->query(
                Client::query()
                    ->where('is_active', true)
                    ->withCount([
                        'landingPages as pabbly_pages_count' => fn (Builder $q) => $q->whereNotNull('pabbly_webhook_url'),
                        'leads as waiting_count' => fn (Builder $q) => $q->whereIn('status', LeadStatus::open()),
                        'leads as failed_count' => fn (Builder $q) => $q->where('status', LeadStatus::Failed),
                    ])
                    ->withSum(['syncedTallies as synced_today_count' => fn (Builder $q) => $q->whereDate('day', now()->toDateString())], 'count')
                    ->addSelect([
                        'last_lp_webhook_at' => $lastWebhook(WebhookLog::SOURCE_LP),
                        'last_engageflow_webhook_at' => $lastWebhook(WebhookLog::SOURCE_ENGAGEFLOW),
                    ])
            )
            ->poll('30s')
            ->defaultSort('failed_count', 'desc')
            ->columns([
                TextColumn::make('name')->label('Client')->searchable(),
                ClientsTable::sendsColumn(),
                TextColumn::make('waiting_count')->label('In progress')->badge()->color('info')->sortable(),
                TextColumn::make('synced_today_count')->label('Synced today')->badge()->color('success')->sortable()
                    ->formatStateUsing(fn ($state) => (int) $state)->default(0),
                TextColumn::make('failed_count')->label('Failed')->badge()
                    ->color(fn (int $state) => $state > 0 ? 'danger' : 'gray')->sortable(),
                TextColumn::make('last_lp_webhook_at')->label('Last landing page lead')->since()->dateTimeTooltip()->placeholder('Never')->sortable(),
                TextColumn::make('last_engageflow_webhook_at')->label('Last EngageFlow webhook')->since()->dateTimeTooltip()->placeholder('Never')->sortable(),
            ])
            ->recordUrl(fn (Client $record) => ClientResource::getUrl('view', ['record' => $record]));
    }
}
