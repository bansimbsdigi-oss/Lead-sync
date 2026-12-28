<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Models\Client;
use App\Models\EngageflowLead;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\WebhookLog;
use App\Notifications\LeadsFailedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The default flow: a lead that isn't in EngageFlow goes to Pabbly at once;
 * each try waits for EngageFlow; after 3 unconfirmed tries the team is alerted.
 */
class ImmediateSendTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'ef-secret-123';

    private Client $client;

    private LandingPage $page;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'leadsync.grace_minutes' => 0,
            'leadsync.wait_minutes' => [5, 15, 30],
            'leadsync.max_attempts' => 3,
            'leadsync.delete_matched_leads' => true,
            'leadsync.alerts.mail_to' => ['team@example.com'],
            'leadsync.alerts.slack_webhook_url' => null,
        ]);
        $this->client = Client::factory()->create([
            'pabbly_webhook_url' => 'https://connect.pabbly.com/workflow/sendwebhookdata/a', 'engageflow_webhook_secret' => self::SECRET,
        ]);
        $this->page = LandingPage::factory()->for($this->client)->create();
        Http::fake(['https://connect.pabbly.com/*' => Http::response('ok')]);
    }

    private function signUp(string $email): void
    {
        $this->postJson('/api/webhooks/lp/'.$this->page->lp_key, ['email' => $email])->assertOk();
    }

    #[Test]
    public function a_new_lead_is_only_sent_straight_away_once_engageflow_has_sent_data(): void
    {
        config(['leadsync.wait_for_engageflow' => true]);

        $this->signUp('first@example.com');

        Http::assertNothingSent();
        $this->assertSame(LeadStatus::Pending, Lead::sole()->status);

        WebhookLog::create(['source' => WebhookLog::SOURCE_ENGAGEFLOW, 'client_id' => $this->client->id, 'payload' => ['email' => 'other@example.com']]);
        $this->signUp('second@example.com');

        Http::assertSentCount(1);
    }

    #[Test]
    public function an_unmatched_lead_is_sent_to_pabbly_straight_away(): void
    {
        $this->signUp('asha@example.com');

        Http::assertSentCount(1);
        $lead = Lead::sole();
        $this->assertSame(LeadStatus::Sent, $lead->status);
        $this->assertSame(1, $lead->attempt_count);
        $this->assertTrue($lead->next_check_at->between(now()->addMinutes(5)->subSecond(), now()->addMinutes(5)->addSecond()));
    }

    #[Test]
    public function a_lead_already_in_engageflow_is_deleted_and_never_sent(): void
    {
        EngageflowLead::create(['client_id' => $this->client->id, 'engageflow_id' => 'ef-1', 'email' => 'asha@example.com', 'received_at' => now()]);

        $this->signUp('asha@example.com');

        Http::assertNothingSent();
        $this->assertSame(0, Lead::count());
    }

    #[Test]
    public function a_held_client_collects_but_does_not_send(): void
    {
        $this->client->update(['hold_sends' => true]);

        $this->signUp('asha@example.com');

        Http::assertNothingSent();
        $this->assertSame(LeadStatus::Pending, Lead::sole()->status);
    }

    #[Test]
    public function three_unconfirmed_tries_then_an_alert(): void
    {
        Notification::fake();
        $this->signUp('asha@example.com'); // try 1, at once
        $lead = Lead::sole();

        $this->travel(5)->minutes();
        $this->artisan('leads:reconcile'); // EngageFlow silent: try 2
        $this->travel(15)->minutes();
        $this->artisan('leads:reconcile'); // try 3
        Http::assertSentCount(3);

        $this->travel(30)->minutes();
        $this->artisan('leads:reconcile'); // no tries left
        $this->assertSame(LeadStatus::Failed, $lead->fresh()->status);
        Http::assertSentCount(3);

        $this->artisan('leads:notify-failures');
        Notification::assertSentOnDemand(LeadsFailedNotification::class);
    }

    #[Test]
    public function engageflow_confirming_between_tries_deletes_the_lead(): void
    {
        $this->signUp('asha@example.com');
        $lead = Lead::sole();

        $this->withHeaders(['X-Webhook-Secret' => self::SECRET])
            ->postJson('/api/webhooks/engageflow/'.$this->client->client_key, ['id' => 'ef-asha', 'email' => 'asha@example.com', 'lead_ref' => (string) $lead->id])
            ->assertOk();

        $this->assertSame(0, Lead::count());
        $this->travel(5)->minutes();
        $this->artisan('leads:reconcile');
        Http::assertSentCount(1); // no second try
    }

    #[Test]
    public function a_waiting_time_can_still_be_set(): void
    {
        config(['leadsync.grace_minutes' => 5]);

        $this->signUp('asha@example.com');

        Http::assertNothingSent();
        $this->assertSame(LeadStatus::Pending, Lead::sole()->status);
    }
}
