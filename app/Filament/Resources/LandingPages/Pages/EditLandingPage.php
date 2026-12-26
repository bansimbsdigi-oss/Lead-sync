<?php

namespace App\Filament\Resources\LandingPages\Pages;

use App\Filament\Resources\LandingPages\LandingPageResource;
use App\Filament\Support\ChangedFields;
use App\Filament\Support\HiddenAttribute;
use App\Models\LandingPage;
use App\Models\LeadSource;
use App\Models\WebhookLog;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;

class EditLandingPage extends EditRecord
{
    protected static string $resource = LandingPageResource::class;

    protected Width|string|null $maxContentWidth = Width::FiveExtraLarge;

    /** @var array<string, string> the record as this form showed it (see ChangedFields) */
    #[Locked]
    public array $loaded = [];

    protected function afterFill(): void
    {
        $this->loaded = ChangedFields::snapshot($this->getRecord());
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        // Saved by someone here: no longer a page nobody has set up.
        return [...ChangedFields::only($data, $this->loaded), 'auto_created' => false];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        HiddenAttribute::forgetUnreadable($record, $data);

        return parent::handleRecordUpdate($record, $data);
    }

    protected function afterSave(): void
    {
        // Show the record as it is now.
        $this->getRecord()->refresh();
        $this->fillForm();
    }

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            // Deleting a page that has leads would reroute its waiting leads to the
            // client's Pabbly URL (without its list/tag) and erase where they signed
            // up. And its webhook address stops working, so a page still in use
            // (confirmed leads are deleted, so it may have none) can only be turned off.
            DeleteAction::make()
                ->disabled(fn (LandingPage $record) => self::whyKept($record) !== null)
                ->tooltip(fn (LandingPage $record) => self::whyKept($record))
                ->modalDescription('This permanently deletes the page. Its webhook address stops working: a form still posting '
                    .'to it gets "not found" (404) and those leads are lost. It cannot be undone.')
                ->before(function (DeleteAction $action, LandingPage $record) {
                    if ($reason = self::whyKept($record)) {
                        Notification::make()->title($reason)->warning()->send();
                        $action->cancel();
                    }
                }),
        ];
    }

    /** Why this page can't be deleted, or null if it can. */
    private static function whyKept(LandingPage $page): ?string
    {
        if (LeadSource::where('landing_page_id', $page->id)->exists() || $page->leads()->exists()) {
            return 'This page has leads: turn it off instead (Active switch).';
        }

        $logs = fn () => WebhookLog::where('source', WebhookLog::SOURCE_LP)->where('landing_page_id', $page->id);

        if ($logs()->whereNull('processed_at')->exists()) {
            return 'This page has submissions that are not processed yet: turn it off instead, or wait until they are.';
        }

        $days = (int) config('leadsync.page_delete_quiet_days');

        if ($logs()->where('created_at', '>=', now()->subDays($days))->exists()) {
            return "This page received a submission in the last {$days} days, so a form still uses it: turn it off instead (Active switch).";
        }

        return null;
    }
}
