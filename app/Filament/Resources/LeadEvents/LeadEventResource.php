<?php

namespace App\Filament\Resources\LeadEvents;

use App\Filament\Resources\LeadEvents\Pages\ListLeadEvents;
use App\Filament\Resources\LeadEvents\Tables\LeadEventsTable;
use App\Models\LeadEvent;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/** "Sync history": everything that happened to leads, also deleted ones. Read-only. */
class LeadEventResource extends Resource
{
    protected static ?string $model = LeadEvent::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static string|UnitEnum|null $navigationGroup = 'Leads';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Sync history';

    protected static ?string $modelLabel = 'history line';

    protected static ?string $pluralModelLabel = 'Sync history';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'sync-history';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return LeadEventsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLeadEvents::route('/'),
        ];
    }
}
