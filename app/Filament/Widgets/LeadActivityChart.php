<?php

namespace App\Filament\Widgets;

use App\Models\SyncedTally;
use App\Models\WebhookLog;
use Carbon\CarbonImmutable;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Cache;

/**
 * Form submissions and confirmed leads, last 14 days. Both are grouped by UTC
 * day, because the synced tallies are.
 */
class LeadActivityChart extends ChartWidget
{
    private const DAYS = 14;

    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    protected ?string $heading = 'Last 14 days';

    protected ?string $description = 'Form submissions received and leads synced (confirmed by EngageFlow), per day (UTC).';

    protected ?string $maxHeight = '280px';

    protected ?string $emptyStateHeading = 'No activity in the last 14 days';

    protected ?string $pollingInterval = null;

    protected function getType(): string
    {
        return 'line';
    }

    protected function getData(): array
    {
        // Plain arrays only: the cache unserializes no classes.
        $data = Cache::remember('leadsync:activity-chart:'.self::today()->toDateString(), now()->addMinutes(5), function (): array {
            $confirmed = self::confirmedPerDay(self::DAYS);
            $labels = [];
            $submissions = [];

            foreach (array_keys($confirmed) as $date) {
                $day = CarbonImmutable::parse($date, 'UTC');
                $labels[] = $day->format('M j');
                // One small query per day, each on the (source, created_at) index.
                $submissions[] = WebhookLog::query()
                    ->where('source', WebhookLog::SOURCE_LP)
                    ->where('created_at', '>=', $day)
                    ->where('created_at', '<', $day->addDay())
                    ->count();
            }

            return ['labels' => $labels, 'submissions' => $submissions, 'confirmed' => array_values($confirmed)];
        });

        if (array_sum($data['submissions']) + array_sum($data['confirmed']) === 0) {
            return []; // shows the empty state
        }

        return [
            'labels' => $data['labels'],
            'datasets' => [
                ['label' => 'Form submissions', 'data' => $data['submissions'], 'borderColor' => '#0d9488', 'backgroundColor' => 'rgba(13, 148, 136, 0.12)', 'fill' => true, 'tension' => 0.35],
                ['label' => 'Synced', 'data' => $data['confirmed'], 'borderColor' => '#f59e0b', 'backgroundColor' => 'rgba(245, 158, 11, 0.10)', 'fill' => true, 'tension' => 0.35],
            ],
        ];
    }

    protected function getOptions(): array
    {
        return [
            'scales' => ['y' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]]],
        ];
    }

    /**
     * Confirmed leads per UTC day, oldest first and today last. Read from the
     * tallies: the confirmed leads themselves are deleted by default.
     *
     * @return array<string, int> keyed by date (Y-m-d)
     */
    public static function confirmedPerDay(int $days): array
    {
        $from = self::today()->subDays($days - 1);
        $perDay = [];

        for ($i = 0; $i < $days; $i++) {
            $perDay[$from->addDays($i)->toDateString()] = 0;
        }

        $rows = SyncedTally::query()
            ->where('day', '>=', $from->toDateString())
            ->selectRaw('day, sum(count) as total')
            ->groupBy('day')
            ->toBase()
            ->get();

        foreach ($rows as $row) {
            $date = substr((string) $row->day, 0, 10);

            if (isset($perDay[$date])) {
                $perDay[$date] += (int) $row->total;
            }
        }

        return $perDay;
    }

    private static function today(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->startOfDay();
    }
}
