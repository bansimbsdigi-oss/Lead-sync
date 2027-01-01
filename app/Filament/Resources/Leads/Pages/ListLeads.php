<?php

namespace App\Filament\Resources\Leads\Pages;

use App\Enums\LeadStatus;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Support\IgnoresBadTableInput;
use App\Models\Lead;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;

class ListLeads extends ListRecords
{
    use IgnoresBadTableInput;

    protected static string $resource = LeadResource::class;

    /** @var array<string, int>|null leads per status, read once per request */
    private ?array $statusCounts = null;

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        return [
            'all' => Tab::make('All')
                ->icon(Heroicon::OutlinedQueueList)
                ->badge(fn () => $this->countLeads(...LeadStatus::cases()))
                ->badgeColor('gray'),
            // Not sent yet. No status is in two tabs.
            'waiting' => $this->statusTab('Waiting', LeadStatus::Pending->getIcon(), LeadStatus::Pending->getColor(), [LeadStatus::Pending]),
            'sent' => $this->statusTab('Sent', LeadStatus::Sent->getIcon(), LeadStatus::Sent->getColor(), [LeadStatus::Sent]),
            // Only there when matched leads are kept (or were, before).
            'synced' => $this->statusTab('Synced', LeadStatus::Synced->getIcon(), LeadStatus::Synced->getColor(), [LeadStatus::Synced])
                // Whatever the filters show.
                ->visible(fn () => Lead::where('status', LeadStatus::Synced)->exists()),
            'failed' => $this->statusTab('Failed', LeadStatus::Failed->getIcon(), LeadStatus::Failed->getColor(), [LeadStatus::Failed]),
            'invalid' => $this->statusTab('Invalid', LeadStatus::Invalid->getIcon(), LeadStatus::Invalid->getColor(), [LeadStatus::Invalid]),
        ];
    }

    /** A link can carry both a tab and the Status filter: the filter wins, as on a click. */
    #[Unexposed]
    public function mount(): void
    {
        parent::mount();

        if (filled($this->tableFilters['status']['values'] ?? null)) {
            $this->activeTab = 'all';
        }
    }

    /** A tab picks the statuses itself: a Status filter left on top of it would empty the list. */
    #[Unexposed]
    public function updatedActiveTab(): void
    {
        parent::updatedActiveTab();

        if (filled($this->getTableFilterState('status')['values'] ?? null)) {
            $this->removeTableFilter('status');
        }
    }

    /** The other way round: picking a Status filter goes back to the "All" tab. */
    protected function handleTableFilterUpdates(): void
    {
        if (filled($this->getTableFilterState('status')['values'] ?? null)) {
            $this->activeTab = 'all';
        }

        parent::handleTableFilterUpdates();
    }

    /** @param  array<LeadStatus>  $statuses */
    private function statusTab(string $label, mixed $icon, string $color, array $statuses): Tab
    {
        return Tab::make($label)
            ->icon($icon)
            ->badge(fn () => $this->countLeads(...$statuses))
            ->badgeColor($color)
            ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', $statuses));
    }

    private function countLeads(LeadStatus ...$statuses): int
    {
        // toBase(): plain strings as keys, not the enum cast.
        $this->statusCounts ??= $this->filteredLeads()->toBase()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        return (int) array_sum(array_map(fn (LeadStatus $status) => $this->statusCounts[$status->value] ?? 0, $statuses));
    }

    /** What the tabs count: the filtered leads. Not the Status filter, which a tab replaces. */
    private function filteredLeads(): Builder
    {
        $query = Lead::query();
        $table = $this->getTable();

        $table->withAppliedFiltersFormState(function () use ($query, $table): void {
            foreach (Arr::except($table->getFilters(), 'status') as $name => $filter) {
                $query->where(function (Builder $query) use ($filter, $name): void {
                    $filter->apply($query, $this->getTableFilterState($name) ?? []);
                });
            }
        });

        return $query;
    }
}
