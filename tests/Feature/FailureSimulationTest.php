<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Models\EngageflowLead;
use App\Models\Lead;
use App\Notifications\ClientHealthNotification;
use App\Notifications\LeadsFailedNotification;
use App\Notifications\PabblyWebhookBrokenNotification;
use App\Services\LeadRetrier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\LeadSyncScenario;
use Tests\TestCase;

/**
 * Things going wrong between us, Pabbly and EngageFlow (plan, Phase 7):
 * workflow off, wrong URL, Pabbly down or slow, EngageFlow's webhook off,
 * our own scheduler down, and messy landing page webhooks.
 */
class FailureSimulationTest extends TestCase
{
    use LeadSyncScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startScenario();
    }

    private function attemptMinutes(Lead $lead): array
    {
        return $lead->syncAttempts()->orderBy('attempt_no')->get()->map(fn ($a) => $a->sent_at->format('H:i'))->all();
    }

    // --- Pabbly --------------------------------------------------------------

    #[Test]
    public function pabbly_workflow_switched_off_means_3_tries_then_one_failure_alert(): void
    {
        [$client, $page] = $this->client('Coach Ravi');
        $this->pabbly->workflowOn = false; // Pabbly still answers 200

        $this->submit($page, ['name' => 'Priya', 'email' => 'priya@example.com']);
        $lead = Lead::sole();

        $this->wait(54); // 10:54
        $this->assertSame(['10:05', '10:10', '10:25'], $this->attemptMinutes($lead));
        $this->assertSame(LeadStatus::Sent, $lead->fresh()->status);

        $this->wait(1); // 10:55: 30 minutes after try 3
        $this->assertSame(LeadStatus::Failed, $lead->fresh()->status);
        Notification::assertNothingSent(); // alerts go out on the quarter hour

        $this->wait(5); // 11:00
        Notification::assertSentOnDemandTimes(LeadsFailedNotification::class, 1);
        Notification::assertSentOnDemand(LeadsFailedNotification::class, fn ($n, $channels, $notifiable) => $n->client->is($client)
            && $n->failed->pluck('id')->all() === [$lead->id]
            && $notifiable->routes['mail'] === ['ops@example.com']);
        Notification::assertSentOnDemandTimes(PabblyWebhookBrokenNotification::class, 0);

        $this->wait(60);
        Notification::assertSentOnDemandTimes(LeadsFailedNotification::class, 1); // never twice
        $this->assertCount(3, $this->pabbly->received);
    }

    #[Test]
    public function a_wrong_pabbly_url_alerts_at_once_and_retry_works_after_the_fix(): void
    {
        [$client, $page] = $this->client('Coach Ravi');
        $this->pabbly->answer = 404;

        foreach (['a', 'b', 'c'] as $name) {
            $this->submit($page, ['email' => "{$name}@example.com"]);
        }

        $this->wait(5); // 10:05: all three tried, Pabbly says 404
        Notification::assertSentOnDemandTimes(PabblyWebhookBrokenNotification::class, 1);
        Notification::assertSentOnDemand(PabblyWebhookBrokenNotification::class, fn ($n) => $n->problem === 'Pabbly rejected it (HTTP 404).');

        $this->wait(55); // 11:00
        Notification::assertSentOnDemandTimes(PabblyWebhookBrokenNotification::class, 1); // once an hour, not per lead
        $this->assertSame(3, Lead::where('status', LeadStatus::Failed)->count());
        Notification::assertSentOnDemand(LeadsFailedNotification::class, fn ($n) => $n->failed->count() === 3);

        // Someone fixes the workflow URL, then presses "Retry" on the failed leads.
        $this->pabbly->answer = 200;
        Lead::all()->each(fn (Lead $lead) => app(LeadRetrier::class)->retry($lead));
        $this->wait(2);

        $this->assertSame(3, Lead::where('status', LeadStatus::Synced)->count());
        $this->assertSame([1], Lead::all()->pluck('attempt_count')->unique()->values()->all(), 'retry gave fresh tries');
    }

    #[Test]
    public function no_pabbly_url_at_all_is_reported_as_broken(): void
    {
        [$client, $page] = $this->client('Coach Ravi');
        $client->update(['pabbly_webhook_url' => null]);

        $this->submit($page, ['email' => 'x@example.com']);
        $this->wait(5);

        $this->assertSame([], $this->pabbly->received);
        Notification::assertSentOnDemand(PabblyWebhookBrokenNotification::class,
            fn ($n) => str_contains($n->problem, 'No Pabbly webhook URL'));
        $this->assertSame(0, Lead::sole()->attempt_count, 'the lead waits for an address');
    }

    #[Test]
    public function pabbly_errors_and_timeouts_use_a_try_but_the_next_try_can_still_win(): void
    {
        [, $page] = $this->client('Coach Ravi');
        $this->pabbly->nextAnswers = [500, 'timeout']; // then 200

        $this->submit($page, ['email' => 'ravi@example.com']);
        $lead = Lead::sole();
        $this->wait(26); // tries at 10:05, 10:10, 10:25; EngageFlow at 10:26

        $this->assertSame(LeadStatus::Synced, $lead->fresh()->status);
        $this->assertSame([
            'Pabbly rejected it (HTTP 500).',
            'Could not reach Pabbly: cURL error 28: Operation timed out',
            null,
        ], $lead->syncAttempts()->orderBy('attempt_no')->pluck('error')->all());
        Notification::assertSentOnDemandTimes(PabblyWebhookBrokenNotification::class, 0);
        Notification::assertNothingSent(); // a server error or rate limit is not a "broken URL"
    }

    #[Test]
    public function pabbly_rate_limiting_is_retried_not_reported_as_broken(): void
    {
        [, $page] = $this->client('Coach Ravi');
        $this->pabbly->nextAnswers = [429];

        $this->submit($page, ['email' => 'ravi@example.com']);
        $this->wait(11);

        $this->assertSame(LeadStatus::Synced, Lead::sole()->status);
        Notification::assertNothingSent();
    }

    #[Test]
    public function a_slow_delay_step_causes_one_extra_send_but_the_lead_still_syncs(): void
    {
        [$client, $page] = $this->client('Coach Ravi');
        $this->pabbly->delayMinutes = 8; // longer than our 5-minute wait after try 1

        $this->submit($page, ['email' => 'slow@example.com']);
        $lead = Lead::sole();

        $this->wait(13); // try 1 at 10:05, try 2 at 10:10, EngageFlow for try 1 at 10:13
        $this->assertSame(LeadStatus::Synced, $lead->fresh()->status);
        $this->assertSame('ef_1', $lead->fresh()->engageflow_id);

        $this->wait(10); // EngageFlow's webhook for try 2 still comes, at 10:18
        $this->assertCount(2, $this->pabbly->received);
        $this->assertSame(2, EngageflowLead::where('client_id', $client->id)->count(),
            'EngageFlow got the person twice: Pabbly should "find before create"');
        $this->assertSame([LeadStatus::Synced, 'ef_1'], [$lead->fresh()->status, $lead->fresh()->engageflow_id]);
        Notification::assertNothingSent();
    }

    #[Test]
    public function engageflow_confirming_after_the_last_try_still_marks_the_lead_synced(): void
    {
        [, $page] = $this->client('Coach Ravi');
        $this->pabbly->delayMinutes = 60; // EngageFlow is very slow today

        $this->submit($page, ['email' => 'late@example.com']);
        $lead = Lead::sole();

        $this->wait(60); // failed at 10:55, alert at 11:00
        $this->assertSame(LeadStatus::Failed, $lead->fresh()->status);
        Notification::assertSentOnDemandTimes(LeadsFailedNotification::class, 1);

        $this->wait(5); // 11:05: EngageFlow's webhook for try 1 finally arrives
        $this->assertSame(LeadStatus::Synced, $lead->fresh()->status);
        $this->assertCount(3, $this->pabbly->received);
    }

    // --- EngageFlow ----------------------------------------------------------

    #[Test]
    public function engageflow_webhook_switched_off_fails_leads_and_the_health_check_says_why(): void
    {
        [$client, $page] = $this->client('Coach Ravi');
        $this->pabbly->engageflowWebhookOn = false;

        $this->submit($page, ['email' => 'one@example.com']);
        $this->submit($page, ['email' => 'two@example.com']);
        $this->wait(60); // 11:00: failure alert + hourly health check

        $this->assertSame(2, Lead::where('status', LeadStatus::Failed)->count());
        $this->assertCount(6, $this->pabbly->received, 'Pabbly accepted every try');
        Notification::assertSentOnDemand(LeadsFailedNotification::class, fn ($n) => $n->failed->count() === 2 && $n->engageflowSilent);
        Notification::assertSentOnDemand(ClientHealthNotification::class,
            fn ($n) => $n->client->is($client) && str_contains($n->problems[0], 'no EngageFlow webhook arrived'));

        // The webhook is switched back on and the failed leads are retried.
        $this->pabbly->engageflowWebhookOn = true;
        Lead::all()->each(fn (Lead $lead) => app(LeadRetrier::class)->retry($lead));
        $this->wait(2);

        $this->assertSame(2, Lead::where('status', LeadStatus::Synced)->count());
    }

    #[Test]
    public function a_changed_engageflow_secret_is_rejected_and_shows_up_as_failures(): void
    {
        [$client, $page] = $this->client('Coach Ravi');
        $this->secretEngageflowSends = 'old-secret'; // secret changed here but not in EngageFlow

        $this->submit($page, ['email' => 'x@example.com']);
        $this->wait(60);

        $this->assertSame(LeadStatus::Failed, Lead::sole()->status);
        $this->assertSame(0, EngageflowLead::count(), 'every EngageFlow webhook got a 401');
        Notification::assertSentOnDemand(ClientHealthNotification::class, fn ($n) => $n->client->is($client));
    }

    // --- Our side ------------------------------------------------------------

    #[Test]
    public function after_the_scheduler_was_down_each_lead_gets_one_try_not_a_burst(): void
    {
        [, $page] = $this->client('Coach Ravi');
        foreach (range(1, 5) as $i) {
            $this->submit($page, ['email' => "p{$i}@example.com"]);
        }

        $this->travel(3)->hours(); // cron stopped; nothing ran

        $this->wait(1);
        $this->assertCount(5, $this->pabbly->received);
        $this->assertSame([1], Lead::pluck('attempt_count')->unique()->values()->all());

        $this->wait(1);
        $this->assertSame(5, Lead::where('status', LeadStatus::Synced)->count());
    }

    #[Test]
    public function a_landing_page_that_sends_its_webhook_twice_makes_one_lead(): void
    {
        [, $page] = $this->client('Coach Ravi');
        $form = ['name' => 'Ravi', 'email' => 'ravi@example.com'];

        $this->submit($page, $form);
        $this->submit($page, $form); // the form tool retried

        $lead = Lead::sole();
        $this->assertCount(1, $lead->sources);
        $this->wait(10);
        $this->assertCount(1, $this->pabbly->received);
    }

    #[Test]
    public function a_form_without_email_or_phone_is_never_sent_and_is_reported(): void
    {
        [, $page] = $this->client('Coach Ravi');

        $this->submit($page, ['name' => 'No Contact', 'email' => 'not-an-email', 'phone' => '12']);
        $this->wait(15); // 10:15 alert run

        $this->assertSame(LeadStatus::Invalid, Lead::sole()->status);
        $this->assertSame([], $this->pabbly->received);
        Notification::assertSentOnDemand(LeadsFailedNotification::class, fn ($n) => $n->invalid->count() === 1 && $n->failed->isEmpty());
    }
}
