<?php

namespace App\Filament\Resources\LeadEvents\Pages;

use App\Enums\LeadEventType;
use App\Filament\Resources\LeadEvents\LeadEventResource;
use App\Filament\Support\IgnoresBadTableInput;
use App\Models\LeadEvent;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;

class ListLeadEvents extends ListRecords
{
    use IgnoresBadTableInput;

    protected static string $resource = LeadEventResource::class;

    /** @var array<string, int>|null lines per event, read once per request */
    private ?array $eventCounts = null;

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        return [
            'all' => Tab::make('All')
                ->icon(Heroicon::OutlinedQueueList)
                ->badge(fn () => $this->countEvents(...LeadEventType::cases()))
                ->badgeColor('gray'),
            'received' => $this->eventTab('Received', LeadEventType::Received, [LeadEventType::Received, LeadEventType::Invalid]),
            'sent' => $this->eventTab('Sent to Pabbly', LeadEventType::Sent, [LeadEventType::Sent]),
            'send_failed' => $this->eventTab('Send failed', LeadEventType::SendFailed, [LeadEventType::SendFailed]),
            'synced' => $this->eventTab('Synced', LeadEventType::Synced, [LeadEventType::Synced]),
            'failed' => $this->eventTab('Failed', LeadEventType::Failed, [LeadEventType::Failed]),
            'retried' => $this->eventTab('Retried', LeadEventType::Retried, [LeadEventType::Retried]),
            'deleted' => $this->eventTab('Deleted', LeadEventType::Deleted, [LeadEventType::Deleted]),
        ];
    }

    /** A link can carry both a tab and the Event filter: the filter wins, as on a click. */
    #[Unexposed]
    public function mount(): void
    {
        parent::mount();

        if (filled($this->tableFilters['event']['values'] ?? null)) {
            $this->activeTab = 'all';
        }
    }

    /** A tab picks the events itself: an Event filter left on top of it would empty the list. */
    #[Unexposed]
    public function updatedActiveTab(): void
    {
        parent::updatedActiveTab();

        if (filled($this->getTableFilterState('event')['values'] ?? null)) {
            $this->removeTableFilter('event');
        }
    }

    /** The other way round: picking an Event filter goes back to the "All" tab. */
    protected function handleTableFilterUpdates(): void
    {
        if (filled($this->getTableFilterState('event')['values'] ?? null)) {
            $this->activeTab = 'all';
        }

        parent::handleTableFilterUpdates();
    }

    /**
     * @param  LeadEventType  $look  the event whose icon and colour the tab takes
     * @param  array<LeadEventType>  $events
     */
    private function eventTab(string $label, LeadEventType $look, array $events): Tab
    {
        return Tab::make($label)
            ->icon($look->getIcon())
            ->badge(fn () => $this->countEvents(...$events))
            ->badgeColor($look->getColor())
            ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('event', $events));
    }

    private function countEvents(LeadEventType ...$events): int
    {
        // toBase(): plain strings as keys, not the enum cast.
        $this->eventCounts ??= $this->filteredEvents()->toBase()
            ->selectRaw('event, count(*) as total')
            ->groupBy('event')
            ->pluck('total', 'event')
            ->all();

        return (int) array_sum(array_map(fn (LeadEventType $event) => $this->eventCounts[$event->value] ?? 0, $events));
    }

    /** What the tabs count: the filtered lines. Not the Event filter, which a tab replaces. */
    private function filteredEvents(): Builder
    {
        $query = LeadEvent::query();
        $table = $this->getTable();

        $table->withAppliedFiltersFormState(function () use ($query, $table): void {
            foreach (Arr::except($table->getFilters(), 'event') as $name => $filter) {
                $query->where(function (Builder $query) use ($filter, $name): void {
                    $filter->apply($query, $this->getTableFilterState($name) ?? []);
                });
            }
        });

        return $query;
    }
}
