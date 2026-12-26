<?php

namespace App\Filament\Resources\Clients\RelationManagers;

use App\Filament\Resources\LandingPages\LandingPageResource;
use App\Filament\Resources\LandingPages\Schemas\LandingPageForm;
use App\Filament\Resources\LandingPages\Tables\LandingPagesTable;
use App\Filament\Support\ChangedFields;
use App\Filament\Support\HiddenAttribute;
use App\Models\LandingPage;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Livewire\Attributes\Locked;

/** The client's landing pages, shown on the client's page. */
class LandingPagesRelationManager extends RelationManager
{
    protected static string $relationship = 'landingPages';

    /** @var array<string, string> the page as the edit pop-up showed it (see ChangedFields) */
    #[Locked]
    public array $loaded = [];

    public function isReadOnly(): bool
    {
        return false; // allow adding pages from the client's view page too
    }

    public function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components(LandingPageForm::components(withClient: false));
    }

    public function table(Table $table): Table
    {
        return LandingPagesTable::configure($table, showClient: false)
            ->recordTitleAttribute('name')
            ->headerActions([
                CreateAction::make()->label('Add landing page'),
            ])
            ->recordActions([
                ViewAction::make()->url(fn (LandingPage $record) => LandingPageResource::getUrl('view', ['record' => $record])),
                EditAction::make()
                    ->mutateRecordDataUsing(function (array $data, LandingPage $record) {
                        $this->loaded = ChangedFields::snapshot($record);

                        return $data;
                    })
                    ->using(function (LandingPage $record, array $data) {
                        // Saved by someone here: no longer a page nobody has set up.
                        $data = [...ChangedFields::only($data, $this->loaded), 'auto_created' => false];
                        HiddenAttribute::forgetUnreadable($record, $data);
                        $record->update($data);

                        return $record;
                    }),
                ActionGroup::make(LandingPagesTable::switchActions()),
            ]);
    }
}
