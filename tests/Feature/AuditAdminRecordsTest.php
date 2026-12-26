<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Resources\Clients\RelationManagers\LandingPagesRelationManager;
use App\Filament\Resources\LandingPages\Pages\CreateLandingPage;
use App\Filament\Resources\LandingPages\Pages\EditLandingPage;
use App\Filament\Resources\LandingPages\Pages\ListLandingPages;
use App\Filament\Resources\LandingPages\Pages\ViewLandingPage;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Filament\Resources\WebhookLogs\Pages\ListWebhookLogs;
use App\Filament\Widgets\LeadStatsOverview;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\User;
use App\Models\WebhookLog;
use App\Services\AlertRecipients;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Audit findings in the admin: forms, deletes, lists and links. */
class AuditAdminRecordsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://connect.pabbly.com/workflow/sendwebhookdata/old';

    private const NEW_URL = 'https://connect.pabbly.com/workflow/sendwebhookdata/new';

    private Client $client;

    private LandingPage $page;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = Client::factory()->create(['pabbly_webhook_url' => self::URL]);
        $this->page = LandingPage::factory()->for($this->client)->create(['url' => 'https://coach.com/webinar', 'tag' => 'old']);
        $this->actingAs(User::factory()->create());
    }

    private function log(array $with = []): WebhookLog
    {
        return WebhookLog::create([
            'source' => WebhookLog::SOURCE_LP, 'client_id' => $this->client->id, 'landing_page_id' => $this->page->id,
            'payload' => ['email' => 'body@x.com'], 'headers' => ['user-agent' => 'x'], 'processed_at' => now(), ...$with,
        ]);
    }

    private function lead(array $with = []): Lead
    {
        return Lead::factory()->for($this->page)->create(['client_id' => $this->client->id, ...$with]);
    }

    private function editPage(): mixed
    {
        return Livewire::test(EditLandingPage::class, ['record' => $this->page->getRouteKey()]);
    }

    private function editClient(): mixed
    {
        return Livewire::test(EditClient::class, ['record' => $this->client->getRouteKey()]);
    }

    // A3

    #[Test]
    public function a_page_with_a_recent_submission_cannot_be_deleted(): void
    {
        $this->log();

        $this->editPage()->assertActionDisabled('delete')->callAction('delete');

        $this->assertModelExists($this->page);
    }

    #[Test]
    public function a_page_with_an_unprocessed_submission_cannot_be_deleted(): void
    {
        $this->travel(-60)->days();
        $this->log(['processed_at' => null]);
        $this->travelBack();

        $this->editPage()->assertActionDisabled('delete');
    }

    #[Test]
    public function a_quiet_page_can_be_deleted_and_the_pop_up_says_its_address_stops_working(): void
    {
        $this->travel(-31)->days();
        $this->log();
        $this->travelBack();

        $this->editPage()
            ->mountAction('delete')
            ->assertMountedActionModalSee('webhook address stops working')
            ->callMountedAction();

        $this->assertModelMissing($this->page);
    }

    // A4

    #[Test]
    public function an_old_client_form_does_not_bring_back_old_values(): void
    {
        $form = $this->editClient();
        $this->client->update(['pabbly_webhook_url' => self::NEW_URL, 'engageflow_webhook_secret' => str_repeat('n', 40)]);

        $form->fillForm(['name' => 'Renamed'])->call('save')->assertHasNoFormErrors()
            ->assertFormSet(['pabbly_webhook_url' => self::NEW_URL]);

        $client = $this->client->fresh();
        $this->assertSame(['Renamed', self::NEW_URL, str_repeat('n', 40)],
            [$client->name, $client->pabbly_webhook_url, $client->engageflow_webhook_secret]);
    }

    #[Test]
    public function an_old_landing_page_form_does_not_bring_back_old_values(): void
    {
        $form = $this->editPage();
        $this->page->update(['is_active' => false, 'tag' => 'new', 'pabbly_webhook_url' => self::NEW_URL]);

        $form->fillForm(['name' => 'Renamed'])->call('save')->assertHasNoFormErrors();

        $page = $this->page->fresh();
        $this->assertSame(['Renamed', false, 'new', self::NEW_URL], [$page->name, $page->is_active, $page->tag, $page->pabbly_webhook_url]);
    }

    #[Test]
    public function an_old_landing_page_pop_up_does_not_bring_back_old_values(): void
    {
        $this->page->update(['auto_created' => true]);
        $component = Livewire::test(LandingPagesRelationManager::class, ['ownerRecord' => $this->client, 'pageClass' => ViewClient::class])
            ->mountAction(TestAction::make('edit')->table($this->page));

        $this->page->update(['tag' => 'new', 'is_active' => false]);

        $component->fillForm(['name' => 'Renamed'])->callMountedAction()->assertHasNoFormErrors();

        $page = $this->page->fresh();
        $this->assertSame(['Renamed', false, 'new'], [$page->name, $page->is_active, $page->tag]);
        $this->assertFalse($page->auto_created); // A18
    }

    // A5

    #[Test]
    public function a_client_with_the_alert_channel_none_gets_no_email(): void
    {
        config(['leadsync.alerts.notify_clients' => true]);
        $recipients = app(AlertRecipients::class);
        $this->client->update(['notify_to' => 'a@coach.example', 'notify_channel' => 'mail']);
        $this->assertNotNull($recipients->client($this->client));

        $this->client->update(['notify_channel' => null]);
        $this->assertNull($recipients->client($this->client));
    }

    // A9

    #[Test]
    public function the_log_list_reads_no_bodies_and_the_log_page_still_shows_them(): void
    {
        $log = $this->log();
        $this->assertTrue(Schema::hasIndex('webhook_logs', ['created_at']));

        DB::enableQueryLog();
        Livewire::test(ListWebhookLogs::class)->assertCanSeeTableRecords([$log]);
        $lists = array_filter(array_column(DB::getQueryLog(), 'query'),
            fn (string $sql) => str_starts_with($sql, 'select') && str_contains($sql, 'from "webhook_logs"') && str_contains($sql, 'order by'));
        $this->assertNotEmpty($lists);

        foreach ($lists as $sql) {
            $this->assertStringNotContainsString('*', $sql);
            $this->assertStringNotContainsString('payload', $sql);
        }

        $this->get("/admin/webhook-logs/{$log->id}")->assertOk()->assertSee('body@x.com');
    }

    // A11

    #[Test]
    public function a_switched_off_client_with_waiting_leads_can_be_deleted_by_typing_its_name(): void
    {
        $this->client->update(['name' => 'Coach Ravi', 'is_active' => false]);
        $this->lead(['status' => LeadStatus::Pending]);

        $this->editClient()
            ->mountAction('delete')
            ->assertMountedActionModalSee(['1 lead(s)', '1 still waiting'])
            ->fillForm(['confirm_name' => 'Coach'])
            ->callMountedAction()
            ->assertHasFormErrors(['confirm_name']);

        $this->assertModelExists($this->client);

        $this->editClient()->callAction('delete', ['confirm_name' => 'Coach Ravi']);

        $this->assertModelMissing($this->client);
        $this->assertDatabaseCount('leads', 0);
        $this->assertDatabaseCount('landing_pages', 0);
    }

    // A13

    #[Test]
    public function failed_and_invalid_leads_can_be_deleted_with_their_history(): void
    {
        $failed = $this->lead(['status' => LeadStatus::Failed]);
        $failed->sources()->create(['landing_page_id' => $this->page->id, 'submitted_at' => now()]);
        $failed->syncAttempts()->create(['attempt_no' => 1, 'sent_at' => now()]);
        $invalid = $this->lead(['status' => LeadStatus::Invalid]);

        Livewire::test(ViewLead::class, ['record' => $failed->id])->callAction('deleteLead');
        Livewire::test(ListLeads::class)->callAction(TestAction::make('deleteLead')->table($invalid));

        $this->assertDatabaseCount('leads', 0);
        $this->assertDatabaseCount('lead_sources', 0);
        $this->assertDatabaseCount('sync_attempts', 0);
    }

    #[Test]
    public function waiting_and_sent_leads_are_not_offered_for_deleting_and_a_bulk_delete_skips_them(): void
    {
        $pending = $this->lead(['status' => LeadStatus::Pending]);
        $sent = $this->lead(['status' => LeadStatus::Sent]);
        $failed = $this->lead(['status' => LeadStatus::Failed]);

        Livewire::test(ListLeads::class)
            ->assertActionHidden(TestAction::make('deleteLead')->table($pending))
            ->assertActionHidden(TestAction::make('deleteLead')->table($sent))
            ->selectTableRecords([$pending, $sent, $failed])
            ->callAction(TestAction::make('deleteLead')->table()->bulk());

        $this->assertModelExists($pending);
        $this->assertModelExists($sent);
        $this->assertModelMissing($failed);
    }

    // A15

    #[Test]
    public function webhook_addresses_are_built_from_app_url(): void
    {
        config(['app.url' => 'https://leads.example.com/']);

        Livewire::test(ViewClient::class, ['record' => $this->client->id])
            ->assertSee("https://leads.example.com/api/webhooks/leads/{$this->client->lp_webhook_key}")
            ->assertSee("https://leads.example.com/api/webhooks/engageflow/{$this->client->client_key}");
        Livewire::test(ViewLandingPage::class, ['record' => $this->page->id])
            ->assertSee("https://leads.example.com/api/webhooks/lp/{$this->page->lp_key}");
        Livewire::test(ListLandingPages::class)
            ->assertTableColumnStateSet('webhook_url', "https://leads.example.com/api/webhooks/lp/{$this->page->lp_key}", $this->page);
    }

    // A16

    #[Test]
    public function unreadable_secrets_show_a_note_and_can_be_entered_again(): void
    {
        DB::table('clients')->update(['engageflow_webhook_secret' => 'broken', 'pabbly_webhook_url' => 'broken']);
        DB::table('landing_pages')->update(['pabbly_webhook_url' => 'broken']);

        Livewire::test(ViewClient::class, ['record' => $this->client->id])->assertOk()->assertSee('Cannot be read. Enter it again.');
        Livewire::test(ViewLandingPage::class, ['record' => $this->page->id])->assertOk()->assertSee('Cannot be read. Enter it again.');

        // Saving something else leaves the unreadable values: the old key may come back.
        $this->editClient()->assertSee('Cannot be read. Enter it again.')
            ->fillForm(['name' => 'Renamed'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('broken', DB::table('clients')->value('pabbly_webhook_url'));

        $this->editClient()
            ->fillForm(['engageflow_webhook_secret' => str_repeat('s', 30), 'pabbly_webhook_url' => self::NEW_URL])
            ->call('save')->assertHasNoFormErrors();
        $this->editPage()->fillForm(['pabbly_webhook_url' => self::NEW_URL])->call('save')->assertHasNoFormErrors();

        $this->assertSame(str_repeat('s', 30), $this->client->fresh()->engageflow_webhook_secret);
        $this->assertSame(self::NEW_URL, $this->client->fresh()->pabbly_webhook_url);
        $this->assertSame(self::NEW_URL, $this->page->fresh()->pabbly_webhook_url);
    }

    // A12

    #[Test]
    public function a_changed_engageflow_secret_is_trimmed_long_enough_and_without_spaces(): void
    {
        foreach (['x', str_repeat('a', 23), '   '.str_repeat('a', 20).'     ', str_repeat('a', 20).' '.str_repeat('b', 20)] as $bad) {
            $this->editClient()->fillForm(['engageflow_webhook_secret' => $bad])->call('save')
                ->assertHasFormErrors(['engageflow_webhook_secret']);
        }

        $this->editClient()->fillForm(['engageflow_webhook_secret' => '  '.str_repeat('a', 24).'  '])->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame(str_repeat('a', 24), $this->client->fresh()->engageflow_webhook_secret);
    }

    #[Test]
    public function a_saved_short_secret_keeps_working_until_it_is_changed(): void
    {
        $this->client->update(['engageflow_webhook_secret' => ' short ']);

        $this->editClient()->fillForm(['name' => 'Renamed'])->call('save')->assertHasNoFormErrors();

        $this->assertSame(' short ', $this->client->fresh()->engageflow_webhook_secret);
    }

    // A17

    #[Test]
    public function a_mapping_that_names_one_form_field_twice_is_refused(): void
    {
        $this->editPage()
            ->set('data.field_mapping', [['key' => 'Your Mobile', 'value' => 'phone'], ['key' => 'your_mobile', 'value' => 'email']])
            ->call('save')
            ->assertHasFormErrors(['field_mapping']);

        $this->assertNull($this->page->fresh()->field_mapping);
    }

    #[Test]
    public function a_page_address_that_can_never_match_is_refused(): void
    {
        Livewire::test(CreateLandingPage::class)
            ->fillForm(['client_id' => $this->client->id, 'name' => 'Intranet', 'url' => 'https://intranet/page'])
            ->call('create')
            ->assertHasFormErrors(['url']);
    }

    // A18

    #[Test]
    public function saving_an_automatic_page_marks_it_as_set_up(): void
    {
        $this->page->update(['auto_created' => true]);

        $this->editPage()->call('save')->assertHasNoFormErrors();

        $this->assertFalse($this->page->fresh()->auto_created);
    }

    // A24

    #[Test]
    public function turning_off_the_unknown_page_warns_that_every_lead_without_an_address_is_lost(): void
    {
        $unknown = LandingPage::factory()->for($this->client)->create(['url' => null, 'url_key' => LandingPage::UNKNOWN_KEY]);

        Livewire::test(ListLandingPages::class)
            ->mountAction(TestAction::make('turnOff')->table($unknown))
            ->assertMountedActionModalSee('ALL of those leads are refused');
        Livewire::test(LandingPagesRelationManager::class, ['ownerRecord' => $this->client, 'pageClass' => ViewClient::class])
            ->mountAction(TestAction::make('turnOff')->table($unknown))
            ->assertMountedActionModalSee('ALL of those leads are refused');
        Livewire::test(EditLandingPage::class, ['record' => $unknown->id])->assertSee('ALL of those leads are refused');
        $this->editPage()->assertDontSee('ALL of those leads are refused');
    }

    // Dashboard links

    #[Test]
    public function the_unusable_link_shows_exactly_what_the_stat_counts(): void
    {
        $this->travelTo('2026-12-25 12:00:00');
        $recent = $this->lead(['status' => LeadStatus::Invalid, 'created_at' => now()->subDays(6)]);
        $old = $this->lead(['status' => LeadStatus::Invalid, 'created_at' => now()->subDays(7)->addHour()]);

        Livewire::test(LeadStatsOverview::class)
            ->assertSee('Invalid (7 days)')
            ->assertSeeHtml('filters%5Breceived%5D%5Bfrom%5D=2026-12-19');

        Livewire::withQueryParams(['filters' => ['status' => ['values' => ['invalid']], 'received' => ['from' => '2026-12-19']]])
            ->test(ListLeads::class)
            ->assertCanSeeTableRecords([$recent])
            ->assertCanNotSeeTableRecords([$old]);
    }

    #[Test]
    public function the_waiting_link_shows_exactly_what_the_stat_counts(): void
    {
        $pending = $this->lead(['status' => LeadStatus::Pending]);
        $sent = $this->lead(['status' => LeadStatus::Sent]);
        $failed = $this->lead(['status' => LeadStatus::Failed]);
        // Filters remembered from an earlier visit must not narrow the linked list.
        Livewire::test(ListLeads::class)->filterTable('client', Client::factory()->create()->id);

        Livewire::withQueryParams(['filters' => ['status' => ['values' => ['pending', 'sent']]]])
            ->test(ListLeads::class)
            ->assertCanSeeTableRecords([$pending, $sent])
            ->assertCanNotSeeTableRecords([$failed]);
    }

    // A22

    #[Test]
    public function the_deploy_script_clears_cached_settings_before_installing(): void
    {
        $script = file_get_contents(base_path('deploy.sh'));
        $clear = strpos($script, 'rm -f bootstrap/cache/config.php bootstrap/cache/routes-*.php');

        $this->assertNotFalse($clear);
        $this->assertGreaterThan(strpos($script, 'git pull --ff-only'), $clear);
        $this->assertLessThan(strpos($script, 'composer_run install'), $clear);
    }

    // A23

    #[Test]
    public function the_deploy_guide_covers_logins_env_permissions_and_old_files(): void
    {
        $guide = file_get_contents(base_path('DEPLOY.md'));

        foreach (['chmod 600 .env', 'at least 12 characters: this command', 'Change a password', 'Remove a person', 'no longer exist'] as $text) {
            $this->assertStringContainsString($text, $guide);
        }
    }
}
