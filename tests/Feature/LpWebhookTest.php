<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Jobs\ProcessLpLead;
use App\Models\Client;
use App\Models\EngageflowLead;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\WebhookLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LpWebhookTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private LandingPage $page;

    protected function setUp(): void
    {
        parent::setUp();
        config(['leadsync.grace_minutes' => 5]);
        $this->client = Client::factory()->create();
        $this->page = LandingPage::factory()->for($this->client)->create(['name' => 'Free Webinar']);
    }

    private function postLead(array $data, ?LandingPage $page = null)
    {
        return $this->postJson('/api/webhooks/lp/'.($page ?? $this->page)->lp_key, $data);
    }

    // --- Endpoint -----------------------------------------------------------

    #[Test]
    public function unknown_landing_pages_are_rejected(): void
    {
        $this->postJson('/api/webhooks/lp/'.str_repeat('x', 40), ['email' => 'a@x.com'])->assertNotFound();
        $this->assertDatabaseCount('webhook_logs', 0);
    }

    #[Test]
    public function disabled_pages_are_rejected_but_turned_off_clients_still_collect_leads(): void
    {
        $this->page->update(['is_active' => false]);
        $this->postLead(['email' => 'a@x.com'])->assertStatus(410);
        $this->assertDatabaseCount('leads', 0);

        $this->page->update(['is_active' => true]);
        $this->client->update(['is_active' => false]);
        $this->postLead(['email' => 'a@x.com'])->assertOk();
        $this->assertDatabaseCount('leads', 1); // kept; sent once the client is back on
    }

    #[Test]
    public function empty_submissions_are_rejected(): void
    {
        $this->postLead([])->assertStatus(422);
        $this->assertDatabaseCount('webhook_logs', 0);
    }

    #[Test]
    public function it_logs_the_raw_request_and_queues_the_work(): void
    {
        Queue::fake();

        $this->withHeaders(['Cookie' => 'secret=1', 'Authorization' => 'Bearer abc', 'User-Agent' => 'Elementor'])
            ->postLead(['email' => 'a@x.com', 'utm_source' => 'fb'])
            ->assertOk()
            ->assertJson(['status' => 'received']);

        $log = WebhookLog::sole();
        $this->assertSame(WebhookLog::SOURCE_LP, $log->source);
        $this->assertSame($this->page->id, $log->landing_page_id);
        $this->assertSame($this->client->id, $log->client_id);
        $this->assertSame(['email' => 'a@x.com', 'utm_source' => 'fb'], $log->payload);
        $this->assertSame('Elementor', $log->headers['user-agent']);
        $this->assertArrayNotHasKey('cookie', $log->headers);
        $this->assertArrayNotHasKey('authorization', $log->headers);

        Queue::assertPushed(ProcessLpLead::class, fn ($job) => $job->webhookLogId === $log->id);
    }

    #[Test]
    public function it_accepts_normal_form_posts_too(): void
    {
        $this->post('/api/webhooks/lp/'.$this->page->lp_key, ['your-email' => 'Ravi@X.com', 'your-phone' => '98765 43210'])
            ->assertOk();

        $this->assertSame('ravi@x.com', Lead::sole()->email);
    }

    #[Test]
    public function webhooks_are_rate_limited_per_ip(): void
    {
        config(['leadsync.webhook_rate_limit' => 2]);

        $this->postLead(['email' => 'a@x.com'])->assertOk();
        $this->postLead(['email' => 'b@x.com'])->assertOk();
        $this->postLead(['email' => 'c@x.com'])->assertTooManyRequests();
    }

    // --- Processing ---------------------------------------------------------

    #[Test]
    public function a_new_lead_is_cleaned_saved_and_waits_for_the_grace_period(): void
    {
        $this->freezeSecond(); // the database keeps whole seconds

        $this->postLead(['Full Name' => '  Ravi  Kumar ', 'Email' => 'RAVI@Example.com', 'mobile' => '+91 98765-43210']);

        $lead = Lead::sole();
        $this->assertSame('Ravi Kumar', $lead->name);
        $this->assertSame('ravi@example.com', $lead->email);
        $this->assertSame('919876543210', $lead->phone);
        $this->assertSame(LeadStatus::Pending, $lead->status);
        $this->assertSame(0, $lead->attempt_count);
        $this->assertTrue($lead->next_check_at->equalTo(now()->addMinutes(5)));
        $this->assertSame($this->page->id, $lead->landing_page_id);
        $this->assertSame(1, $lead->sources()->count());
        $this->assertNotNull(WebhookLog::sole()->processed_at);
    }

    #[Test]
    public function the_landing_page_field_mapping_is_used(): void
    {
        $this->page->update(['field_mapping' => ['wa_no' => 'phone', 'contact.mail' => 'email']]);

        $this->postLead(['wa_no' => '9876543210', 'contact' => ['mail' => 'a@x.com']]);

        $lead = Lead::sole();
        $this->assertSame('919876543210', $lead->phone);
        $this->assertSame('a@x.com', $lead->email);
    }

    #[Test]
    public function a_submission_without_email_or_phone_becomes_invalid(): void
    {
        $this->postLead(['name' => 'Ravi', 'email' => 'not-an-email', 'phone' => '123']);

        $lead = Lead::sole();
        $this->assertSame(LeadStatus::Invalid, $lead->status);
        $this->assertNull($lead->next_check_at);
        $this->assertSame('No valid email or phone found in the submission.', WebhookLog::sole()->error);
    }

    #[Test]
    public function a_lead_already_in_engageflow_is_synced_straight_away(): void
    {
        EngageflowLead::factory()->for($this->client)->create(['email' => 'a@x.com', 'engageflow_id' => 'ef_1']);

        $this->postLead(['email' => 'A@x.com']);

        $lead = Lead::sole();
        $this->assertSame(LeadStatus::Synced, $lead->status);
        $this->assertSame('ef_1', $lead->engageflow_id);
    }

    #[Test]
    public function engageflow_leads_of_another_client_are_ignored(): void
    {
        EngageflowLead::factory()->create(['email' => 'a@x.com']); // another client

        $this->postLead(['email' => 'a@x.com']);

        $this->assertSame(LeadStatus::Pending, Lead::sole()->status);
    }

    // --- Same person again --------------------------------------------------

    #[Test]
    public function the_same_person_on_two_pages_of_one_client_is_one_lead_with_two_sources(): void
    {
        $secondPage = LandingPage::factory()->for($this->client)->create();

        $this->postLead(['email' => 'a@x.com']);
        $this->postLead(['email' => 'a@x.com', 'phone' => '9876543210', 'name' => 'Ravi'], $secondPage);

        $lead = Lead::sole();
        $this->assertSame($this->page->id, $lead->landing_page_id); // first page is kept
        $this->assertEqualsCanonicalizing([$this->page->id, $secondPage->id], $lead->sources()->pluck('landing_page_id')->all());
        $this->assertSame('919876543210', $lead->phone); // missing details filled in
        $this->assertSame('Ravi', $lead->name);
    }

    #[Test]
    public function a_repeat_is_found_by_phone_only_when_the_emails_do_not_disagree(): void
    {
        $this->postLead(['email' => 'a@x.com', 'phone' => '9876543210']);
        $this->postLead(['phone' => '+91 98765 43210']); // no email: same person
        $this->assertSame(1, Lead::count());

        $this->postLead(['email' => 'other@x.com', 'phone' => '9876543210']); // shared phone, other email: someone else
        $this->assertSame(2, Lead::count());
        $this->assertSame('a@x.com', Lead::oldest('id')->first()->email); // existing details are not overwritten
    }

    #[Test]
    public function a_duplicate_delivery_of_the_same_page_adds_no_extra_source(): void
    {
        $this->postLead(['email' => 'a@x.com']);
        $this->postLead(['email' => 'a@x.com']);

        $this->assertSame(1, Lead::sole()->sources()->count());

        $this->travel(3)->minutes(); // outside the 2-minute window: a real second visit
        $this->postLead(['email' => 'a@x.com']);

        $this->assertSame(2, Lead::sole()->sources()->count());
    }

    #[Test]
    public function the_same_person_under_two_clients_is_two_leads(): void
    {
        $otherPage = LandingPage::factory()->create();

        $this->postLead(['email' => 'a@x.com']);
        $this->postLead(['email' => 'a@x.com'], $otherPage);

        $this->assertSame(2, Lead::count());
    }

    #[Test]
    public function a_synced_lead_that_submits_again_stays_synced(): void
    {
        $this->freezeTime();
        $lead = Lead::factory()->for($this->page)->create([
            'client_id' => $this->client->id, 'email' => 'a@x.com', 'status' => LeadStatus::Synced, 'next_check_at' => null,
        ]);

        $this->postLead(['email' => 'a@x.com']);

        $this->assertSame(LeadStatus::Synced, $lead->fresh()->status);
        $this->assertNull($lead->fresh()->next_check_at);
    }

    #[Test]
    public function a_pending_lead_gets_synced_once_a_new_detail_matches_engageflow(): void
    {
        $this->postLead(['email' => 'a@x.com']);
        EngageflowLead::factory()->for($this->client)->create(['email' => null, 'phone' => '919876543210', 'engageflow_id' => 'ef_9']);

        $this->postLead(['email' => 'a@x.com', 'phone' => '9876543210'], LandingPage::factory()->for($this->client)->create());

        $this->assertSame(LeadStatus::Synced, Lead::sole()->status);
    }

    #[Test]
    public function the_job_does_nothing_when_run_twice(): void
    {
        Queue::fake();
        $this->postLead(['email' => 'a@x.com']);
        $logId = WebhookLog::sole()->id;

        // Run the job directly (Queue::fake() would swallow dispatch_sync too).
        app()->call([new ProcessLpLead($logId), 'handle']);
        app()->call([new ProcessLpLead($logId), 'handle']);

        $this->assertSame(1, Lead::count());
        $this->assertSame(1, Lead::sole()->sources()->count());
    }
}
