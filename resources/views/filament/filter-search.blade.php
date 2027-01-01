{{-- The list's own search box, shown in the filter row. It writes to the same
     "tableSearch" the table reads, so searching works exactly as before. --}}
<div class="ls-filter-search">
    <x-filament::input.wrapper prefix-icon="heroicon-o-magnifying-glass">
        <x-filament::input
            type="search"
            autocomplete="off"
            placeholder="Search"
            aria-label="Search"
            wire:model.live.debounce.500ms="tableSearch"
        />
    </x-filament::input.wrapper>
</div>
