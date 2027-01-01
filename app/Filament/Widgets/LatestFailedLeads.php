<?php

namespace App\Filament\Widgets;

use App\Enums\LeadStatus;
use App\Filament\Resources\Leads\LeadResource;
use App\Models\Lead;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/** The five newest leads that need a look. */
class LatestFailedLeads extends TableWidget
{
    protected static ?int $sort = 4;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->heading('Latest failed leads')
            ->description('The newest leads EngageFlow did not confirm. Open one to see why and retry it.')
            ->query(
                Lead::query()
                    ->with('client')
                    ->where('status', LeadStatus::Failed)
                    ->latest()
                    ->latest('id')
                    ->limit(5)
            )
            ->paginated(false)
            ->poll('30s')
            ->columns([
                TextColumn::make('lead')
                    ->state(fn (Lead $record) => $record->name ?: $record->email ?: $record->phone ?: 'No name')
                    ->description(fn (Lead $record) => $record->name ? ($record->email ?: $record->phone) : null),
                TextColumn::make('client.name')->label('Client'),
                TextColumn::make('created_at')->label('Received')->dateTime()->sinceTooltip(),
            ])
            ->recordUrl(fn (Lead $record) => LeadResource::getUrl('view', ['record' => $record]))
            ->emptyStateHeading('No failed leads')
            ->emptyStateDescription('All good: nothing needs a retry.')
            ->emptyStateIcon(Heroicon::OutlinedCheckCircle);
    }
}
