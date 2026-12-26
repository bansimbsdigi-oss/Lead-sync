<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Jobs\SendLeadToPabbly;
use App\Models\Client;
use App\Models\EngageflowLead;
use App\Models\LandingPage;
use App\Models\Lead;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReconcileLeadsTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private LandingPage $page;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        config(['leadsync.grace_minutes' => 5, 'leadsync.wait_minutes' => [5, 15, 30], 'leadsync.max_attempts' => 3]);

        $this->client = Client::factory()->create(['engageflow_webhook_secret' => 's3cret']);
        $this->page = LandingPage::factory()->for($this->client)->create();
    }

    private function lead(array $attributes = []): Lead
    {
        return Lead::factory()->for($this->page)->create([
            'client_id' => $this->client->id, 'email' => 'a@x.com', 'phone' => null, 'next_check_at' => now()->subSecond(),
            ...$attributes,
        ]);
    }

    // --- One run ------------------------------------------------------------

    #[Test]
    public function a_due_lead_is_queued_for_pabbly_and_claimed(): void
    {
        Queue::fake();
        $lead = $this->lead();

        $this->artisan('leads:reconcile')->expectsOutputToContain('sent to Pabbly 1')->assertSuccessful();

        Queue::assertPushed(SendLeadToPabbly::class, fn ($job) => $job->leadId === $lead->id);
        $this->assertTrue($lead->fresh()->next_check_at->equalTo(now()->addMinutes(2)));
        $this->assertSame(0, $lead->fresh()->attempt_count); // only the job uses a try
    }

    #[Test]
    public function the_claim_stops_a_second_run_from_queueing_it_again(): void
    {
        Queue::fake();
        $this->lead();

        $this->artisan('leads:reconcile');
        $this->artisan('leads:reconcile');

        Queue::assertPushed(SendLeadToPabbly::class, 1);
    }

    #[Test]
    public function leads_not_yet_due_or_closed_are_left_alone(): void
    {
        Queue::fake();
        $this->lead(['next_check_at' => now()->addMinute()]);
        $this->lead(['email' => 'b@x.com', 'status' => LeadStatus::Synced]);
        $this->lead(['email' => 'c@x.com', 'status' => LeadStatus::Failed]);
        $this->lead(['email' => 'd@x.com', 'status' => LeadStatus::Invalid]);

        $this->artisan('leads:reconcile');

        Queue::assertNothingPushed();
    }

    #[Test]
    public function a_lead_found_in_engageflow_is_synced_instead_of_sent(): void
    {
        Queue::fake();
        $lead = $this->lead();
        EngageflowLead::factory()->for($this->client)->create(['email' => 'a@x.com', 'engageflow_id' => 'ef_5']);

        $this->artisan('leads:reconcile')->expectsOutputToContain('Synced 1');

        Queue::assertNothingPushed();
        $this->assertSame(LeadStatus::Synced, $lead->fresh()->status);
    }

    #[Test]
    public function a_lead_out_of_tries_is_marked_failed(): void
    {
        Queue::fake();
        $lead = $this->lead(['status' => LeadStatus::Sent, 'attempt_count' => 3]);

        $this->artisan('leads:reconcile')->expectsOutputToContain('failed 1');

        Queue::assertNothingPushed();
        $this->assertSame(LeadStatus::Failed, $lead->fresh()->status);
        $this->assertNull($lead->fresh()->next_check_at);
    }

    #[Test]
    public function a_lead_busy_in_another_process_is_skipped_this_minute(): void
    {
        Queue::fake();
        $lead = $this->lead();
        $lock = Cache::lock("lead:{$lead->id}", 10);
        $lock->get();

        $this->artisan('leads:reconcile')->expectsOutputToContain('skipped (busy or changed) 1');

        Queue::assertNothingPushed();
        $lock->release();
    }

    #[Test]
    public function it_is_scheduled_every_minute(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command ?? '', 'leads:reconcile'));

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
    }

    // --- Whole life cycle (sync queue, fake Pabbly) -------------------------

    #[Test]
    public function an_unconfirmed_lead_is_tried_3_times_then_fails(): void
    {
        Http::fake(['*' => Http::response('OK', 200)]);

        $this->postJson('/api/webhooks/lp/'.$this->page->lp_key, ['email' => 'ravi@example.com'])->assertOk();
        $lead = Lead::sole();

        $this->artisan('leads:reconcile'); // grace period not over
        Http::assertSentCount(0);

        $this->travel(5)->minutes();
        $this->artisan('leads:reconcile');
        $this->assertSame([LeadStatus::Sent, 1], [$lead->fresh()->status, $lead->fresh()->attempt_count]);

        $this->travel(4)->minutes();
        $this->artisan('leads:reconcile'); // 5-minute wait not over
        $this->assertSame(1, $lead->fresh()->attempt_count);

        $this->travel(1)->minutes();
        $this->artisan('leads:reconcile');
        $this->assertSame(2, $lead->fresh()->attempt_count);

        $this->travel(15)->minutes();
        $this->artisan('leads:reconcile');
        $this->assertSame(3, $lead->fresh()->attempt_count);

        $this->travel(30)->minutes();
        $this->artisan('leads:reconcile');

        $this->assertSame(LeadStatus::Failed, $lead->fresh()->status);
        Http::assertSentCount(3);
        $this->assertSame([1, 2, 3], $lead->syncAttempts()->orderBy('attempt_no')->pluck('attempt_no')->all());

        $this->travel(60)->minutes();
        $this->artisan('leads:reconcile');
        Http::assertSentCount(3); // never a 4th try
    }

    #[Test]
    public function engageflows_confirmation_stops_the_retries(): void
    {
        Http::fake(['*' => Http::response('OK', 200)]);

        $this->postJson('/api/webhooks/lp/'.$this->page->lp_key, ['email' => 'ravi@example.com']);
        $lead = Lead::sole();

        $this->travel(5)->minutes();
        $this->artisan('leads:reconcile'); // try 1

        $this->withHeaders(['X-Webhook-Secret' => 's3cret'])
            ->postJson('/api/webhooks/engageflow/'.$this->client->client_key, ['id' => 'ef_77', 'email' => 'ravi@example.com'])
            ->assertOk();

        $this->assertSame(LeadStatus::Synced, $lead->fresh()->status);

        $this->travel(60)->minutes();
        $this->artisan('leads:reconcile');
        Http::assertSentCount(1);
    }
}
