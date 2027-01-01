<?php

namespace App\Filament\Widgets;

use App\Services\SystemHealth;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Bottom of the dashboard: are cron, the lead check and the queue running? */
class SystemHealthOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 5;

    protected ?string $heading = 'System';

    protected ?string $description = 'The background jobs that check and send leads.';

    protected ?string $pollingInterval = '60s';

    protected function getStats(): array
    {
        $report = app(SystemHealth::class)->report();
        $scheduler = $report['scheduler'];
        $queue = $report['queue'];

        $cron = Stat::make('Scheduler', match (true) {
            $scheduler['last_run'] === null => 'Never ran',
            $scheduler['minutes_ago'] < 1 => 'Running',
            default => $scheduler['last_run']->diffForHumans(),
        })
            ->icon(Heroicon::OutlinedCalendar)
            ->description($scheduler['ok'] ? 'Runs every minute' : 'Not running: leads are not checked or sent. Check the cron job, or ask your developer.')
            ->color($scheduler['ok'] ? 'success' : 'danger');

        $waiting = Stat::make('Queue', $queue['waiting'] === null ? ucfirst($queue['connection']) : $queue['waiting'].' waiting')
            ->icon(Heroicon::OutlinedQueueList)
            ->description(match (true) {
                $queue['stuck'] => "Stuck: oldest job waiting {$queue['oldest_minutes']} min",
                $queue['crashing'] => "Moving, but jobs are crashing: {$queue['failed_last_hour']} in the last hour",
                ! $queue['ok'] => 'Cannot be checked: the database did not answer',
                $queue['oldest_minutes'] !== null => "Oldest waiting {$queue['oldest_minutes']} min",
                default => 'Moving',
            })
            ->color($queue['ok'] ? 'success' : 'danger');

        $reconcile = $report['reconcile'];
        $leads = $report['leads'];
        $leadCheck = Stat::make('Lead check', $leads['overdue'] ? "{$leads['overdue']} overdue" : ($reconcile['ok'] ? 'Running' : 'Not running'))
            ->icon(Heroicon::OutlinedArrowPath)
            ->description(match (true) {
                ! $reconcile['ok'] => ($reconcile['last_success'] ? 'The lead check last ran '.$reconcile['last_success']->diffForHumans() : 'The lead check has not run yet')
                    .'. Ask your developer to check the error log.',
                (bool) $leads['overdue'] => 'Leads are more than '.config('leadsync.overdue_lead_minutes').' min past their check time',
                default => 'Every minute, nothing overdue',
            })
            ->color($reconcile['ok'] && $leads['ok'] ? 'success' : 'danger');

        $failed = Stat::make('Crashed jobs', $queue['failed'] ?? 0)
            ->icon(Heroicon::OutlinedBugAnt)
            ->description($queue['failed']
                ? ($queue['failed_last_hour'] ? "{$queue['failed_last_hour']} in the last hour. " : '').'Ask your developer to check the error log and run these jobs again.'
                : 'None')
            ->color(match (true) {
                ! $queue['ok'] && (bool) $queue['failed_last_hour'] => 'danger',
                (bool) $queue['failed'] => 'warning',
                default => 'success',
            });

        $stats = [$cron, $leadCheck, $waiting, $failed];

        // Words, not numbers: a smaller size (see admin.css).
        foreach ([$cron, $leadCheck, $waiting] as $stat) {
            $stat->extraAttributes(['class' => 'ls-stat-text']);
        }

        $app = $report['app'];

        if (! $app['ok']) {
            $stats[] = Stat::make('Settings', 'Problem')
                ->icon(Heroicon::OutlinedCog6Tooth)
                ->description(implode(' ', array_filter([
                    $app['debug_in_production'] ? 'Debug mode is on. Ask your developer to turn it off.' : null,
                    $app['secrets_readable'] ? null : 'Saved Pabbly URLs and secrets can\'t be read because the app key was changed. Ask your developer to restore it.',
                ])))
                ->color('danger')
                ->extraAttributes(['class' => 'ls-stat-text']);
        }

        // A card that reports a problem gets a red (or amber) bar.
        foreach ($stats as $stat) {
            $mark = ['danger' => 'ls-stat-bad', 'warning' => 'ls-stat-warn'][$stat->getColor()] ?? null;

            if ($mark) {
                $stat->extraAttributes(['class' => trim(($stat->getExtraAttributes()['class'] ?? '').' '.$mark)]);
            }
        }

        return $stats;
    }
}
