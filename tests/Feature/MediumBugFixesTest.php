<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Events\PabblyWebhookBroken;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\LandingPages\Pages\EditLandingPage;
use App\Jobs\SendLeadToPabbly;
use App\Listeners\SendPabblyWebhookBrokenAlert;
use App\Models\Client;
use App\Models\EngageflowLead;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\User;
use App\Models\WebhookLog;
use App\Services\EngageflowPayloadParser;
use App\Services\LeadRetrier;
use App\Services\PabblyResult;
use App\Services\SystemHealth;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/** Regression tests for the medium bugs in BUGS.md. */
class MediumBugFixesTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_URL = 'https://connect.pabbly.com/workflow/sendwebhookdata/client-a';

    private Client $client;

    private LandingPage $page;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        config(['leadsync.grace_minutes' => 5, 'leadsync.wait_minutes' => [5, 15, 30], 'leadsync.max_attempts' => 3]);

        $this->client = Client::factory()->create(['name' => 'Coach Ravi', 'pabbly_webhook_url' => self::CLIENT_URL]);
        $this->page = LandingPage::factory()->for($this->client)->create(['name' => 'Free Webinar']);
    }

    private function dueLead(array $attributes = []): Lead
    {
        return Lead::factory()->for($this->page)->create([
            'client_id' => $this->client->id, 'email' => 'ravi@example.com', 'phone' => '919876543210',
            'status' => LeadStatus::Pending, 'attempt_count' => 0, 'next_check_at' => now()->subMinute(),
            ...$attributes,
        ]);
    }

    // --- Bug 4: a turned-off client's leads were still sent ---

    #[Test]
    public function a_turned_off_clients_leads_wait_and_are_sent_once_it_is_back_on(): void
    {
        Queue::fake();
        $lead = $this->dueLead();
        $this->client->update(['is_active' => false]);

        $this->artisan('leads:reconcile');
        Queue::assertNothingPushed();
        $this->assertSame(0, $lead->fresh()->attempt_count);

        $this->client->update(['is_active' => true]);
        $this->artisan('leads:reconcile');
        Queue::assertPushed(SendLeadToPabbly::class, 1);
    }

    #[Test]
    public function a_send_queued_before_the_client_was_turned_off_uses_no_try(): void
    {
        Http::fake();
        $lead = $this->dueLead();
        $this->client->update(['is_active' => false]);

        dispatch_sync(new SendLeadToPabbly($lead->id, 0));

        Http::assertNothingSent();
        $this->assertSame(0, $lead->fresh()->attempt_count);
    }

    // --- Bug 7: manual Retry raced with a running send ---

    #[Test]
    public function retry_does_not_run_while_a_send_holds_the_lead(): void
    {
        $this->travelBack(); // the lock's wait counts real time: a frozen clock would wait forever
        $lead = $this->dueLead(['status' => LeadStatus::Failed, 'attempt_count' => 3, 'next_check_at' => null]);
        $lock = Cache::lock("lead:{$lead->id}", 30);
        $lock->get();

        $this->assertFalse(app(LeadRetrier::class)->retry($lead));
        $this->assertSame(LeadStatus::Failed, $lead->fresh()->status);

        $lock->release();
        $this->assertTrue(app(LeadRetrier::class)->retry($lead));
        $this->assertSame(0, $lead->fresh()->attempt_count);
        $this->assertSame(LeadStatus::Pending, $lead->fresh()->status);
    }

    #[Test]
    public function retry_skips_a_lead_that_was_confirmed_meanwhile(): void
    {
        $lead = $this->dueLead(['status' => LeadStatus::Sent, 'attempt_count' => 1]);
        $stale = Lead::find($lead->id); // the copy the admin page loaded
        $lead->markSynced(EngageflowLead::create(['client_id' => $lead->client_id, 'engageflow_id' => 'ef-1', 'received_at' => now()]));

        $this->assertFalse(app(LeadRetrier::class)->retry($stale));
        $this->assertSame(LeadStatus::Synced, $lead->fresh()->status);
    }

    // --- Bug 8: crashed send jobs were invisible and repeated forever ---

    #[Test]
    public function a_crashed_send_counts_as_a_try_with_the_error(): void
    {
        $lead = $this->dueLead();

        (new SendLeadToPabbly($lead->id, 0))->failed(new RuntimeException('Deadlock found'));

        $lead->refresh();
        $this->assertSame(1, $lead->attempt_count);
        $this->assertSame(LeadStatus::Sent, $lead->status);
        $this->assertTrue($lead->next_check_at->equalTo(now()->addMinutes(5)));
        $this->assertStringContainsString('Deadlock found', $lead->syncAttempts()->first()->error);
    }

    #[Test]
    public function a_crash_after_the_try_was_recorded_or_a_busy_lead_is_not_counted(): void
    {
        $lead = $this->dueLead(['attempt_count' => 1, 'status' => LeadStatus::Sent]);

        (new SendLeadToPabbly($lead->id, 0))->failed(new RuntimeException('late crash')); // try already recorded
        (new SendLeadToPabbly($lead->id, 1))->failed(new LockTimeoutException);           // never started

        $this->assertSame(1, $lead->fresh()->attempt_count);
        $this->assertCount(0, $lead->syncAttempts);
    }

    #[Test]
    public function recent_crashed_jobs_turn_health_red(): void
    {
        app(SystemHealth::class)->recordSchedulerRun();
        app(SystemHealth::class)->recordReconcileSuccess();
        $crash = fn ($when) => DB::table('failed_jobs')->insert([
            'uuid' => (string) str()->uuid(), 'connection' => 'database', 'queue' => 'default',
            'payload' => '{}', 'exception' => 'boom', 'failed_at' => $when,
        ]);

        $crash(now()->subHours(3));
        $this->getJson('/api/health')->assertOk()->assertJsonPath('queue.failed_jobs', 1);

        // One recent crash is a dashboard warning; several turn /health red.
        $crash(now()->subMinutes(10));
        $this->getJson('/api/health')->assertOk()->assertJsonPath('queue.failed_jobs_last_hour', 1);

        $crash(now()->subMinutes(5));
        $crash(now()->subMinutes(1));
        $this->getJson('/api/health')->assertStatus(503)->assertJsonPath('queue.failed_jobs_last_hour', 3);
    }

    // --- Bugs 5 and 6: one broken alert channel repeated or silenced alerts ---

    /** @var list<string> channel => recipient of every alert actually delivered */
    private array $delivered = [];

    private bool $slackWorks = false;

    private function alertsTo(array $mailTo, ?string $slack, bool $slackWorks): void
    {
        $this->slackWorks = $slackWorks;
        config([
            'leadsync.alerts.mail_to' => $mailTo,
            'leadsync.alerts.slack_webhook_url' => $slack,
            'leadsync.alerts.notify_clients' => true,
            'leadsync.alerts.timezone' => 'UTC',
        ]);
        Http::fake(['https://hooks.slack.test/*' => fn () => $this->slackWorks ? Http::response('ok') : Http::response('invalid_token', 403)]);
        Event::listen(NotificationSent::class, function (NotificationSent $event) {
            $this->delivered[] = $event->channel.' '.json_encode($event->notifiable->routes);
        });
    }

    private function failedLead(): Lead
    {
        return $this->dueLead(['status' => LeadStatus::Failed, 'attempt_count' => 3, 'next_check_at' => null]);
    }

    #[Test]
    public function a_broken_slack_webhook_does_not_repeat_the_email_or_skip_the_client(): void
    {
        $this->alertsTo(['ops@example.com'], 'https://hooks.slack.test/x', slackWorks: false);
        $this->client->update(['notify_to' => 'ravi@coach.example']);
        $lead = $this->failedLead();

        $this->artisan('leads:notify-failures')->assertSuccessful();
        $this->travel(15)->minutes();
        $this->artisan('leads:notify-failures')->expectsOutputToContain('Nothing to report');

        $this->assertNotNull($lead->fresh()->notified_at);
        $this->assertCount(2, $this->delivered); // the team email once, the client email once
        $this->assertStringContainsString('ops@example.com', $this->delivered[0]);
        $this->assertStringContainsString('ravi@coach.example', $this->delivered[1]);
    }

    #[Test]
    public function when_every_team_channel_fails_nothing_is_marked_and_the_client_waits(): void
    {
        $this->alertsTo([], 'https://hooks.slack.test/x', slackWorks: false);
        $this->client->update(['notify_to' => 'ravi@coach.example']);
        $lead = $this->failedLead();

        $this->artisan('leads:notify-failures')->expectsOutputToContain('Could not send the alert for Coach Ravi');

        $this->assertNull($lead->fresh()->notified_at);
        $this->assertSame([], $this->delivered);
    }

    #[Test]
    public function a_broken_url_alert_that_could_not_be_sent_is_tried_again_on_the_next_broken_send(): void
    {
        $this->alertsTo([], 'https://hooks.slack.test/x', slackWorks: false);
        $event = new PabblyWebhookBroken($this->dueLead(), new PabblyResult(null, []));
        $listener = app(SendPabblyWebhookBrokenAlert::class);

        $listener->handle($event);
        $this->assertSame([], $this->delivered);

        $this->slackWorks = true; // Slack fixed
        $listener->handle($event);
        $listener->handle($event); // now in the cooldown

        $this->assertCount(1, $this->delivered);
    }

    #[Test]
    public function a_health_warning_that_could_not_be_sent_is_tried_again_next_hour(): void
    {
        $this->alertsTo([], 'https://hooks.slack.test/x', slackWorks: false);
        WebhookLog::create(['source' => WebhookLog::SOURCE_LP, 'client_id' => $this->client->id, 'landing_page_id' => $this->page->id, 'payload' => ['a' => 1]])
            ->forceFill(['created_at' => now()->subDays(10)])->saveQuietly();

        $this->artisan('leads:health-check')->expectsOutputToContain('Could not send the health warning');
        $this->assertSame([], $this->delivered);

        $this->slackWorks = true;
        $this->travel(1)->hour();
        $this->artisan('leads:health-check')->expectsOutputToContain('Health warnings sent for 1 client');
        $this->travel(1)->hour();
        $this->artisan('leads:health-check')->expectsOutputToContain('Health warnings sent for 0 client');

        $this->assertCount(1, $this->delivered);
    }

    // --- Bug 9: over-long values crashed intake on MySQL ---

    #[Test]
    public function over_long_values_are_cut_to_fit_the_columns(): void
    {
        $this->postJson('/api/webhooks/lp/'.$this->page->lp_key, [
            'name' => str_repeat('Ab ', 150), 'email' => str_repeat('a', 250).'@example.com', 'phone' => '9876543210',
        ])->assertOk();

        $lead = Lead::latest('id')->first();
        $this->assertLessThanOrEqual(255, mb_strlen($lead->name));
        $this->assertNull($lead->email); // longer than any valid address
        $this->assertSame('919876543210', $lead->phone);
    }

    #[Test]
    public function an_over_long_engageflow_id_is_stored_as_a_stable_short_id(): void
    {
        $this->client->update(['engageflow_webhook_secret' => 'ef-secret']);
        $body = ['id' => str_repeat('x', 300), 'email' => 'ravi@example.com'];
        $send = fn () => $this->withHeaders(['X-Webhook-Secret' => 'ef-secret'])
            ->postJson('/api/webhooks/engageflow/'.$this->client->client_key, $body)->assertOk();

        $send();
        $send();

        $this->assertSame(1, EngageflowLead::count());
        $this->assertStringStartsWith('long:', EngageflowLead::first()->engageflow_id);
        $this->assertLessThanOrEqual(191, strlen(EngageflowLead::first()->engageflow_id));
    }

    // --- Bug 14: the parser took a nested object instead of the lead ---

    #[Test]
    public function a_lead_with_a_nested_contact_object_keeps_its_own_id_and_email(): void
    {
        $records = app(EngageflowPayloadParser::class)->parse([
            'id' => 'ef_1', 'email' => 'a@example.com', 'contact' => ['phone' => '9876543210'],
        ]);

        $this->assertCount(1, $records);
        $this->assertSame('ef_1', $records[0]['engageflow_id']);
        $this->assertSame('a@example.com', $records[0]['email']);
        $this->assertSame('9876543210', $records[0]['phone']); // from contact.phone
    }

    #[Test]
    public function an_event_wrapper_with_its_own_id_still_reads_the_lead_inside(): void
    {
        $records = app(EngageflowPayloadParser::class)->parse([
            'id' => 'evt_9', 'event' => 'lead.created', 'data' => ['id' => 'ef_2', 'email' => 'b@example.com'],
        ]);

        $this->assertSame('ef_2', $records[0]['engageflow_id']);
        $this->assertSame('b@example.com', $records[0]['email']);
    }

    // --- Bug 12: a new sign-up from someone whose lead Failed was never sent ---

    #[Test]
    public function a_new_sign_up_reopens_a_failed_lead_with_fresh_tries(): void
    {
        $lead = $this->dueLead(['status' => LeadStatus::Failed, 'attempt_count' => 3, 'next_check_at' => null, 'notified_at' => now()->subDay()]);
        $this->travel(2)->days();

        $this->postJson('/api/webhooks/lp/'.$this->page->lp_key, ['email' => 'ravi@example.com'])->assertOk();

        $lead->refresh();
        $this->assertSame(LeadStatus::Pending, $lead->status);
        $this->assertSame(0, $lead->attempt_count);
        $this->assertNull($lead->notified_at);
        $this->assertTrue($lead->next_check_at->equalTo(now()->addMinutes(5)));
        $this->assertSame(1, Lead::count());
    }

    #[Test]
    public function a_synced_lead_stays_done_on_a_new_sign_up(): void
    {
        $lead = $this->dueLead(['status' => LeadStatus::Synced, 'next_check_at' => null, 'synced_at' => now()]);

        $this->postJson('/api/webhooks/lp/'.$this->page->lp_key, ['email' => 'ravi@example.com'])->assertOk();

        $this->assertSame(LeadStatus::Synced, $lead->fresh()->status);
    }

    // --- Bug 13: one rate limit per IP was shared by every client ---

    #[Test]
    public function each_webhook_url_has_its_own_rate_limit(): void
    {
        config(['leadsync.webhook_rate_limit' => 2]);
        $other = LandingPage::factory()->for($this->client)->create();
        $post = fn (LandingPage $page) => $this->postJson('/api/webhooks/lp/'.$page->lp_key, ['email' => 'x@example.com']);

        $post($this->page)->assertOk();
        $post($this->page)->assertOk();
        $post($this->page)->assertStatus(429);
        $post($other)->assertOk(); // same IP, different page: not blocked
    }

    // --- Bug 11: the EngageFlow secret could be saved empty ---

    #[Test]
    public function a_clients_engageflow_secret_cannot_be_saved_empty(): void
    {
        $this->actingAs(User::factory()->create());
        $this->client->update(['engageflow_webhook_secret' => 'secret-abc-123']);

        Livewire::test(EditClient::class, ['record' => $this->client->getRouteKey()])
            ->fillForm(['engageflow_webhook_secret' => ''])
            ->call('save')
            ->assertHasFormErrors(['engageflow_webhook_secret' => 'required']);

        $this->assertSame('secret-abc-123', $this->client->fresh()->engageflow_webhook_secret);
    }

    #[Test]
    public function engageflow_secrets_are_required_by_default(): void
    {
        $config = file_get_contents(config_path('leadsync.php'));

        $this->assertStringContainsString("env('LEADSYNC_ENGAGEFLOW_REQUIRE_SECRET', true)", $config);
        $this->assertStringContainsString("env('LEADSYNC_ENGAGEFLOW_ALLOW_QUERY_SECRET', false)", $config);
    }

    // --- Bug 15: deleting a page or client lost leads without warning ---

    #[Test]
    public function a_landing_page_with_leads_cannot_be_deleted(): void
    {
        $this->actingAs(User::factory()->create());
        $this->dueLead()->sources()->create(['landing_page_id' => $this->page->id, 'submitted_at' => now()]);

        Livewire::test(EditLandingPage::class, ['record' => $this->page->getRouteKey()])
            ->assertActionDisabled('delete')
            ->callAction('delete');

        $this->assertModelExists($this->page);
    }

    #[Test]
    public function an_unused_landing_page_can_be_deleted(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(EditLandingPage::class, ['record' => $this->page->getRouteKey()])
            ->assertActionEnabled('delete')
            ->callAction('delete');

        $this->assertModelMissing($this->page);
    }

    #[Test]
    public function a_client_with_leads_still_being_sent_cannot_be_deleted(): void
    {
        $this->actingAs(User::factory()->create());
        $this->dueLead();

        Livewire::test(EditClient::class, ['record' => $this->client->getRouteKey()])
            ->assertActionDisabled('delete')
            ->callAction('delete');

        $this->assertModelExists($this->client);
    }

    #[Test]
    public function deleting_a_finished_client_says_what_will_be_lost(): void
    {
        $this->actingAs(User::factory()->create());
        $this->dueLead(['status' => LeadStatus::Synced, 'next_check_at' => null]);

        Livewire::test(EditClient::class, ['record' => $this->client->getRouteKey()])
            ->mountAction('delete')
            ->assertMountedActionModalSee(['1 lead(s)', 'cannot be undone', 'Sync history']);

        Livewire::test(EditClient::class, ['record' => $this->client->getRouteKey()])
            ->callAction('delete', ['confirm_name' => $this->client->name]);

        $this->assertModelMissing($this->client);
    }
}
