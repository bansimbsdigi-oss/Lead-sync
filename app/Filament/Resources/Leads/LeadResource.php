<?php

namespace App\Filament\Resources\Leads;

use App\Enums\LeadStatus;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Filament\Resources\Leads\Schemas\LeadInfolist;
use App\Filament\Resources\Leads\Tables\LeadsTable;
use App\Models\LandingPage;
use App\Models\Lead;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/** Leads come in through webhooks: no create or edit here, view, retry, and delete the given-up ones. */
class LeadResource extends Resource
{
    protected static ?string $model = Lead::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = 'Leads';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'email';

    protected static ?string $pluralModelLabel = 'Leads';

    protected static bool $hasTitleCaseModelLabel = false;

    public static function getNavigationBadge(): ?string
    {
        $failed = Lead::where('status', LeadStatus::Failed)->count();

        return $failed > 0 ? (string) $failed : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Failed leads';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /** @return array<string> */
    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'email', 'phone'];
    }

    /**
     * Phones are stored as digits only, so "+91 98765-43210" is searched by its
     * digits. A term with letters or no digits finds no phone.
     */
    public static function wherePhoneMatches(Builder $query, string $search): Builder
    {
        $digits = preg_replace('/\D+/', '', $search);

        if ($digits === '' || preg_match('/\p{L}/u', $search)) {
            return $query->whereRaw('1 = 0'); // never "everything"
        }

        return $query->where($query->qualifyColumn('phone'), 'like', "%{$digits}%");
    }

    /** @param  array<string>  $searchAttributes */
    protected static function applyGlobalSearchAttributeConstraint(Builder $query, string $search, array $searchAttributes, bool &$isFirst): Builder
    {
        if ($searchAttributes !== ['phone']) {
            return parent::applyGlobalSearchAttributeConstraint($query, $search, $searchAttributes, $isFirst);
        }

        $query->{$isFirst ? 'where' : 'orWhere'}(fn (Builder $query) => static::wherePhoneMatches($query, $search));
        $isFirst = false;

        return $query;
    }

    /** @return array<int, string> "Client - Page": page names alone repeat across clients. */
    public static function landingPageOptions(): array
    {
        return LandingPage::with('client')->get()
            ->mapWithKeys(fn (LandingPage $page) => [$page->id => "{$page->client?->name} - {$page->name}"])
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)
            ->all();
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        /** @var Lead $record */
        return $record->name ?: $record->email ?: $record->phone ?: "Lead {$record->id}";
    }

    /** @return array<string, string> Nothing secret, and nothing from the raw submission. */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        /** @var Lead $record */
        return [
            'Client' => $record->client?->name ?? '-',
            'Status' => $record->status->getLabel(),
        ];
    }

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return parent::getGlobalSearchEloquentQuery()->with('client');
    }

    public static function infolist(Schema $schema): Schema
    {
        return LeadInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return LeadsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLeads::route('/'),
            'view' => ViewLead::route('/{record}'),
        ];
    }
}
