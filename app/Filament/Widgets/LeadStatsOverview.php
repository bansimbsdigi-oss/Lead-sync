<?php

namespace App\Filament\Widgets;

use App\Enums\LeadEventType;
use App\Enums\LeadStatus;
use App\Filament\Resources\Leads\LeadResource;
use App\Models\Lead;
use App\Models\LeadEvent;
use App\Models\SyncedTally;
use App\Notifications\AlertNotification;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Top of the dashboard: how leads are doing right now. */
class LeadStatsOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected ?string $pollingInterval = '30s';

    protected ?string $heading = 'Leads';

    /** All five cards in one row on wide screens. */
    protected int|array|null $columns = ['@md' => 2, '@4xl' => 5, '!@lg' => 5];

    protected function getStats(): array
    {
        // From the history, because confirmed leads are deleted by default. Each
        // person once, however often they signed up. "Today" is the team's day.
        $dayStart = now(AlertNotification::timezone())->startOfDay();
        $today = LeadEvent::whereIn('event', [LeadEventType::Received, LeadEventType::Invalid])
            ->where('created_at', '>=', $dayStart->copy()->setTimezone(config('app.timezone')))
            ->distinct()
            ->count('lead_id');
        $open = Lead::whereIn('status', LeadStatus::open())->count();
        $syncedWeek = SyncedTally::since(now()->subDays(6)); // today and the 6 days before
        $failed = Lead::where('status', LeadStatus::Failed)->count();
        // Whole days in the team's timezone, as the linked list's "Received from" counts them.
        $weekStart = $dayStart->copy()->subDays(6)->startOfDay();
        $invalidWeek = Lead::where('status', LeadStatus::Invalid)
            ->where('created_at', '>=', $weekStart->copy()->setTimezone(config('app.timezone')))
            ->count();

        return [
            Stat::make('Leads today', $today)
                ->description('Signed up today, synced ones too')
                ->icon(Heroicon::OutlinedUserPlus),
            Stat::make('In progress', $open)
                ->description('Waiting or sent, not synced yet')
                ->color('info')
                ->icon(Heroicon::OutlinedClock)
                ->url(LeadResource::getUrl('index', ['filters' => ['status' => ['values' => array_column(LeadStatus::open(), 'value')]]])),
            Stat::make('Synced (7 days)', $syncedWeek)
                ->description((config('leadsync.delete_matched_leads') ? 'Confirmed by EngageFlow, then deleted' : 'Confirmed by EngageFlow').'. UTC days.')
                ->color('success')
                ->icon(Heroicon::OutlinedCheckCircle),
            Stat::make('Failed', $failed)
                ->description($failed ? 'Need a look: open and retry' : 'All good')
                ->color($failed ? 'danger' : 'success')
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->url(LeadResource::getUrl('index', ['tab' => 'failed'])),
            Stat::make('Invalid (7 days)', $invalidWeek)
                ->description('No valid email or phone')
                ->color($invalidWeek ? 'warning' : 'gray')
                ->icon(Heroicon::OutlinedNoSymbol)
                ->url(LeadResource::getUrl('index', ['tab' => 'invalid', 'filters' => ['received' => ['from' => $weekStart->toDateString()]]])),
        ];
    }
}
