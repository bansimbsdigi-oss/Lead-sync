<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Filament\Resources\Leads\Schemas\LeadNotice;
use App\Jobs\SendLeadToPabbly;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\WebhookLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Tries only count once EngageFlow data has reached us for the client. */
class WaitForEngageflowTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private LandingPage $page;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        config([
            'leadsync.wait_for_engageflow' => true,
            'leadsync.engageflow_recheck_minutes' => 15,
            'leadsync.grace_minutes' => 0,
            'leadsync.wait_minutes' => [480, 480, 480],
            'leadsync.max_attempts' => 3,
        ]);
        Queue::fake();

        $this->client = Client::factory()->create();
        $this->page = LandingPage::factory()->for($this->client)->create();
    }

    private function lead(array $attributes = []): Lead
    {
        return Lead::factory()->for($this->page)->create([
            'client_id' => $this->client->id, 'email' => 'a@x.com', 'phone' => null, 'next_check_at' => now()->subSecond(),
            ...$attributes,
        ]);
    }

    /** An EngageFlow webhook about someone else reached us. */
    private function engageflowSpoke(?Client $client = null): void
    {
        WebhookLog::create([
            'source' => WebhookLog::SOURCE_ENGAGEFLOW,
            'client_id' => ($client ?? $this->client)->id,
            'payload' => ['email' => 'someone-else@x.com'],
        ]);
    }

    private function sentLead(int $attempts, int $minutesAgo = 480): Lead
    {
        $lead = $this->lead(['status' => LeadStatus::Sent, 'attempt_count' => $attempts]);
        $lead->syncAttempts()->create(['attempt_no' => $attempts, 'status_code' => 200, 'sent_at' => now()->subMinutes($minutesAgo)]);

        return $lead;
    }

    #[Test]
    public function a_new_lead_is_not_sent_while_engageflow_has_never_sent_data(): void
    {
        $lead = $this->lead();

        $this->artisan('leads:reconcile')->expectsOutputToContain('waiting for EngageFlow data 1')->assertSuccessful();

        Queue::assertNothingPushed();
        $this->assertSame(LeadStatus::Pending, $lead->fresh()->status);
        $this->assertSame(0, $lead->fresh()->attempt_count);
        $this->assertTrue($lead->fresh()->next_check_at->equalTo(now()->addMinutes(15)));
    }

    #[Test]
    public function another_clients_engageflow_data_does_not_count(): void
    {
        $this->engageflowSpoke(Client::factory()->create());
        $this->lead();

        $this->artisan('leads:reconcile');

        Queue::assertNothingPushed();
    }

    #[Test]
    public function a_new_lead_is_sent_once_engageflow_has_sent_data(): void
    {
        $this->engageflowSpoke();
        $lead = $this->lead();

        $this->artisan('leads:reconcile')->expectsOutputToContain('sent to Pabbly 1');

        Queue::assertPushed(SendLeadToPabbly::class, fn ($job) => $job->leadId === $lead->id);
    }

    #[Test]
    public function a_sent_lead_is_not_sent_again_until_engageflow_sends_data_after_that_send(): void
    {
        $this->travel(-10)->hours();
        $this->engageflowSpoke(); // before the send: says nothing about it
        $this->travelBack();
        $this->freezeSecond();

        $lead = $this->sentLead(1);

        $this->artisan('leads:reconcile')->expectsOutputToContain('waiting for EngageFlow data 1');

        Queue::assertNothingPushed();
        $this->assertSame(1, $lead->fresh()->attempt_count);
        $this->assertSame(LeadStatus::Sent, $lead->fresh()->status);

        $this->engageflowSpoke();
        $lead->refresh()->update(['next_check_at' => now()->subSecond()]); // due again

        $this->artisan('leads:reconcile')->expectsOutputToContain('sent to Pabbly 1');

        Queue::assertPushed(SendLeadToPabbly::class, 1);
    }

    #[Test]
    public function after_the_third_try_a_lead_only_fails_once_engageflow_sent_data_since(): void
    {
        $lead = $this->sentLead(3);

        $this->artisan('leads:reconcile');
        $this->assertSame(LeadStatus::Sent, $lead->fresh()->status);

        $this->engageflowSpoke();
        $lead->refresh()->update(['next_check_at' => now()->subSecond()]); // due again

        $this->artisan('leads:reconcile')->expectsOutputToContain('failed 1');
        $this->assertSame(LeadStatus::Failed, $lead->fresh()->status);
    }

    #[Test]
    public function the_lead_page_says_it_is_waiting_for_engageflow(): void
    {
        $lead = $this->lead()->load('client', 'syncAttempts');

        $this->assertStringContainsString('No EngageFlow data has reached Lead Sync for this client yet.', LeadNotice::text($lead));

        $this->engageflowSpoke();

        $this->assertStringNotContainsString('No EngageFlow data', LeadNotice::text($lead->fresh()->load('client', 'syncAttempts')));
    }

    #[Test]
    public function switched_off_the_rule_sends_as_before(): void
    {
        config(['leadsync.wait_for_engageflow' => false]);
        $this->lead();

        $this->artisan('leads:reconcile')->expectsOutputToContain('sent to Pabbly 1');

        Queue::assertPushed(SendLeadToPabbly::class, 1);
    }
}
