<?php

namespace App\Filament\Resources\LandingPages\Tables;

use App\Enums\LeadStatus;
use App\Filament\Resources\LandingPages\LandingPageResource;
use App\Filament\Support\FiltersAbove;
use App\Filament\Support\WebhookUrl;
use App\Models\LandingPage;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class LandingPagesTable
{
    public const UNKNOWN_OFF_WARNING = 'Warning: this is the "Unknown page". It takes every lead sent to the client\'s shared webhook '
        .'without a page address. Turned off, ALL of those leads are refused and lost. Leave it on unless you are '
        .'sure every form sends its page address.';

    public static function configure(Table $table, bool $showClient = true): Table
    {
        // Inside a client's own page the list is that client's already: no picker.
        return ($showClient ? FiltersAbove::apply($table) : $table)
            ->modifyQueryUsing(fn (Builder $query) => $query->with('client')->withCount([
                'leads',
                'leads as failed_count' => fn (Builder $q) => $q->where('status', LeadStatus::Failed),
            ]))
            ->columns(array_values(array_filter([
                TextColumn::make('name')
                    ->searchable(isIndividual: true)
                    ->sortable()
                    ->description(fn ($record) => $record->auto_created ? 'Created automatically from the client webhook: add its list, tag and field mapping' : null),
                $showClient ? TextColumn::make('client.name')
                    ->label('Client')
                    ->searchable(isIndividual: true)
                    ->sortable() : null,
                TextColumn::make('webhook_url')
                    ->label('Webhook URL')
                    // The address is built from the key: a whole address or a part of the key finds the page.
                    ->searchable(query: fn (Builder $query, string $search) => self::whereWebhookMatches($query, $search), isIndividual: true, isGlobal: false)
                    ->splitIndividualSearchTerms(false)
                    ->state(fn (LandingPage $record) => WebhookUrl::make('webhooks.lp', $record->lp_key))
                    ->limit(40)
                    ->copyable()
                    ->copyMessage('Webhook URL copied'),
                TextColumn::make('leads_count')
                    // Confirmed leads are deleted by default, so this is not every lead ever.
                    ->label(fn () => config('leadsync.delete_matched_leads') ? 'Unconfirmed leads' : 'Leads')
                    ->sortable(),
                TextColumn::make('failed_count')
                    ->label('Failed')
                    ->badge()
                    ->color(fn (int $state) => $state > 0 ? 'danger' : 'gray'),
                TextColumn::make('is_active')
                    ->label('Active')
                    ->badge()
                    ->formatStateUsing(fn (bool $state) => $state ? 'Active' : 'Off')
                    ->color(fn (bool $state) => $state ? 'success' : 'gray')
                    ->icon(fn (bool $state) => $state ? Heroicon::OutlinedCheckCircle : Heroicon::OutlinedPauseCircle),
            ])))
            ->filters(array_values(array_filter([
                $showClient ? FiltersAbove::client() : null,
                TernaryFilter::make('is_active')
                    ->label('Active')
                    ->trueLabel('Active')
                    ->falseLabel('Off'),
                TernaryFilter::make('auto_created')
                    ->label('Created automatically')
                    ->trueLabel('Automatically')
                    ->falseLabel('By hand'),
            ])))
            ->defaultSort('name')
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                ActionGroup::make(self::switchActions()),
            ])
            ->emptyStateHeading('No landing pages yet')
            ->emptyStateDescription('Add a page, or send a lead to a client\'s shared webhook and its page is created automatically.')
            ->emptyStateIcon(Heroicon::OutlinedWindow)
            // Inside a client, the "Add landing page" button above the table does this.
            ->emptyStateActions($showClient ? [
                CreateAction::make()
                    ->label('New landing page')
                    ->url(fn () => LandingPageResource::getUrl('create')),
            ] : []);
    }

    private static function whereWebhookMatches(Builder $query, string $search): Builder
    {
        // The key is the last part of the address, and is letters and numbers only.
        $key = Str::afterLast(rtrim(trim($search), '/'), '/');

        if (! preg_match('/^[A-Za-z0-9]+$/', $key)) {
            return $query->whereRaw('1 = 0'); // never "everything"
        }

        return $query->where($query->qualifyColumn('lp_key'), 'like', "%{$key}%");
    }

    /**
     * Also used by the list inside a client and the page's view page. Each action sets one fixed value.
     *
     * @return list<Action>
     */
    public static function switchActions(): array
    {
        return [
            Action::make('turnOn')
                ->label('Turn on')
                ->icon(Heroicon::OutlinedPlayCircle)
                ->color('success')
                ->visible(fn (LandingPage $record) => ! $record->is_active)
                ->requiresConfirmation()
                ->modalHeading(fn (LandingPage $record) => "Turn on {$record->name}?")
                ->modalDescription('The page accepts new leads again.')
                ->successNotificationTitle('Landing page turned on')
                ->action(function (LandingPage $record, Action $action) {
                    $record->update(['is_active' => true]);
                    $action->success();
                }),
            Action::make('turnOff')
                ->label('Turn off')
                ->icon(Heroicon::OutlinedPauseCircle)
                ->color('danger')
                ->visible(fn (LandingPage $record) => $record->is_active)
                ->requiresConfirmation()
                ->modalHeading(fn (LandingPage $record) => "Turn off {$record->name}?")
                ->modalDescription(fn (LandingPage $record) => $record->url_key === LandingPage::UNKNOWN_KEY
                    ? self::UNKNOWN_OFF_WARNING
                    : 'This page will refuse new leads. Forms usually do not try again, so those leads are lost. '
                        .'Leads already received are kept.')
                ->successNotificationTitle('Landing page turned off')
                ->action(function (LandingPage $record, Action $action) {
                    $record->update(['is_active' => false]);
                    $action->success();
                }),
        ];
    }
}
