<?php

namespace App\Filament\Support;

use Illuminate\Support\Arr;

/**
 * For list pages: a hand-edited address such as "?search[]=x" puts a list where
 * text is expected, which gives an error page. Such values are emptied.
 * Filters that hold several choices ("values") are left alone.
 */
trait IgnoresBadTableInput
{
    /** Runs before the table boots, which reads the search and the dates. */
    public function mountIgnoresBadTableInput(): void
    {
        $this->emptyBadSearchAndDates();
    }

    /** Runs after the table boots: its columns say where a column search sits. */
    public function bootedIgnoresBadTableInput(): void
    {
        $this->emptyBadColumnSearches();
    }

    public function updatedIgnoresBadTableInput(): void
    {
        $this->emptyBadSearchAndDates();
        $this->emptyBadColumnSearches();
    }

    private function emptyBadSearchAndDates(): void
    {
        if (! is_string($this->tableSearch)) {
            $this->tableSearch = '';
        }

        foreach ($this->tableFilters ?? [] as $name => $filter) {
            foreach (['from', 'until'] as $field) {
                if (is_array($filter) && isset($filter[$field]) && ! is_string($filter[$field])) {
                    $this->tableFilters[$name][$field] = null;
                }
            }
        }
    }

    private function emptyBadColumnSearches(): void
    {
        foreach ($this->getTable()->getColumns() as $column) {
            $search = Arr::get($this->tableColumnSearches, $column->getName());

            if ($search !== null && ! is_string($search)) {
                Arr::forget($this->tableColumnSearches, $column->getName());
            }
        }
    }
}
