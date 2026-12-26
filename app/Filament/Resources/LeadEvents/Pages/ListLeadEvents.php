<?php

namespace App\Filament\Resources\LeadEvents\Pages;

use App\Enums\LeadEventType;
use App\Filament\Resources\LeadEvents\LeadEventResource;
use App\Models\LeadEvent;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

class ListLeadEvents extends ListRecords
{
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
            'synced' => $this->eventTab('Synced', LeadEventType::Synced, [LeadEventType::Synced]),
            'failed' => $this->eventTab('Failed', LeadEventType::Failed, [LeadEventType::SendFailed, LeadEventType::Failed]),
            'deleted' => $this->eventTab('Deleted', LeadEventType::Deleted, [LeadEventType::Deleted]),
        ];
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
        $this->eventCounts ??= LeadEvent::query()->toBase()
            ->selectRaw('event, count(*) as total')
            ->groupBy('event')
            ->pluck('total', 'event')
            ->all();

        return (int) array_sum(array_map(fn (LeadEventType $event) => $this->eventCounts[$event->value] ?? 0, $events));
    }
}
