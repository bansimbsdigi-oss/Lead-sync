<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\WebhookLog;
use App\Notifications\AlertCheckNotification;
use App\Notifications\ClientAutoHeldNotification;
use App\Notifications\LeadsFailedDigestNotification;
use App\Notifications\LeadsFailedNotification;
use App\Services\SystemHealth;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Regression tests for the "first week" risks in RISKS.md. */
class FirstWeekFixesTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private LandingPage $page;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'leadsync.alerts.mail_to' => ['team@example.com'],
            'leadsync.alerts.slack_webhook_url' => null,
            'leadsync.alerts.notify_clients' => false,
            'leadsync.alerts.timezone' => 'UTC',
            'leadsync.breaker' => ['enabled' => true, 'min_leads' => 5, 'expect_confirmation_minutes' => 15, 'window_minutes' => 60],
        ]);
        $this->client = Client::factory()->create(['pabbly_webhook_url' => 'https://connect.pabbly.com/workflow/sendwebhookdata/a']);
        $this->page = LandingPage::factory()->for($this->client)->create();
    }

    /** Leads that Pabbly accepted `$minutesAgo` minutes ago. */
    private function acceptedSends(int $count, int $minutesAgo, ?Client $client = null): void
    {
        $client ??= $this->client;
        $page = $client->is($this->client) ? $this->page : LandingPage::factory()->for($client)->create();

        for ($i = 0; $i < $count; $i++) {
            $lead = Lead::factory()->for($page)->create(['client_id' => $client->id, 'status' => LeadStatus::Sent, 'attempt_count' => 1]);
            $lead->syncAttempts()->create(['attempt_no' => 1, 'status_code' => 200, 'response_body' => 'ok', 'sent_at' => now()->subMinutes($minutesAgo)]);
        }
    }

    private function cronIsHealthy(): void
    {
        app(SystemHealth::class)->recordSchedulerRun();
        app(SystemHealth::class)->recordReconcileSuccess();
    }

    // --- 3. Circuit breaker ---------------------------------------------------

    #[Test]
    public function a_client_is_put_on_hold_when_engageflow_confirms_nothing(): void
    {
        Notification::fake();
        $this->acceptedSends(5, 20);

        $this->artisan('leads:check-confirmations')->assertSuccessful();

        $this->client->refresh();
        $this->assertTrue($this->client->hold_sends);
        $this->assertStringContainsString('EngageFlow confirmed none', $this->client->hold_reason);
        Notification::assertSentOnDemand(ClientAutoHeldNotification::class);

        // Held clients' leads wait instead of being sent again.
        $this->assertSame(0, Lead::dueForCheck()->count());
    }

    #[Test]
    public function the_breaker_stays_closed_when_anything_shows_engageflow_works(): void
    {
        Notification::fake();

        $this->acceptedSends(4, 20); // too few
        $this->artisan('leads:check-confirmations');
        $this->assertFalse($this->client->fresh()->hold_sends);

        $this->acceptedSends(3, 5); // too recent to expect a confirmation
        $this->artisan('leads:check-confirmations');
        $this->assertFalse($this->client->fresh()->hold_sends);

        $this->acceptedSends(1, 20);
        WebhookLog::create(['source' => WebhookLog::SOURCE_ENGAGEFLOW, 'client_id' => $this->client->id, 'payload' => [], 'headers' => []]);
        $this->artisan('leads:check-confirmations'); // EngageFlow spoke since
        $this->assertFalse($this->client->fresh()->hold_sends);

        Notification::assertNothingSent();
    }

    #[Test]
    public function one_confirmed_lead_keeps_the_breaker_closed(): void
    {
        Notification::fake();
        $this->acceptedSends(5, 20);
        Lead::first()->update(['status' => LeadStatus::Synced]);

        $this->artisan('leads:check-confirmations');

        $this->assertFalse($this->client->fresh()->hold_sends);
    }

    #[Test]
    public function turning_the_hold_off_clears_the_reason(): void
    {
        $this->client->update(['hold_sends' => true, 'hold_reason' => 'Automatic: test']);

        $this->client->update(['hold_sends' => false]);

        $this->assertNull($this->client->fresh()->hold_reason);
    }

    // --- 7 and 8. Health ------------------------------------------------------

    #[Test]
    public function health_goes_red_when_the_lead_check_stops_finishing(): void
    {
        app(SystemHealth::class)->recordSchedulerRun(); // cron starts, but reconcile never finishes

        $this->getJson('/api/health')->assertStatus(503)->assertJsonPath('lead_check.ok', false);

        $this->artisan('leads:reconcile');
        $this->getJson('/api/health')->assertOk()->assertJsonPath('lead_check.last_success_minutes_ago', 0);
    }

    #[Test]
    public function health_goes_red_for_overdue_leads_but_not_for_held_clients(): void
    {
        $this->cronIsHealthy();
        $lead = Lead::factory()->for($this->page)->create(['client_id' => $this->client->id, 'status' => LeadStatus::Pending, 'next_check_at' => now()->subMinutes(11)]);

        $this->getJson('/api/health')->assertStatus(503)->assertJsonPath('lead_check.overdue_leads', 1);

        $this->client->update(['hold_sends' => true]); // waiting on purpose
        $this->getJson('/api/health')->assertOk()->assertJsonPath('lead_check.overdue_leads', 0);
    }

    #[Test]
    public function health_goes_red_when_debug_is_left_on_in_production(): void
    {
        $this->cronIsHealthy();
        $this->app['env'] = 'production';
        config(['app.debug' => true]);

        $this->getJson('/api/health')->assertStatus(503)->assertJsonPath('settings.debug_in_production', true);
    }

    // --- 27. APP_KEY -----------------------------------------------------------

    private function changeAppKey(): void
    {
        $key = 'base64:'.base64_encode(Encrypter::generateKey('aes-256-cbc'));
        config(['app.key' => $key]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
    }

    #[Test]
    public function a_changed_app_key_is_reported_by_health_and_the_setup_check(): void
    {
        $this->cronIsHealthy();
        $this->client->update(['engageflow_webhook_secret' => 'saved-with-the-old-key']);

        $this->changeAppKey();

        $this->getJson('/api/health')->assertStatus(503)->assertJsonPath('settings.saved_secrets_readable', false);
        $this->artisan('leadsync:check')->expectsOutputToContain('APP_KEY no longer opens')->assertFailed();
    }

    // --- 9. Alerts --------------------------------------------------------------

    #[Test]
    public function many_clients_failing_at_once_get_one_team_alert(): void
    {
        Notification::fake();
        config(['leadsync.alerts.digest_over_clients' => 3]);

        foreach (Client::factory()->count(4)->create() as $client) {
            Lead::factory()->for(LandingPage::factory()->for($client))->create(['client_id' => $client->id, 'status' => LeadStatus::Failed]);
        }

        $this->artisan('leads:notify-failures')->assertSuccessful();

        Notification::assertSentOnDemandTimes(LeadsFailedDigestNotification::class, 1);
        Notification::assertSentOnDemandTimes(LeadsFailedNotification::class, 0); // clients' own copies are off here
        $this->assertSame(0, Lead::whereNull('notified_at')->count());
    }

    #[Test]
    public function a_few_clients_still_get_their_own_alert(): void
    {
        Notification::fake();
        config(['leadsync.alerts.digest_over_clients' => 3]);

        foreach (Client::factory()->count(2)->create() as $client) {
            Lead::factory()->for(LandingPage::factory()->for($client))->create(['client_id' => $client->id, 'status' => LeadStatus::Failed]);
        }

        $this->artisan('leads:notify-failures');

        Notification::assertSentOnDemandTimes(LeadsFailedNotification::class, 2);
        Notification::assertSentOnDemandTimes(LeadsFailedDigestNotification::class, 0);
    }

    #[Test]
    public function the_test_alert_reaches_every_channel_and_fails_without_any(): void
    {
        Notification::fake();

        $this->artisan('leadsync:test-alert')->expectsOutputToContain('Only one alert channel')->assertSuccessful();
        Notification::assertSentOnDemand(AlertCheckNotification::class);

        config(['leadsync.alerts.mail_to' => []]);
        $this->artisan('leadsync:test-alert')->assertFailed();
    }

    #[Test]
    public function the_mail_server_has_a_time_limit(): void
    {
        $this->assertSame(10, config('mail.mailers.smtp.timeout'));
    }

    // --- 26 and 33. Deploy and database -----------------------------------------

    #[Test]
    public function deploys_stop_on_failure_and_say_how_to_go_back(): void
    {
        $script = file_get_contents(base_path('deploy.sh'));

        $this->assertStringNotContainsString('leadsync:check || true', $script);
        $this->assertStringContainsString('check-platform-reqs', $script);
        $this->assertStringContainsString('git reset --hard $PREVIOUS && bash deploy.sh --no-pull', $script);
        $this->assertStringContainsString('--no-pull', $script);
    }

    #[Test]
    public function mysql_stores_dates_in_utc(): void
    {
        $this->assertSame('+00:00', config('database.connections.mysql.timezone'));
        $this->assertSame('+00:00', config('database.connections.mariadb.timezone'));
    }
}
