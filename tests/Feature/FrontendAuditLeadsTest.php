<?php

namespace Tests\Feature;

use App\Enums\LeadEventType;
use App\Enums\LeadStatus;
use App\Filament\Resources\LeadEvents\LeadEventResource;
use App\Filament\Resources\LeadEvents\Pages\ListLeadEvents;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Filament\Widgets\LatestFailedLeads;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\LeadEvent;
use App\Models\User;
use App\Models\WebhookLog;
use App\Services\LeadSender;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Fixes from the front-end audit: leads, sync history and their widgets. */
class FrontendAuditLeadsTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private LandingPage $page;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = Client::factory()->create(['name' => 'Coach Ravi']);
        $this->page = LandingPage::factory()->for($this->client)->create(['name' => 'Webinar']);
        $this->actingAs(User::factory()->create());
    }

    private function lead(array $attributes = []): Lead
    {
        return Lead::factory()->for($this->page)->create(['client_id' => $this->client->id, ...$attributes]);
    }

    #[Test]
    public function an_unreadable_pabbly_address_is_a_plain_refusal_and_bulk_send_carries_on(): void
    {
        Http::fake(['*' => Http::response(['status' => 'success'])]);
        $broken = Client::factory()->create();
        $brokenPage = LandingPage::factory()->for($broken)->create(['pabbly_webhook_url' => null]);
        DB::table('clients')->where('id', $broken->id)->update(['pabbly_webhook_url' => 'not-encrypted-with-this-key']);
        $bad = Lead::factory()->for($brokenPage)->create(['client_id' => $broken->id, 'status' => LeadStatus::Failed]);
        $good = $this->lead(['status' => LeadStatus::Failed]);

        Livewire::test(ListLeads::class)
            ->callTableAction('sendNow', $bad)
            ->assertNotified('Not sent');
        $this->assertSame(LeadStatus::Failed, $bad->fresh()->status);

        Livewire::test(ListLeads::class)->callTableBulkAction('sendNow', [$bad, $good]);
        $this->assertSame(LeadStatus::Failed, $bad->fresh()->status);
        $this->assertSame(LeadStatus::Sent, $good->fresh()->status);
    }

    #[Test]
    public function a_phone_is_found_however_it_is_typed(): void
    {
        $asha = $this->lead(['name' => 'Asha', 'email' => 'asha@example.com', 'phone' => '919876543210']);
        $ben = $this->lead(['name' => 'Ben', 'email' => 'ben99@example.com', 'phone' => '918888899999']);
        LeadEvent::query()->delete();
        LeadEvent::record($asha, LeadEventType::Received);
        LeadEvent::record($ben, LeadEventType::Received);
        [$ashaLine, $benLine] = LeadEvent::orderBy('id')->get()->all();

        foreach (['+919876543210', '98765-43210', '+91 98765 43210', '(98765) 43210'] as $search) {
            Livewire::test(ListLeads::class)->searchTable($search)
                ->assertCanSeeTableRecords([$asha])->assertCanNotSeeTableRecords([$ben]);
            Livewire::test(ListLeadEvents::class)->searchTable($search)
                ->assertCanSeeTableRecords([$ashaLine])->assertCanNotSeeTableRecords([$benLine]);
            $this->assertSame(['Asha'], LeadResource::getGlobalSearchResults($search)->pluck('title')->all(), $search);
        }

        // No digits, or digits inside a word: not a phone search.
        foreach (['-', 'nobody', 'ben99'] as $search) {
            Livewire::test(ListLeads::class)->searchTable($search)->assertCanNotSeeTableRecords([$asha]);
        }

        $this->assertCount(0, LeadResource::getGlobalSearchResults('nobody'));
    }

    #[Test]
    public function the_menu_badge_is_redrawn_after_retry_send_and_delete(): void
    {
        Http::fake(['*' => Http::response(['status' => 'success'])]);

        foreach (['retry', 'sendNow', 'deleteLead'] as $action) {
            $failed = fn () => $this->lead(['status' => LeadStatus::Failed]);

            Livewire::test(ListLeads::class)->callTableAction($action, $failed())->assertDispatched('refresh-sidebar');
            Livewire::test(ListLeads::class)->callTableBulkAction($action, [$failed()])->assertDispatched('refresh-sidebar');
            Livewire::test(ViewLead::class, ['record' => $failed()->id])->callAction($action)->assertDispatched('refresh-sidebar');
        }
    }

    #[Test]
    public function the_latest_failed_leads_refresh_by_themselves(): void
    {
        $widget = Livewire::test(LatestFailedLeads::class);

        $this->assertSame('30s', $widget->instance()->getTable()->getPollingInterval());
    }

    #[Test]
    public function the_landing_page_filter_names_the_client_too(): void
    {
        $other = LandingPage::factory()->for(Client::factory()->create(['name' => 'Coach Meena']))->create(['name' => 'Webinar']);

        $this->assertSame(
            [$other->id => 'Coach Meena - Webinar', $this->page->id => 'Coach Ravi - Webinar'],
            LeadResource::landingPageOptions(),
        );

        $mine = $this->lead();
        $theirs = Lead::factory()->for($other)->create(['client_id' => $other->client_id]);

        Livewire::test(ListLeads::class)->filterTable('landingPage', $this->page->id)
            ->assertCanSeeTableRecords([$mine])->assertCanNotSeeTableRecords([$theirs])
            ->assertSee('Landing page: Coach Ravi - Webinar');
    }

    #[Test]
    public function picking_a_status_filter_on_a_tab_goes_back_to_all(): void
    {
        $waiting = $this->lead();
        $failed = $this->lead(['status' => LeadStatus::Failed]);

        Livewire::test(ListLeads::class)
            ->set('activeTab', 'waiting')
            ->filterTable('status', ['failed'])
            ->assertSet('activeTab', 'all')
            ->assertCanSeeTableRecords([$failed])
            ->assertCanNotSeeTableRecords([$waiting]);
    }

    #[Test]
    public function tab_counts_follow_the_filters(): void
    {
        $other = Client::factory()->create();
        Lead::factory()->create(['client_id' => $other->id, 'status' => LeadStatus::Failed]);
        $this->lead(['status' => LeadStatus::Failed]);
        $this->lead(['status' => LeadStatus::Failed, 'created_at' => now()->subDays(10)]);

        $component = Livewire::test(ListLeads::class)
            ->filterTable('client', $this->client->id)
            ->filterTable('received', ['from' => now()->subDays(2)->toDateString()]);

        $this->assertEquals(1, $component->instance()->getCachedTabs()['failed']->getBadge());
        $this->assertEquals(1, $component->instance()->getCachedTabs()['all']->getBadge());
    }

    #[Test]
    public function retry_says_the_lead_waits_when_engageflow_has_sent_nothing(): void
    {
        config(['leadsync.wait_for_engageflow' => true]);
        $lead = $this->lead(['status' => LeadStatus::Failed]);

        $popUp = fn (Lead $lead) => (string) Livewire::test(ListLeads::class)->mountTableAction('retry', $lead)
            ->instance()->getMountedAction()->getModalDescription();

        $this->assertStringContainsString('until EngageFlow data arrives for its client, or for 24 hours at most', $popUp($lead));
        $this->assertStringNotContainsString('within a minute', $popUp($lead));

        Livewire::test(ListLeads::class)->callTableAction('retry', $lead)->assertNotified(
            Notification::make()->success()->title('Lead queued for a retry')
                ->body('The lead waits until EngageFlow data arrives for its client, or for 24 hours at most. No try is counted until then.'),
        );

        WebhookLog::create(['source' => WebhookLog::SOURCE_ENGAGEFLOW, 'client_id' => $this->client->id, 'payload' => []]);
        $lead->update(['status' => LeadStatus::Failed]);

        $this->assertStringContainsString('within a minute', $popUp($lead->fresh()));
    }

    #[Test]
    public function a_refused_send_says_when_it_is_tried_again(): void
    {
        config(['leadsync.wait_for_engageflow' => true]);
        Http::fake(['*' => Http::response('no', 500)]);
        $lead = $this->lead(['status' => LeadStatus::Failed]);

        $outcome = app(LeadSender::class)->sendByHand($lead, null);

        $this->assertStringEndsWith('It is tried again after the wait.', $outcome['body']);
    }

    #[Test]
    public function page_titles_are_in_sentence_case(): void
    {
        $this->assertSame('Leads', LeadResource::getTitleCasePluralModelLabel());
        $this->assertSame('Sync history', LeadEventResource::getTitleCasePluralModelLabel());
        $this->get('/admin/sync-history')->assertOk()->assertDontSee('Sync History');
    }
}
