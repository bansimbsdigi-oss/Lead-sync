<?php

namespace App\Filament\Support;

use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Arr;

/**
 * Lists that hold every client's records show a filter bar above the table:
 * the client picker and the search box, the quick date buttons (where the list has them), and
 * the other filters folded away under "Advanced filter".
 *
 * A choice applies at once. It is not remembered: the dashboard's links set
 * their own filters, and a leftover choice would hide what they point to.
 */
class FiltersAbove
{
    public static function apply(Table $table): Table
    {
        return $table
            ->filtersLayout(FiltersLayout::AboveContent)
            ->filtersFormColumns(1)
            ->deferFilters(false)
            ->filtersFormSchema(function (array $filters): array {
                $more = array_values(Arr::except($filters, ['client', 'period']));

                return array_values(array_filter([
                    // The search box sits beside the client picker; the table's own one is hidden (admin.css).
                    Group::make(array_values(array_filter([
                        $filters['client'] ?? null,
                        View::make('filament.filter-search'),
                    ])))->columns(['sm' => 2, 'lg' => 4]),
                    $filters['period'] ?? null,
                    $more ? Section::make('Advanced filter')
                        ->icon('heroicon-o-adjustments-horizontal')
                        ->schema($more)
                        ->columns(['sm' => 2, 'lg' => 4])
                        ->collapsed()
                        ->compact()
                        ->extraAttributes(['class' => 'ls-filter-more']) : null,
                ]));
            });
    }

    /** "All clients" until one is picked. */
    public static function client(): SelectFilter
    {
        return SelectFilter::make('client')
            ->label('Client')
            ->placeholder('All clients')
            ->relationship('client', 'name')
            ->searchable()
            ->preload()
            ->modifyFormFieldUsing(fn (Select $field) => $field->hiddenLabel());
    }
}
