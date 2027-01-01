<?php

namespace App\Filament\Resources\LeadFields;

use App\Filament\Resources\LeadFields\Pages\ListLeadFields;
use App\Filament\Resources\LeadFields\Schemas\LeadFieldForm;
use App\Filament\Resources\LeadFields\Tables\LeadFieldsTable;
use App\Models\LeadField;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/** The form fields landing pages have sent. Added automatically: rename, merge or delete. */
class LeadFieldResource extends Resource
{
    // "Landing pages", not "Landing Pages": the same spelling as the menu.
    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $pluralModelLabel = 'Lead fields';

    protected static ?string $model = LeadField::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedListBullet;

    protected static string|UnitEnum|null $navigationGroup = 'Setup';

    protected static ?string $navigationLabel = 'Lead fields';

    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'label';

    protected static bool $isGloballySearchable = false;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return LeadFieldForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return LeadFieldsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLeadFields::route('/'),
        ];
    }
}
