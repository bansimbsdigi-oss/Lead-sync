<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Resources\Clients\RelationManagers\LandingPagesRelationManager;
use App\Filament\Resources\LandingPages\Pages\EditLandingPage;
use App\Jobs\ProcessEngageflowLead;
use App\Jobs\ProcessLpLead;
use App\Jobs\SendLeadToPabbly;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\User;
use App\Models\WebhookLog;
use App\Notifications\WebhooksNotProcessedNotification;
use Filament\Actions\Testing\TestAction;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Regression tests for the three high bugs in BUGS.md. */
class HighBugFixesTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_URL = 'https://connect.pabbly.com/workflow/sendwebhookdata/client-a';

    private const PAGE_URL = 'https://connect.pabbly.com/workflow/sendwebhookdata/page-a';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        config(['leadsync.grace_minutes' => 5, 'leadsync.wait_minutes' => [5, 15, 30], 'leadsync.max_attempts' => 3]);
    }

    // --- Bug 1: saving an edit erased the Pabbly URL and EngageFlow secret ---

    #[Test]
    public function editing_a_client_keeps_its_pabbly_url_and_secret(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create(['pabbly_webhook_url' => self::CLIENT_URL, 'engageflow_webhook_secret' => 'secret-abc-123']);

        Livewire::test(EditClient::class, ['record' => $client->getRouteKey()])
            ->assertSchemaStateSet(['pabbly_webhook_url' => self::CLIENT_URL, 'engageflow_webhook_secret' => 'secret-abc-123'])
            ->fillForm(['name' => 'Renamed'])
            ->call('save')
            ->assertHasNoFormErrors();

        $client->refresh();
        $this->assertSame('Renamed', $client->name);
        $this->assertSame(self::CLIENT_URL, $client->pabbly_webhook_url);
        $this->assertSame('secret-abc-123', $client->engageflow_webhook_secret);
    }

    #[Test]
    public function editing_a_client_can_still_change_its_pabbly_url(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create(['pabbly_webhook_url' => self::CLIENT_URL]);

        Livewire::test(EditClient::class, ['record' => $client->getRouteKey()])
            ->fillForm(['pabbly_webhook_url' => self::PAGE_URL])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(self::PAGE_URL, $client->fresh()->pabbly_webhook_url);
    }

    #[Test]
    public function editing_a_landing_page_keeps_its_own_pabbly_url(): void
    {
        $this->actingAs(User::factory()->create());
        $page = LandingPage::factory()->for(Client::factory())->create(['pabbly_webhook_url' => self::PAGE_URL]);

        Livewire::test(EditLandingPage::class, ['record' => $page->getRouteKey()])
            ->assertSchemaStateSet(['pabbly_webhook_url' => self::PAGE_URL])
            ->fillForm(['name' => 'Renamed page'])
            ->call('save')
            ->assertHasNoFormErrors();

        $page->refresh();
        $this->assertSame('Renamed page', $page->name);
        $this->assertSame(self::PAGE_URL, $page->pabbly_webhook_url);
    }

    #[Test]
    public function editing_a_landing_page_from_the_client_page_keeps_its_pabbly_url(): void
    {
        $this->actingAs(User::factory()->create());
        $client = Client::factory()->create();
        $page = LandingPage::factory()->for($client)->create(['pabbly_webhook_url' => self::PAGE_URL]);

        Livewire::test(LandingPagesRelationManager::class, ['ownerRecord' => $client, 'pageClass' => ViewClient::class])
            ->callAction(TestAction::make('edit')->table($page), ['name' => 'Renamed in modal'])
            ->assertHasNoFormErrors();

        $page->refresh();
        $this->assertSame('Renamed in modal', $page->name);
        $this->assertSame(self::PAGE_URL, $page->pabbly_webhook_url);
    }

    // --- Bug 2: a stale queued send job sent the lead a second time ---

    #[Test]
    public function a_second_queued_job_for_the_same_try_does_not_send_again(): void
    {
        Http::fake(['https://connect.pabbly.com/*' => Http::response('ok')]);
        $client = Client::factory()->create(['pabbly_webhook_url' => self::CLIENT_URL]);
        $page = LandingPage::factory()->for($client)->create();
        $lead = Lead::factory()->for($page)->create([
            'client_id' => $client->id, 'status' => LeadStatus::Pending, 'attempt_count' => 0, 'next_check_at' => now()->subMinute(),
        ]);

        // The queue is slow: reconcile queues a job, the claim runs out, and it queues another.
        Queue::fake();
        $this->artisan('leads:reconcile')->assertSuccessful();
        $this->travel(3)->minutes();
        $this->artisan('leads:reconcile')->assertSuccessful();
        Queue::assertPushed(SendLeadToPabbly::class, 2);

        // Then the worker runs both (called directly: Queue::fake also swallows dispatch_sync).
        foreach (Queue::pushed(SendLeadToPabbly::class) as $job) {
            app()->call([$job, 'handle']);
        }

        Http::assertSentCount(1);
        $lead->refresh();
        $this->assertSame(1, $lead->attempt_count);
        $this->assertSame(LeadStatus::Sent, $lead->status);
        $this->assertCount(1, $lead->syncAttempts);
    }

    #[Test]
    public function the_next_try_is_still_sent_after_a_stale_job_was_skipped(): void
    {
        Http::fake(['https://connect.pabbly.com/*' => Http::response('ok')]);
        $client = Client::factory()->create(['pabbly_webhook_url' => self::CLIENT_URL]);
        $lead = Lead::factory()->for(LandingPage::factory()->for($client))->create([
            'client_id' => $client->id, 'status' => LeadStatus::Sent, 'attempt_count' => 1, 'next_check_at' => now()->subMinute(),
        ]);

        dispatch_sync(new SendLeadToPabbly($lead->id, 0)); // left over from try 1: skipped
        dispatch_sync(new SendLeadToPabbly($lead->id, 1)); // the real try 2

        Http::assertSentCount(1);
        $this->assertSame(2, $lead->fresh()->attempt_count);
    }

    // --- Bug 3: a webhook whose processing failed was lost silently ---

    /** A webhook we answered "received" but whose job failed, $minutesAgo minutes ago. */
    private function stuckLpLog(LandingPage $page, int $minutesAgo = 20, array $attributes = []): WebhookLog
    {
        $log = WebhookLog::create([
            'source' => WebhookLog::SOURCE_LP,
            'client_id' => $page->client_id,
            'landing_page_id' => $page->id,
            'payload' => ['name' => 'Asha Rao', 'email' => 'asha@example.com', 'phone' => '9876501234'],
            'error' => 'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away',
            ...$attributes,
        ]);
        $log->forceFill(['created_at' => now()->subMinutes($minutesAgo), 'updated_at' => now()->subMinutes($minutesAgo)])->saveQuietly();

        return $log;
    }

    #[Test]
    public function a_failed_lp_webhook_is_processed_again_and_the_lead_is_created(): void
    {
        $page = LandingPage::factory()->for(Client::factory())->create();
        $log = $this->stuckLpLog($page);

        $this->artisan('webhooks:retry')->expectsOutputToContain('Queued again 1')->assertSuccessful();

        $log->refresh();
        $this->assertNotNull($log->processed_at);
        $this->assertNull($log->error);
        $this->assertSame(1, $log->retries);
        $this->assertDatabaseHas('leads', ['client_id' => $page->client_id, 'email' => 'asha@example.com']);
    }

    #[Test]
    public function a_failed_engageflow_webhook_is_queued_again(): void
    {
        Queue::fake();
        $client = Client::factory()->create();
        $log = WebhookLog::create(['source' => WebhookLog::SOURCE_ENGAGEFLOW, 'client_id' => $client->id, 'payload' => ['email' => 'a@example.com'], 'error' => 'Lock timeout']);
        $log->forceFill(['updated_at' => now()->subMinutes(20)])->saveQuietly();

        $this->artisan('webhooks:retry')->assertSuccessful();

        Queue::assertPushed(ProcessEngageflowLead::class, fn ($job) => $job->webhookLogId === $log->id);
    }

    #[Test]
    public function recent_processed_and_other_logs_are_left_alone(): void
    {
        Queue::fake();
        $page = LandingPage::factory()->for(Client::factory())->create();
        $this->stuckLpLog($page, minutesAgo: 5);                                   // still within the job's own retries
        $this->stuckLpLog($page, attributes: ['processed_at' => now()->subMinutes(19)]); // done
        $this->stuckLpLog($page, attributes: ['gave_up_at' => now()->subMinutes(19)]);   // already reported

        $this->artisan('webhooks:retry')->expectsOutputToContain('Queued again 0, gave up on 0')->assertSuccessful();

        Queue::assertNothingPushed();
    }

    #[Test]
    public function a_retried_log_waits_before_it_is_retried_again(): void
    {
        Queue::fake();
        $log = $this->stuckLpLog(LandingPage::factory()->for(Client::factory())->create());

        $this->artisan('webhooks:retry');
        $this->travel(5)->minutes();
        $this->artisan('webhooks:retry');
        Queue::assertPushed(ProcessLpLead::class, 1);

        $this->travel(11)->minutes();
        $this->artisan('webhooks:retry');
        Queue::assertPushed(ProcessLpLead::class, 2);
        $this->assertSame(2, $log->fresh()->retries);
    }

    #[Test]
    public function the_team_is_alerted_once_when_a_webhook_keeps_failing(): void
    {
        Queue::fake();
        Notification::fake();
        config(['leadsync.alerts.mail_to' => ['ops@example.com'], 'leadsync.alerts.slack_webhook_url' => null]);
        $log = $this->stuckLpLog(LandingPage::factory()->for(Client::factory(['name' => 'Coach Meera']))->create(), attributes: ['retries' => 3]);

        $this->artisan('webhooks:retry')->expectsOutputToContain('gave up on 1')->assertSuccessful();
        $this->artisan('webhooks:retry')->expectsOutputToContain('gave up on 0');

        Queue::assertNothingPushed();
        Notification::assertSentOnDemandTimes(WebhooksNotProcessedNotification::class, 1);
        Notification::assertSentOnDemand(WebhooksNotProcessedNotification::class, function ($notification) use ($log) {
            $text = implode("\n", $notification->lines());

            return str_contains($text, "Webhook log #{$log->id}") && str_contains($text, 'Coach Meera')
                && ! str_contains($text, 'asha@example.com'); // no personal details in alerts
        });
        $this->assertNotNull($log->fresh()->gave_up_at);
    }

    #[Test]
    public function a_failed_alert_is_tried_again_next_run(): void
    {
        config(['leadsync.alerts.mail_to' => [], 'leadsync.alerts.slack_webhook_url' => 'https://hooks.slack.test/x']);
        Http::fake(['https://hooks.slack.test/*' => Http::response('down', 500)]);
        $log = $this->stuckLpLog(LandingPage::factory()->for(Client::factory())->create(), attributes: ['retries' => 3]);

        $this->artisan('webhooks:retry')->expectsOutputToContain('Could not send the alert');

        $this->assertNull($log->fresh()->gave_up_at);
    }

    #[Test]
    public function given_up_webhooks_can_be_retried_by_hand(): void
    {
        $page = LandingPage::factory()->for(Client::factory())->create();
        $log = $this->stuckLpLog($page, attributes: ['retries' => 3, 'gave_up_at' => now()->subMinutes(10)]);

        $this->artisan('webhooks:retry', ['--given-up' => true])->expectsOutputToContain('Queued again 1')->assertSuccessful();

        $log->refresh();
        $this->assertNotNull($log->processed_at);
        $this->assertNull($log->gave_up_at);
        $this->assertDatabaseHas('leads', ['email' => 'asha@example.com']);
    }

    #[Test]
    public function webhooks_retry_is_scheduled(): void
    {
        $this->assertTrue(collect(app(Schedule::class)->events())
            ->contains(fn ($event) => str_contains((string) $event->command, 'webhooks:retry')));
    }
}
