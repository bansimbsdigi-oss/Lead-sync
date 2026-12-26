<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Events\PabblyUnreachable;
use App\Events\PabblyWebhookBroken;
use App\Listeners\SendPabblyUnreachableAlert;
use App\Listeners\SendPabblyWebhookBrokenAlert;
use App\Models\Client;
use App\Models\EngageflowLead;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\User;
use App\Models\WebhookLog;
use App\Notifications\AlertNotification;
use App\Notifications\ClientAutoHeldNotification;
use App\Notifications\ClientHealthNotification;
use App\Notifications\LeadsFailedNotification;
use App\Notifications\PabblyUnreachableNotification;
use App\Notifications\PabblyWebhookBrokenNotification;
use App\Notifications\WebhooksNotProcessedNotification;
use App\Services\AlertRecipients;
use App\Services\PabblyResult;
use App\Services\SystemHealth;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AlertFixesTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private LandingPage $page;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'https://leads.example.org',
            'leadsync.alerts.mail_to' => ['ops@example.com'],
            'leadsync.alerts.slack_webhook_url' => null,
            'leadsync.alerts.notify_clients' => false,
            'leadsync.alerts.timezone' => 'UTC',
            'leadsync.breaker.enabled' => true,
            'leadsync.breaker.min_leads' => 5,
            'leadsync.breaker.window_minutes' => 60,
            'leadsync.breaker.expect_confirmation_minutes' => 15,
        ]);

        $this->client = Client::factory()->create(['name' => 'Coach Ravi']);
        $this->page = LandingPage::factory()->for($this->client)->create(['name' => 'Free Webinar']);
    }

    private function lead(array $attributes = []): Lead
    {
        return Lead::factory()->for($this->page)->create(['client_id' => $this->client->id, ...$attributes]);
    }

    private function acceptedSends(int $count = 5): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->lead(['status' => LeadStatus::Sent])->syncAttempts()
                ->create(['attempt_no' => 1, 'status_code' => 200, 'sent_at' => now()]);
        }
    }

    private function stuckLog(): WebhookLog
    {
        $log = WebhookLog::create([
            'source' => WebhookLog::SOURCE_LP, 'client_id' => $this->client->id, 'payload' => [], 'retries' => 3,
            'error' => 'SQLSTATE[23000]: Duplicate entry \'a@x.com\' for key (Connection: mysql, SQL: insert into leads values (Ravi, a@x.com))',
        ]);
        DB::table('webhook_logs')->where('id', $log->id)->update(['updated_at' => now()->subHour()]);

        return $log;
    }

    private function bothChannels(int $slackStatus = 200): void
    {
        config(['leadsync.alerts.slack_webhook_url' => 'https://hooks.slack.test/x']);
        Http::fake(['hooks.slack.test/*' => Http::response('', $slackStatus)]);
    }

    #[Test]
    public function a_broken_slack_does_not_repeat_the_unprocessed_webhook_email(): void
    {
        $this->bothChannels(500);
        $log = $this->stuckLog();

        $this->artisan('webhooks:retry');
        $this->artisan('webhooks:retry');

        $this->assertNotNull($log->fresh()->gave_up_at);
        $this->assertCount(1, app('mailer')->getSymfonyTransport()->messages());
        Http::assertSentCount(1);
    }

    #[Test]
    public function a_broken_email_does_not_stop_the_slack_alert(): void
    {
        $this->bothChannels();
        config(['mail.default' => 'broken', 'mail.mailers.broken' => ['transport' => 'nope']]);
        $log = $this->stuckLog();

        $this->artisan('webhooks:retry');

        Http::assertSentCount(1);
        $this->assertNotNull($log->fresh()->gave_up_at);
    }

    #[Test]
    public function sends_from_before_a_release_do_not_hold_the_client_again(): void
    {
        Notification::fake();
        $this->acceptedSends();
        $this->travel(16)->minutes();
        $this->artisan('leads:check-confirmations');
        $this->assertTrue($this->client->fresh()->hold_sends);

        $this->travel(5)->minutes();
        $this->client->fresh()->update(['hold_sends' => false]);
        $this->travel(1)->minutes();
        $this->artisan('leads:check-confirmations');

        $this->assertFalse($this->client->fresh()->hold_sends);

        // Sends made after the release still count.
        $this->acceptedSends();
        $this->travel(16)->minutes();
        $this->artisan('leads:check-confirmations');
        $this->assertTrue($this->client->fresh()->hold_sends);
    }

    #[Test]
    public function a_failed_hold_alert_is_sent_on_a_later_run_and_only_once(): void
    {
        config(['leadsync.alerts.mail_to' => [], 'leadsync.alerts.slack_webhook_url' => 'https://hooks.slack.test/x']);
        Http::fake(['*' => Http::sequence()->push('', 500)->push('', 200)->push('', 200)]);
        $this->acceptedSends();
        $this->travel(16)->minutes();

        $this->artisan('leads:check-confirmations');
        $this->artisan('leads:check-confirmations');
        $this->artisan('leads:check-confirmations');

        Http::assertSentCount(2);
    }

    public static function keepOrDelete(): array
    {
        return ['delete matched leads' => [true], 'keep matched leads' => [false]];
    }

    /** One lead, sent and then confirmed by EngageFlow, the way the app records it. */
    private function confirmation(): void
    {
        $lead = $this->lead(['status' => LeadStatus::Sent]);
        $lead->syncAttempts()->create(['attempt_no' => 1, 'status_code' => 200, 'sent_at' => now()]);
        $lead->markSynced(EngageflowLead::create(['client_id' => $this->client->id, 'engageflow_id' => 'ef-'.$lead->id, 'received_at' => now()]));
    }

    #[Test]
    #[DataProvider('keepOrDelete')]
    public function a_confirmation_after_the_first_send_prevents_a_hold(bool $delete): void
    {
        Notification::fake();
        config(['leadsync.delete_matched_leads' => $delete]);
        $this->acceptedSends();
        $this->travel(1)->minutes();
        $this->confirmation();
        $this->travel(16)->minutes();

        $this->artisan('leads:check-confirmations');

        $this->assertFalse($this->client->fresh()->hold_sends);
        Notification::assertNothingSent();
    }

    #[Test]
    #[DataProvider('keepOrDelete')]
    public function a_confirmation_before_the_first_send_does_not_delay_the_hold(bool $delete): void
    {
        Notification::fake();
        config(['leadsync.delete_matched_leads' => $delete]);
        $this->confirmation();
        $this->travel(1)->minutes();
        $this->acceptedSends();

        $this->travel(14)->minutes();
        $this->artisan('leads:check-confirmations');
        $this->assertFalse($this->client->fresh()->hold_sends);

        $this->travel(1)->minutes();
        $this->artisan('leads:check-confirmations');
        $this->assertTrue($this->client->fresh()->hold_sends);
    }

    #[Test]
    public function the_hold_message_states_what_was_checked(): void
    {
        $text = implode(' ', (new ClientAutoHeldNotification($this->client, 5, '22 Dec 10:00'))->lines());

        $this->assertStringContainsString('since the first of those sends (22 Dec 10:00)', $text);
    }

    #[Test]
    public function engageflow_is_not_called_quiet_for_unsent_leads_new_sends_or_held_clients(): void
    {
        Notification::fake();
        $this->lead(['created_at' => now()->subHours(3)]); // never sent to Pabbly
        $this->artisan('leads:health-check');
        Notification::assertNothingSent();

        $this->acceptedSends(1);
        $this->artisan('leads:health-check');
        Notification::assertNothingSent();

        $this->travel(30)->minutes();
        $this->client->update(['hold_sends' => true]);
        $this->artisan('leads:health-check');
        Notification::assertNothingSent();

        $this->client->update(['hold_sends' => false]);
        $this->acceptedSends(1);
        $this->travel(16)->minutes();
        $this->artisan('leads:health-check');
        Notification::assertSentOnDemandTimes(ClientHealthNotification::class, 1);
    }

    #[Test]
    public function engageflow_is_not_called_quiet_right_after_a_hold_is_released(): void
    {
        Notification::fake();
        $this->client->update(['hold_sends' => true]);
        $this->lead(['created_at' => now()->subHours(3)]);
        $this->acceptedSends(1); // sent before the hold
        $this->travel(30)->minutes();
        $this->client->update(['hold_sends' => false]);

        $this->artisan('leads:health-check');
        $this->travel(30)->minutes(); // still nothing sent since the release
        $this->artisan('leads:health-check');
        Notification::assertNothingSent();

        $this->acceptedSends(1);
        $this->travel(16)->minutes();
        $this->artisan('leads:health-check');
        Notification::assertSentOnDemandTimes(ClientHealthNotification::class, 1);
    }

    #[Test]
    public function page_names_cannot_become_links_and_initials_are_left_alone(): void
    {
        $this->page->update(['name' => 'evil.com/claim-prize']);
        $lead = $this->lead(['status' => LeadStatus::Invalid, 'name' => 'K.Raman Dr.Sharma A.R.Rahman EVIL.COM', 'email' => null, 'phone' => null]);

        $text = implode("\n", [
            ...(new LeadsFailedNotification($this->client, collect(), collect([$lead->load('landingPage')])))->lines(),
            ...(new PabblyWebhookBrokenNotification($this->client, 'evil.com/claim-prize', 'HTTP 404'))->lines(),
        ]);

        $this->assertStringNotContainsString('evil.com', $text);
        $this->assertStringContainsString('evil[.]com/claim-prize', $text);
        $this->assertStringContainsString('(landing page: evil[.]com/claim-prize)', $text);
        $this->assertStringContainsString('K.Raman Dr.Sharma A.R.Rahman EVIL[.]COM', $text);
    }

    #[Test]
    public function stuck_webhooks_are_not_given_up_when_no_configured_address_is_valid(): void
    {
        config(['leadsync.alerts.mail_to' => ['broken.example.com']]);
        $log = $this->stuckLog();

        $this->artisan('webhooks:retry')->expectsOutputToContain('No valid alert address');
        $this->assertNull($log->fresh()->gave_up_at);

        config(['leadsync.alerts.mail_to' => []]); // nobody configured: log and move on
        $this->artisan('webhooks:retry');
        $this->assertNotNull($log->fresh()->gave_up_at);
    }

    #[Test]
    public function the_quiet_page_warning_survives_a_setting_longer_than_log_retention(): void
    {
        Notification::fake();
        config(['leadsync.alerts.lp_silent_days' => 30, 'leadsync.keep_webhook_logs_days' => 10]);
        $log = WebhookLog::create(['source' => WebhookLog::SOURCE_LP, 'client_id' => $this->client->id, 'landing_page_id' => $this->page->id, 'payload' => []]);
        $log->forceFill(['created_at' => now()->subDays(9)->subHour()])->save();

        $this->artisan('leads:health-check');

        Notification::assertSentOnDemand(ClientHealthNotification::class, fn ($n) => str_contains($n->problems[0], 'for 9+ days'));
    }

    #[Test]
    public function text_from_public_forms_cannot_add_links_or_mentions(): void
    {
        $name = '[Reset](https://evil.test) ![p](https://evil.test/p.png) <!channel> www.evil.test evil.test';
        $lead = $this->lead(['status' => LeadStatus::Invalid, 'name' => $name, 'email' => null, 'phone' => null]);
        $notification = new LeadsFailedNotification($this->client, collect(), collect([$lead->load('landingPage')]));

        $mail = $notification->toMail(new AnonymousNotifiable);
        $html = (string) $mail->render();
        $slack = $notification->toSlackWebhook(new AnonymousNotifiable);

        $this->assertStringNotContainsString('href="https://evil', $html);
        $this->assertStringNotContainsString('src="https://evil', $html);
        $this->assertStringContainsString('[Reset]', $html);
        $this->assertStringNotContainsString('<!channel>', $slack);
        $this->assertStringContainsString('&lt;!channel&gt;', $slack);
        $this->assertStringNotContainsString('https://evil', $slack);
        $this->assertStringNotContainsString('www.evil', $slack);
    }

    #[Test]
    public function links_to_this_app_are_left_alone(): void
    {
        $notification = new class extends AlertNotification
        {
            public function subject(): string
            {
                return 'Links';
            }

            public function lines(): array
            {
                return ['Open https://leads.example.org/admin/leads now.'];
            }
        };

        $this->assertStringContainsString('https://leads.example.org/admin/leads', $notification->toSlackWebhook(new AnonymousNotifiable));
        $this->assertStringContainsString('https://leads.example.org/admin/leads', (string) $notification->toMail(new AnonymousNotifiable)->render());
    }

    #[Test]
    public function alerts_show_no_pabbly_url_path_or_email_from_error_text(): void
    {
        $error = 'cURL error 28: timed out for https://connect.pabbly.com/workflow/sendwebhookdata/SECRET123 (a@x.com)';
        $lines = [
            ...(new PabblyUnreachableNotification($this->client, $error))->lines(),
            ...(new PabblyWebhookBrokenNotification($this->client, null, $error))->lines(),
            ...(new WebhooksNotProcessedNotification(collect([$this->stuckLog()])))->lines(),
        ];
        $text = implode("\n", $lines);

        $this->assertStringContainsString('connect.pabbly.com', $text);
        $this->assertStringNotContainsString('SECRET123', $text);
        $this->assertStringNotContainsString('a@x.com', $text);
        $this->assertStringNotContainsString('insert into', $text);
    }

    #[Test]
    public function a_queued_alert_still_goes_out_after_the_lead_was_deleted(): void
    {
        Notification::fake();
        $lead = $this->lead();
        $url = 'https://connect.pabbly.com/workflow/SECRET123';
        $broken = serialize(new PabblyWebhookBroken($lead, new PabblyResult($url, [], 404)));
        $unreachable = serialize(new PabblyUnreachable($lead, new PabblyResult($url, [], error: "failed for {$url}")));
        $lead->delete();

        $this->assertStringNotContainsString('SECRET123', $broken.$unreachable);

        app(SendPabblyWebhookBrokenAlert::class)->handle(unserialize($broken));

        foreach (range(1, 3) as $i) {
            app(SendPabblyUnreachableAlert::class)->handle(unserialize($unreachable));
        }

        Notification::assertSentOnDemandTimes(PabblyWebhookBrokenNotification::class, 1);
        Notification::assertSentOnDemandTimes(PabblyUnreachableNotification::class, 1);
    }

    #[Test]
    public function the_latest_try_is_described_after_a_retry(): void
    {
        $lead = $this->lead(['status' => LeadStatus::Failed]);
        $lead->syncAttempts()->create(['attempt_no' => 3, 'status_code' => 404, 'error' => 'Pabbly rejected it (HTTP 404).', 'sent_at' => now()->subHour()]);
        $lead->syncAttempts()->create(['attempt_no' => 1, 'status_code' => 200, 'sent_at' => now()]);

        $text = implode("\n", (new LeadsFailedNotification($this->client, collect([$lead->load('syncAttempts')]), collect()))->lines());

        $this->assertStringContainsString('Pabbly accepted it (HTTP 200)', $text);
        $this->assertStringNotContainsString('404', $text);
    }

    #[Test]
    public function three_unreachable_sends_close_together_alert_across_a_window_boundary(): void
    {
        Notification::fake();
        $event = new PabblyUnreachable($this->lead(), new PabblyResult('https://connect.pabbly.com/x', [], error: 'timeout'));

        foreach ([0, 13, 3, 1] as $minutes) { // 0, 13, 16, 17
            $this->travel($minutes)->minutes();
            app(SendPabblyUnreachableAlert::class)->handle($event);
        }

        Notification::assertSentOnDemandTimes(PabblyUnreachableNotification::class, 1);
    }

    #[Test]
    public function one_bad_address_does_not_block_the_others(): void
    {
        config(['leadsync.alerts.mail_to' => ['ops@example.com', 'broken.example.com']]);

        $this->assertSame(['ops@example.com'], app(AlertRecipients::class)->team()->routes['mail']);
    }

    #[Test]
    public function every_clients_and_pages_secrets_are_checked(): void
    {
        $other = Client::factory()->create(['name' => 'Second Coach']);
        DB::table('clients')->where('id', $other->id)->update(['pabbly_webhook_url' => 'garbage']);
        DB::table('landing_pages')->where('id', $this->page->id)->update(['pabbly_webhook_url' => 'garbage']);

        $this->assertFalse(app(SystemHealth::class)->secretsReadable());
        $this->assertSame(['client "Second Coach"', 'landing page "Free Webinar" (Coach Ravi)'], app(SystemHealth::class)->unreadableSecrets());
        $this->artisan('leadsync:check')->expectsOutputToContain('Second Coach')->assertFailed();
    }

    #[Test]
    public function the_setup_check_reports_missing_tables(): void
    {
        Schema::disableForeignKeyConstraints();
        Schema::drop('users');

        $this->artisan('leadsync:check')->expectsOutputToContain('Run migrations')->assertFailed();
    }

    #[Test]
    public function the_setup_check_fails_on_placeholders_bad_addresses_and_no_sender(): void
    {
        config([
            'app.url' => 'https://<leads.your-domain.com>',
            'leadsync.alerts.mail_to' => ['<you@your-domain.com>'],
            'mail.from.address' => '',
        ]);

        $this->assertSame(1, Artisan::call('leadsync:check'));
        $output = Artisan::output();

        $this->assertMatchesRegularExpression('/FAIL\s*\|\s*No placeholder values\s*\|[^\n]*APP_URL, LEADSYNC_ALERT_EMAILS/', $output);
        $this->assertMatchesRegularExpression('/FAIL\s*\|\s*Alert email addresses are valid/', $output);
        $this->assertMatchesRegularExpression('/FAIL\s*\|\s*Mail sender set/', $output);

        config([
            'app.url' => 'https://leads.example.org',
            'leadsync.alerts.mail_to' => ['ops@example.org'],
            'mail.from.address' => 'alerts@example.org',
        ]);

        Artisan::call('leadsync:check');
        $output = Artisan::output();

        foreach (['No placeholder values', 'Alert email addresses are valid', 'Mail sender set', 'Alert timezone is valid', 'Daily alert time is valid'] as $row) {
            $this->assertMatchesRegularExpression("/OK\s*\|\s*{$row}/", $output);
        }
    }

    #[Test]
    public function the_setup_check_fails_on_a_bad_alert_timezone_or_daily_time(): void
    {
        config(['leadsync.alerts.timezone' => 'Asia/Kolkatta', 'leadsync.alerts.daily_check_at' => '9am']);

        $this->assertSame(1, Artisan::call('leadsync:check'));
        $output = Artisan::output();

        $this->assertMatchesRegularExpression('/FAIL\s*\|\s*Alert timezone is valid/', $output);
        $this->assertMatchesRegularExpression('/FAIL\s*\|\s*Daily alert time is valid/', $output);
    }

    #[Test]
    public function a_switched_off_page_needs_no_pabbly_url(): void
    {
        User::factory()->create();
        $this->client->update(['pabbly_webhook_url' => null]);
        $this->page->update(['pabbly_webhook_url' => 'https://connect.pabbly.com/x']);
        LandingPage::factory()->for($this->client)->create(['pabbly_webhook_url' => null, 'is_active' => false]);

        $this->artisan('leadsync:check')->doesntExpectOutputToContain('Add the Pabbly webhook URL');
    }

    #[Test]
    public function a_bad_daily_check_time_or_timezone_does_not_stop_the_scheduler(): void
    {
        config([
            'leadsync.alerts.daily_check' => true,
            'leadsync.alerts.daily_check_at' => '9am',
            'leadsync.alerts.timezone' => 'India/Nowhere',
        ]);

        require base_path('routes/console.php');

        $schedule = app(Schedule::class);
        $event = collect($schedule->events())->last(fn ($e) => str_contains($e->command ?? '', 'leadsync:test-alert'));

        $this->assertSame('0 9 * * *', $event->expression);
        $this->assertSame(config('app.timezone'), $event->timezone);
        $schedule->dueEvents(app()); // would throw on a bad timezone
    }

    #[Test]
    public function a_lead_retried_while_its_alert_is_sending_is_alerted_again(): void
    {
        config(['leadsync.alerts.mail_to' => [], 'leadsync.alerts.slack_webhook_url' => 'https://hooks.slack.test/x']);
        $lead = $this->lead(['status' => LeadStatus::Failed]);
        Http::fake(function () use ($lead) {
            $lead->update(['status' => LeadStatus::Pending]);

            return Http::response('');
        });

        $this->artisan('leads:notify-failures');

        $this->assertNull($lead->fresh()->notified_at);
    }
}
