<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Filament\Widgets\LeadStatsOverview;
use App\Models\Client;
use App\Models\EngageflowLead;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\SyncAttempt;
use App\Models\SyncedTally;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The default: a lead EngageFlow confirms is deleted at once, only a daily count stays. */
class MatchedLeadDeletionTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'ef-secret-123';

    private Client $client;

    private LandingPage $page;

    protected function setUp(): void
    {
        parent::setUp();
        config(['leadsync.delete_matched_leads' => true, 'leadsync.grace_minutes' => 5]);
        $this->client = Client::factory()->create([
            'pabbly_webhook_url' => 'https://connect.pabbly.com/workflow/sendwebhookdata/a', 'engageflow_webhook_secret' => self::SECRET,
        ]);
        $this->page = LandingPage::factory()->for($this->client)->create();
        Http::fake(['https://connect.pabbly.com/*' => Http::response('ok')]);
    }

    private function signUp(array $data): void
    {
        $this->postJson('/api/webhooks/lp/'.$this->page->lp_key, $data)->assertOk();
    }

    private function engageflowSends(array $body): void
    {
        $this->withHeaders(['X-Webhook-Secret' => self::SECRET])
            ->postJson('/api/webhooks/engageflow/'.$this->client->client_key, $body)->assertOk();
    }

    #[Test]
    public function a_lead_sent_to_pabbly_is_deleted_once_engageflow_confirms_it(): void
    {
        $this->signUp(['name' => 'Asha', 'email' => 'asha@example.com', 'phone' => '9876543210']);
        $lead = Lead::sole();

        $this->travel(5)->minutes();
        $this->artisan('leads:reconcile'); // not in EngageFlow: sent to Pabbly
        $this->assertSame(LeadStatus::Sent, $lead->fresh()->status);
        $this->assertSame(1, SyncAttempt::count());

        $this->engageflowSends(['id' => 'ef-asha', 'email' => 'asha@example.com', 'lead_ref' => (string) $lead->id]);

        $this->assertSame(0, Lead::count());
        $this->assertSame(0, SyncAttempt::count());
        $this->assertSame(0, LeadSource::count());
        $this->assertSame(0, EngageflowLead::count()); // the matching EngageFlow record goes too
        $this->assertSame(1, SyncedTally::since(now(), $this->client->id));
    }

    #[Test]
    public function a_lead_already_in_engageflow_is_deleted_straight_away_and_never_sent(): void
    {
        EngageflowLead::create(['client_id' => $this->client->id, 'engageflow_id' => 'ef-1', 'email' => 'asha@example.com', 'received_at' => now()]);

        $this->signUp(['email' => 'asha@example.com']);

        $this->assertSame(0, Lead::count());
        $this->assertSame(0, EngageflowLead::count());
        Http::assertNothingSent();
        $this->assertSame(1, SyncedTally::since(now()));
    }

    #[Test]
    public function the_reconcile_check_deletes_too(): void
    {
        $this->signUp(['email' => 'asha@example.com']);
        $this->travel(2)->minutes();
        EngageflowLead::create(['client_id' => $this->client->id, 'engageflow_id' => 'ef-1', 'email' => 'asha@example.com', 'received_at' => now()]);

        $this->travel(3)->minutes();
        $this->artisan('leads:reconcile');

        $this->assertSame(0, Lead::count());
        Http::assertNothingSent();
    }

    #[Test]
    public function engageflow_contacts_that_match_nothing_are_kept_for_later(): void
    {
        $this->engageflowSends(['id' => 'ef-other', 'email' => 'someone@example.com']);

        $this->assertSame(1, EngageflowLead::count()); // may confirm a sign-up that arrives later
        $this->assertSame(0, SyncedTally::count());
    }

    #[Test]
    public function unmatched_and_failed_leads_stay(): void
    {
        $this->signUp(['email' => 'a@example.com']);
        Lead::factory()->for($this->page)->create(['client_id' => $this->client->id, 'status' => LeadStatus::Failed]);

        $this->engageflowSends(['id' => 'ef-x', 'email' => 'nobody@example.com']);

        $this->assertSame(2, Lead::count());
    }

    #[Test]
    public function the_count_adds_up_per_client_and_day(): void
    {
        SyncedTally::record($this->client->id);
        SyncedTally::record($this->client->id);
        $this->travel(1)->day();
        SyncedTally::record($this->client->id);
        SyncedTally::record(Client::factory()->create()->id);

        $this->assertSame(3, SyncedTally::since(now()->subDays(6), $this->client->id));
        $this->assertSame(1, SyncedTally::since(now(), $this->client->id));
        $this->assertSame(4, SyncedTally::since(now()->subDays(6)));
    }

    #[Test]
    public function the_dashboard_still_shows_how_many_were_synced(): void
    {
        $this->actingAs(User::factory()->create());
        foreach (range(1, 3) as $i) {
            SyncedTally::record($this->client->id);
        }

        Livewire::test(LeadStatsOverview::class)->assertSee('Synced (7 days)')->assertSee('Confirmed by EngageFlow, then deleted');
    }
}
