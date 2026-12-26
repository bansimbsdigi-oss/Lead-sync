<?php

namespace App\Filament\Support;

use App\Notifications\AlertNotification;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * "Received between": whole days as the team sees them. Times are stored in
 * UTC, so the days are turned into a UTC range (which can also use the index).
 */
class ReceivedBetweenFilter
{
    /** @param  string  $label  what the date is of, for the field names */
    public static function make(string $label = 'Received'): Filter
    {
        return Filter::make('received')
            ->schema([
                DatePicker::make('from')->label("{$label} from"),
                DatePicker::make('until')->label("{$label} until"),
            ])
            ->query(function (Builder $query, array $data): Builder {
                $column = $query->getModel()->qualifyColumn('created_at');

                if ($from = self::day($data['from'] ?? null)) {
                    $query->where($column, '>=', self::stored($from));
                }

                if ($until = self::day($data['until'] ?? null)) {
                    $query->where($column, '<', self::stored($until->addDay()));
                }

                return $query;
            })
            ->indicateUsing(function (array $data) use ($label): array {
                $indicators = [];

                foreach (['from' => "{$label} from", 'until' => "{$label} until"] as $field => $text) {
                    if ($day = self::day($data[$field] ?? null)) {
                        $indicators[] = Indicator::make("{$text} {$day->format('M j, Y')}")->removeField($field);
                    }
                }

                return $indicators;
            });
    }

    /** Midnight at the start of the chosen day in the team's timezone; null if unset or not a date. */
    private static function day(mixed $value): ?Carbon
    {
        // The value can come from the address bar, so it may be anything.
        if (! is_string($value) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $part)
            || ! checkdate((int) $part[2], (int) $part[3], (int) $part[1])) {
            return null;
        }

        return Carbon::create((int) $part[1], (int) $part[2], (int) $part[3], 0, 0, 0, AlertNotification::timezone());
    }

    /** The same moment as the database holds it (the app timezone, UTC). */
    private static function stored(Carbon $time): Carbon
    {
        return $time->startOfDay()->setTimezone(config('app.timezone'));
    }
}
