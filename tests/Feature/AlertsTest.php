<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Events\PabblyWebhookBroken;
use App\Jobs\SendLeadToPabbly;
use App\Listeners\SendPabblyWebhookBrokenAlert;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\WebhookLog;
use App\Notifications\Channels\SlackWebhookChannel;
use App\Notifications\ClientHealthNotification;
use App\Notifications\LeadsFailedNotification;
use App\Notifications\PabblyWebhookBrokenNotification;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AlertsTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private LandingPage $page;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'leadsync.alerts.mail_to' => ['ops@example.com'],
            'leadsync.alerts.slack_webhook_url' => null,
            'leadsync.alerts.notify_clients' => false,
            'leadsync.alerts.timezone' => 'UTC',
        ]);

        $this->client = Client::factory()->create(['name' => 'Coach Ravi', 'notify_to' => 'ravi@coach.example']);
        $this->page = LandingPage::factory()->for($this->client)->create(['name' => 'Free Webinar']);
    }

    private function failedLead(array $attributes = [], ?int $pabblyStatus = 200): Lead
    {
        $lead = Lead::factory()->for($this->page)->create([
            'client_id' => $this->client->id, 'status' => LeadStatus::Failed, 'attempt_count' => 3, 'next_check_at' => null, ...$attributes,
        ]);

        $lead->syncAttempts()->create([
            'attempt_no' => 3,
            'status_code' => $pabblyStatus,
            'error' => $pabblyStatus === 200 ? null : "Pabbly rejected it (HTTP {$pabblyStatus}).",
            'sent_at' => now(),
        ]);

        return $lead;
    }

    // --- leads:notify-failures ---------------------------------------------

    #[Test]
    public function it_sends_one_summary_per_client_to_the_team_and_marks_leads_reported(): void
    {
        Notification::fake();
        $a = $this->failedLead(['email' => 'a@x.com']);
        $b = $this->failedLead(['email' => 'b@x.com']);
        $otherClientLead = Lead::factory()->create(['status' => LeadStatus::Failed]);

        $this->artisan('leads:notify-failures')->expectsOutputToContain('Reported 3 of 3')->assertSuccessful();

        Notification::assertSentOnDemandTimes(LeadsFailedNotification::class, 2);
        Notification::assertSentOnDemand(LeadsFailedNotification::class, function ($n, $channels, $notifiable) {
            return $n->client->is($this->client)
                && $n->failed->count() === 2
                && $channels === ['mail']
                && $notifiable->routes['mail'] === ['ops@example.com'];
        });

        $this->assertNotNull($a->fresh()->notified_at);
        $this->assertNotNull($otherClientLead->fresh()->notified_at);
    }

    #[Test]
    public function reported_leads_are_not_reported_again(): void
    {
        Notification::fake();
        $this->failedLead();

        $this->artisan('leads:notify-failures');
        $this->artisan('leads:notify-failures')->expectsOutputToContain('Nothing to report');

        Notification::assertSentOnDemandTimes(LeadsFailedNotification::class, 1);
    }

    #[Test]
    public function only_failed_and_invalid_leads_are_reported(): void
    {
        Notification::fake();
        Lead::factory()->for($this->page)->create(['client_id' => $this->client->id, 'status' => LeadStatus::Sent]);
        Lead::factory()->for($this->page)->create(['client_id' => $this->client->id, 'status' => LeadStatus::Synced]);
        Lead::factory()->for($this->page)->create(['client_id' => $this->client->id, 'status' => LeadStatus::Invalid, 'email' => null, 'phone' => null]);

        $this->artisan('leads:notify-failures');

        Notification::assertSentOnDemand(LeadsFailedNotification::class,
            fn ($n) => $n->failed->isEmpty() && $n->invalid->count() === 1);
    }

    #[Test]
    public function without_any_recipient_nothing_is_marked_reported(): void
    {
        Notification::fake();
        config(['leadsync.alerts.mail_to' => []]);
        $lead = $this->failedLead();

        $this->artisan('leads:notify-failures')->expectsOutputToContain('No team alert recipients are set');

        Notification::assertNothingSent();
        $this->assertNull($lead->fresh()->notified_at);
    }

    #[Test]
    public function clients_get_their_own_copy_when_turned_on(): void
    {
        Notification::fake();
        config(['leadsync.alerts.notify_clients' => true]);
        $this->failedLead();

        $this->artisan('leads:notify-failures');

        Notification::assertSentOnDemand(LeadsFailedNotification::class,
            fn ($n, $c, $notifiable) => $n->forClient && $notifiable->routes['mail'] === 'ravi@coach.example');
        Notification::assertSentOnDemand(LeadsFailedNotification::class,
            fn ($n, $c, $notifiable) => ! $n->forClient && $notifiable->routes['mail'] === ['ops@example.com']);
    }

    #[Test]
    public function slack_is_used_when_configured(): void
    {
        Notification::fake();
        config(['leadsync.alerts.mail_to' => [], 'leadsync.alerts.slack_webhook_url' => 'https://hooks.slack.com/services/T/B/X']);
        $this->failedLead();

        $this->artisan('leads:notify-failures');

        Notification::assertSentOnDemand(LeadsFailedNotification::class,
            fn ($n, $channels) => $channels === [SlackWebhookChannel::class]);
    }

    #[Test]
    public function a_send_error_leaves_the_leads_for_the_next_run(): void
    {
        config(['leadsync.alerts.mail_to' => [], 'leadsync.alerts.slack_webhook_url' => 'https://hooks.slack.com/services/T/B/X']);
        Http::fake(['hooks.slack.com/*' => Http::response('invalid_token', 403)]);
        $lead = $this->failedLead();

        $this->artisan('leads:notify-failures')->expectsOutputToContain('Could not send the alert for Coach Ravi');

        $this->assertNull($lead->fresh()->notified_at);
    }

    #[Test]
    public function the_slack_channel_posts_the_text(): void
    {
        config(['leadsync.alerts.mail_to' => [], 'leadsync.alerts.slack_webhook_url' => 'https://hooks.slack.com/services/T/B/X']);
        Http::fake(['hooks.slack.com/*' => Http::response('ok', 200)]);
        $this->failedLead(['email' => 'a@x.com']);

        $this->artisan('leads:notify-failures');

        Http::assertSent(fn (Request $r) => $r->url() === 'https://hooks.slack.com/services/T/B/X'
            && str_starts_with($r['text'], '*Coach Ravi: 1 failed lead(s)*')
            && str_contains($r['text'], 'a@x.com'));
    }

    // --- Message content ----------------------------------------------------

    #[Test]
    public function the_team_message_says_where_to_look(): void
    {
        $accepted = new LeadsFailedNotification($this->client, collect([$this->failedLead()->load('landingPage', 'syncAttempts')]), collect());
        $rejected = new LeadsFailedNotification($this->client, collect([$this->failedLead(['email' => 'r@x.com'], 404)->load('landingPage', 'syncAttempts')]), collect(), engageflowSilent: true);

        $acceptedText = implode("\n", $accepted->lines());
        $rejectedText = implode("\n", $rejected->lines());

        $this->assertStringContainsString('1 lead(s) did not reach EngageFlow after 3 tries (Free Webinar – 1)', $acceptedText);
        $this->assertStringContainsString('Pabbly accepted every send', $acceptedText);
        $this->assertStringContainsString('Pabbly did not accept these sends', $rejectedText);
        $this->assertStringContainsString('Pabbly rejected it (HTTP 404)', $rejectedText);
        $this->assertStringContainsString('no EngageFlow webhook has arrived', $rejectedText);
        $this->assertSame('Coach Ravi: 1 failed lead(s)', $accepted->subject());
    }

    #[Test]
    public function the_client_message_leaves_internals_out(): void
    {
        $lead = $this->failedLead(['email' => 'a@x.com'], 404)->load('landingPage', 'syncAttempts');

        $text = implode("\n", (new LeadsFailedNotification($this->client, collect([$lead]), collect(), true, forClient: true))->lines());

        $this->assertStringContainsString('a@x.com', $text);
        $this->assertStringNotContainsString('Pabbly', $text);
        $this->assertStringNotContainsString('EngageFlow webhook', $text);
    }

    #[Test]
    public function long_lists_are_cut_short(): void
    {
        config(['leadsync.alerts.max_leads_listed' => 2]);
        $leads = collect(range(1, 5))->map(fn ($i) => $this->failedLead(['email' => "l{$i}@x.com"])->load('landingPage', 'syncAttempts'));

        $lines = (new LeadsFailedNotification($this->client, $leads, collect()))->lines();

        $this->assertSame(2, collect($lines)->filter(fn ($l) => str_starts_with($l, '• '))->count());
        $this->assertContains('…and 3 more.', $lines);
    }

    #[Test]
    public function the_email_renders(): void
    {
        $lead = $this->failedLead()->load('landingPage', 'syncAttempts');
        $mail = (new LeadsFailedNotification($this->client, collect([$lead]), collect()))->toMail(new AnonymousNotifiable);

        $this->assertSame('[Lead Sync] Coach Ravi: 1 failed lead(s)', $mail->subject);
        $this->assertStringContainsString('Free Webinar', (string) $mail->render());
    }

    // --- Instant broken-Pabbly alert ----------------------------------------

    #[Test]
    public function a_broken_pabbly_webhook_alerts_the_team_once_per_hour(): void
    {
        Notification::fake();
        Http::fake(['*' => Http::response('Not found', 404)]);
        $leads = Lead::factory()->count(3)->for($this->page)->create(['client_id' => $this->client->id]);

        foreach ($leads as $lead) {
            dispatch_sync(new SendLeadToPabbly($lead->id));
        }

        Notification::assertSentOnDemandTimes(PabblyWebhookBrokenNotification::class, 1);
        Notification::assertSentOnDemand(PabblyWebhookBrokenNotification::class,
            fn ($n) => $n->client->is($this->client) && $n->problem === 'Pabbly rejected it (HTTP 404).' && $n->landingPageName === 'Free Webinar');

        $this->travel(61)->minutes();
        dispatch_sync(new SendLeadToPabbly(Lead::factory()->for($this->page)->create(['client_id' => $this->client->id])->id));

        Notification::assertSentOnDemandTimes(PabblyWebhookBrokenNotification::class, 2);
    }

    #[Test]
    public function the_broken_alert_is_queued(): void
    {
        $this->assertContains(ShouldQueue::class, class_implements(SendPabblyWebhookBrokenAlert::class));
        $this->assertTrue(Event::hasListeners(PabblyWebhookBroken::class));
    }

    // --- leads:health-check -------------------------------------------------

    #[Test]
    public function it_warns_when_engageflow_goes_quiet_while_leads_come_in(): void
    {
        Notification::fake();
        Lead::factory()->for($this->page)->create(['client_id' => $this->client->id, 'created_at' => now()->subMinutes(30)])
            ->syncAttempts()->create(['attempt_no' => 1, 'status_code' => 200, 'sent_at' => now()->subMinutes(30)]);

        $this->artisan('leads:health-check');
        $this->artisan('leads:health-check'); // same day: not again

        Notification::assertSentOnDemandTimes(ClientHealthNotification::class, 1);
        Notification::assertSentOnDemand(ClientHealthNotification::class,
            fn ($n) => str_contains($n->problems[0], 'no EngageFlow webhook arrived'));
    }

    #[Test]
    public function no_warning_when_engageflow_is_talking_or_no_leads_came_in(): void
    {
        Notification::fake();
        $quietClient = Client::factory()->create(); // no leads at all
        Lead::factory()->for($this->page)->create(['client_id' => $this->client->id]);
        WebhookLog::create(['source' => WebhookLog::SOURCE_ENGAGEFLOW, 'client_id' => $this->client->id, 'payload' => []]);

        $this->artisan('leads:health-check');

        Notification::assertNothingSent();
        $this->assertNotNull($quietClient);
    }

    #[Test]
    public function it_warns_about_a_landing_page_that_stopped_getting_leads(): void
    {
        Notification::fake();
        $log = WebhookLog::create(['source' => WebhookLog::SOURCE_LP, 'client_id' => $this->client->id, 'landing_page_id' => $this->page->id, 'payload' => []]);
        $log->forceFill(['created_at' => now()->subDays(8)])->save();
        LandingPage::factory()->for($this->client)->create(['name' => 'Brand new page']); // never had leads: no warning

        $this->artisan('leads:health-check');

        Notification::assertSentOnDemand(ClientHealthNotification::class,
            fn ($n) => count($n->problems) === 1 && str_contains($n->problems[0], 'Landing page "Free Webinar" has had no leads for 7+ days'));
    }

    #[Test]
    public function the_alert_commands_are_scheduled(): void
    {
        $events = collect(app(Schedule::class)->events());

        $find = fn (string $cmd) => $events->first(fn ($e) => str_contains($e->command ?? '', $cmd));

        $this->assertSame('*/15 * * * *', $find('leads:notify-failures')->expression);
        $this->assertSame('0 * * * *', $find('leads:health-check')->expression);
    }
}
