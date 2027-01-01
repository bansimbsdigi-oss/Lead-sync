<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\User;
use App\Models\WebhookLog;
use App\Notifications\LeadsFailedNotification;
use App\Services\LeadRetrier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The wait for EngageFlow data has a limit, so no lead waits for ever. */
class WaitLimitTest extends TestCase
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
            'leadsync.engageflow_max_wait_hours' => 24,
            'leadsync.engageflow_recheck_minutes' => 15,
            'leadsync.grace_minutes' => 0,
            'leadsync.wait_minutes' => [480, 480, 480],
            'leadsync.max_attempts' => 3,
            'leadsync.alerts.mail_to' => ['team@example.com'],
        ]);
        Notification::fake();

        $this->client = Client::factory()->create();
        $this->page = LandingPage::factory()->for($this->client)->create();
    }

    private function lead(): Lead
    {
        return Lead::factory()->for($this->page)->create([
            'client_id' => $this->client->id, 'email' => 'a@x.com', 'phone' => null, 'next_check_at' => now(),
        ]);
    }

    /** Moves the clock on and runs the every-minute check. */
    private function runAfter(int $minutes): void
    {
        $this->travel($minutes)->minutes();
        $this->artisan('leads:reconcile')->assertSuccessful();
    }

    private function engageflowPosts(): void
    {
        $this->postJson(
            route('webhooks.engageflow', $this->client->client_key),
            ['email' => 'someone-else@x.com'],
            ['X-Webhook-Secret' => $this->client->engageflow_webhook_secret],
        )->assertOk();
    }

    #[Test]
    public function a_new_lead_of_a_silent_client_is_sent_once_after_a_day(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $lead = $this->lead();

        $this->runAfter(0);
        $this->runAfter(24 * 60 - 1);
        Http::assertNothingSent();
        $this->assertSame(0, $lead->fresh()->attempt_count);

        $this->runAfter(16);
        Http::assertSentCount(1);
        $this->assertSame(1, $lead->fresh()->attempt_count);

        $this->runAfter(15);
        $this->runAfter(480);
        Http::assertSentCount(1);
    }

    #[Test]
    public function an_accepted_webhook_is_remembered_after_its_log_is_pruned(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $this->assertFalse($this->client->fresh()->heardFromEngageflow());

        $this->engageflowPosts();
        $this->travel(100)->days();
        $this->artisan('model:prune', ['--model' => [WebhookLog::class]])->assertSuccessful();

        $this->assertSame(0, WebhookLog::count());
        $this->assertTrue($this->client->fresh()->heardFromEngageflow());
        $this->assertFalse($this->client->fresh()->heardFromEngageflow(now()->subDay()));

        $this->lead();
        $this->runAfter(0);
        Http::assertSentCount(1);
    }

    #[Test]
    public function the_migration_fills_the_last_heard_time_from_the_logs(): void
    {
        $migration = require database_path('migrations/2027_01_01_000001_add_engageflow_wait_limit_columns.php');
        $migration->down();

        WebhookLog::create(['source' => WebhookLog::SOURCE_ENGAGEFLOW, 'client_id' => $this->client->id, 'payload' => []]);
        $silent = Client::factory()->create();
        $migration->up();

        $this->assertTrue($this->client->fresh()->engageflow_last_heard_at->equalTo(now()));
        $this->assertNull($silent->fresh()->engageflow_last_heard_at);
    }

    #[Test]
    public function a_refused_send_is_retried_without_engageflow_data_and_then_fails(): void
    {
        Http::fake(['*' => Http::response('boom', 500)]);

        $this->assertFailsAfterThreeTries();
    }

    #[Test]
    public function a_timed_out_send_is_retried_without_engageflow_data_and_then_fails(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection timed out'));

        $this->assertFailsAfterThreeTries();
    }

    private function assertFailsAfterThreeTries(): void
    {
        $this->engageflowPosts();
        $this->travel(1)->minutes();
        $lead = $this->lead();

        $this->runAfter(0);
        $this->runAfter(479);
        $this->assertSame(1, $lead->fresh()->attempt_count);

        $this->runAfter(1);
        $this->assertSame(2, $lead->fresh()->attempt_count);
        $this->runAfter(480);
        $this->assertSame(3, $lead->fresh()->attempt_count);
        $this->runAfter(480);

        $this->assertSame(LeadStatus::Failed, $lead->fresh()->status);
        $this->assertSame(3, $lead->syncAttempts()->count());

        $this->artisan('leads:notify-failures')->assertSuccessful();
        $this->assertNotNull($lead->fresh()->notified_at);
        Notification::assertSentOnDemand(LeadsFailedNotification::class);
    }

    #[Test]
    public function an_accepted_send_with_engageflow_silent_is_resent_a_day_late_and_then_fails(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $this->engageflowPosts();
        $this->travel(1)->minutes();
        $lead = $this->lead();
        $this->runAfter(0);
        Http::assertSentCount(1);

        foreach ([2, 3] as $try) {
            $this->runAfter(480);
            $this->runAfter(24 * 60 - 15);
            Http::assertSentCount($try - 1);
            $this->runAfter(15);
            Http::assertSentCount($try);
        }

        $this->runAfter(480);
        $this->runAfter(24 * 60 - 15);
        $this->assertSame(LeadStatus::Sent, $lead->fresh()->status);
        $this->runAfter(15);
        $this->assertSame(LeadStatus::Failed, $lead->fresh()->status);
        Http::assertSentCount(3);
    }

    #[Test]
    public function an_accepted_send_with_engageflow_talking_is_resent_on_time(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $this->engageflowPosts();
        $this->travel(1)->minutes();
        $lead = $this->lead();
        $this->runAfter(0);

        $this->travel(1)->hours();
        $this->engageflowPosts();
        $this->runAfter(419);
        Http::assertSentCount(1);
        $this->runAfter(1);

        Http::assertSentCount(2);
        $this->assertSame(2, $lead->fresh()->attempt_count);
    }

    #[Test]
    public function a_retry_starts_the_day_again(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $lead = $this->lead();
        $this->travel(3)->days();
        $lead->update(['status' => LeadStatus::Failed, 'next_check_at' => null]);
        $this->actingAs(User::factory()->create());

        $this->assertTrue(app(LeadRetrier::class)->retry($lead));

        $this->runAfter(0);
        $this->runAfter(24 * 60 - 15);
        Http::assertNothingSent();
        $this->runAfter(15);
        Http::assertSentCount(1);
    }

    #[Test]
    public function a_limit_of_zero_or_less_means_a_day(): void
    {
        $lead = $this->lead();

        foreach ([0, -5] as $hours) {
            config(['leadsync.engageflow_max_wait_hours' => $hours]);
            $this->assertFalse($lead->engageflowHasSpoken());
        }

        $this->travel(24)->hours();

        $this->assertTrue($lead->engageflowHasSpoken());
    }
}
