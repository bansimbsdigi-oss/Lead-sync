<?php

namespace App\Filament\Support;

use App\Notifications\AlertNotification;
use Filament\Forms\Components\ToggleButtons;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Quick date buttons: "Today", "1 week" and so on. Days are the team's days,
 * and "1 week" means today and the six days before it.
 */
class PeriodFilter
{
    public const ALL = 'all';

    public const OPTIONS = [
        self::ALL => 'All time',
        'today' => 'Today',
        'yesterday' => 'Yesterday',
        '7d' => '1 week',
        '15d' => '15 days',
        '30d' => '30 days',
        '6m' => '6 months',
    ];

    public static function make(): Filter
    {
        return Filter::make('period')
            ->schema([
                ToggleButtons::make('range')
                    ->hiddenLabel()
                    ->options(self::OPTIONS)
                    ->default(self::ALL)
                    ->grouped(),
            ])
            ->query(function (Builder $query, array $data): Builder {
                [$from, $until] = self::bounds($data['range'] ?? null);
                $column = $query->getModel()->qualifyColumn('created_at');

                return $query
                    ->when($from, fn (Builder $query) => $query->where($column, '>=', $from))
                    ->when($until, fn (Builder $query) => $query->where($column, '<', $until));
            })
            ->indicateUsing(function (array $data): array {
                $range = $data['range'] ?? null;

                // The value can come from the address bar, so it may be anything.
                if (! is_string($range) || $range === self::ALL || ! isset(self::OPTIONS[$range])) {
                    return [];
                }

                return [Indicator::make(self::OPTIONS[$range])->removeField('range')];
            });
    }

    /**
     * The start and end of a range as the database holds them (UTC); null is open.
     *
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    public static function bounds(mixed $range): array
    {
        $today = Carbon::now(AlertNotification::timezone())->startOfDay();

        [$from, $until] = match ($range) {
            'today' => [$today, null],
            'yesterday' => [$today->copy()->subDay(), $today],
            '7d' => [$today->copy()->subDays(6), null],
            '15d' => [$today->copy()->subDays(14), null],
            '30d' => [$today->copy()->subDays(29), null],
            '6m' => [$today->copy()->subMonthsNoOverflow(6), null],
            default => [null, null],
        };

        return [
            $from?->setTimezone(config('app.timezone')),
            $until?->setTimezone(config('app.timezone')),
        ];
    }
}
