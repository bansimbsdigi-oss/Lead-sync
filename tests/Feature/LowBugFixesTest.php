<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Events\PabblyUnreachable;
use App\Jobs\SendLeadToPabbly;
use App\Listeners\SendPabblyUnreachableAlert;
use App\Models\Client;
use App\Models\EngageflowLead;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Notifications\PabblyUnreachableNotification;
use App\Services\LeadMatcher;
use App\Services\LeadNormalizer;
use App\Services\PabblyResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Regression tests for the low bugs in BUGS.md. */
class LowBugFixesTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private LandingPage $page;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        config(['leadsync.grace_minutes' => 5, 'leadsync.wait_minutes' => [5, 15, 30], 'leadsync.max_attempts' => 3,
            'leadsync.default_country_code' => '91', 'leadsync.local_phone_length' => 10]);

        $this->client = Client::factory()->create(['name' => 'Coach Ravi', 'pabbly_webhook_url' => 'https://connect.pabbly.com/workflow/sendwebhookdata/a']);
        $this->page = LandingPage::factory()->for($this->client)->create();
    }

    // --- 17: "+91 0..." phones ---

    public static function sameNumbers(): array
    {
        return [
            'plain' => ['9876543210'],
            'trunk 0' => ['09876543210'],
            'with +91' => ['+91 98765 43210'],
            '+91 and trunk 0' => ['+91 09876543210'],
            '0 before 91' => ['0919876543210'],
            '0091' => ['0091 9876543210'],
        ];
    }

    #[Test]
    #[DataProvider('sameNumbers')]
    public function every_way_of_writing_the_number_gives_the_same_phone(string $typed): void
    {
        $this->assertSame('919876543210', app(LeadNormalizer::class)->phone($typed));
    }

    // --- 18: a repeat sign-up's new email or phone was lost ---

    #[Test]
    public function a_repeat_sign_up_keeps_its_new_phone_and_is_matched_by_it(): void
    {
        $this->postJson('/api/webhooks/lp/'.$this->page->lp_key, ['email' => 'ravi@example.com', 'phone' => '9876543210'])->assertOk();
        $this->postJson('/api/webhooks/lp/'.$this->page->lp_key, ['email' => 'ravi@example.com', 'phone' => '9123456780'])->assertOk();

        $lead = Lead::sole();
        $this->assertSame('919123456780', $lead->phone); // the newest one is sent; both are kept
        $this->assertEqualsCanonicalizing(['919876543210', '919123456780'], $lead->sources()->pluck('phone')->all());

        // EngageFlow knows the person only by the new phone: still matched.
        $efLead = EngageflowLead::create(['client_id' => $this->client->id, 'engageflow_id' => 'ef-9', 'phone' => '919123456780', 'received_at' => now()]);
        $this->assertTrue(app(LeadMatcher::class)->findInEngageflow($lead)?->is($efLead));
        $this->assertTrue(app(LeadMatcher::class)->findOpenLead($efLead)?->is($lead));

        // A third sign-up with only the new phone joins the same lead.
        $this->postJson('/api/webhooks/lp/'.$this->page->lp_key, ['phone' => '9123456780'])->assertOk();
        $this->assertSame(1, Lead::count());
    }

    // --- 19: missing indexes ---

    #[Test]
    public function the_dashboard_columns_are_indexed(): void
    {
        $indexed = fn (string $table) => collect(Schema::getIndexes($table))->pluck('columns')->map(fn ($c) => implode(',', $c))->all();

        $this->assertContains('created_at', $indexed('leads'));
        $this->assertContains('synced_at', $indexed('leads'));
        $this->assertContains('client_id,source,created_at', $indexed('webhook_logs'));
    }

    // --- 22: no early warning when Pabbly can't be reached ---

    #[Test]
    public function a_send_that_never_reached_pabbly_raises_the_unreachable_event(): void
    {
        Event::fake([PabblyUnreachable::class]);
        Http::fake(fn () => throw new ConnectionException('cURL error 6: Could not resolve host'));
        $lead = Lead::factory()->for($this->page)->create(['client_id' => $this->client->id, 'status' => LeadStatus::Pending]);

        dispatch_sync(new SendLeadToPabbly($lead->id, 0));

        Event::assertDispatched(PabblyUnreachable::class, fn ($e) => str_contains((string) $e->result->error, 'Could not resolve host'));
    }

    #[Test]
    public function the_team_is_told_once_per_hour_when_pabbly_keeps_being_unreachable(): void
    {
        Notification::fake();
        config(['leadsync.alerts.mail_to' => ['ops@example.com'], 'leadsync.alerts.slack_webhook_url' => null]);
        $lead = Lead::factory()->for($this->page)->create(['client_id' => $this->client->id]);
        $event = new PabblyUnreachable($lead, new PabblyResult('https://connect.pabbly.com/x', [], error: 'cURL error 60: SSL certificate problem'));
        $listener = app(SendPabblyUnreachableAlert::class);

        $listener->handle($event);
        $listener->handle($event);
        Notification::assertNothingSent(); // two could be a blip

        $listener->handle($event);
        $listener->handle($event);
        Notification::assertSentOnDemandTimes(PabblyUnreachableNotification::class, 1);

        $this->travel(61)->minutes();
        foreach (range(1, 3) as $i) {
            $listener->handle($event);
        }
        Notification::assertSentOnDemandTimes(PabblyUnreachableNotification::class, 2);
    }

    // --- 23: one error stopped the whole reconcile run ---

    #[Test]
    public function one_failing_lead_does_not_stop_the_reconcile_run(): void
    {
        Http::fake();
        $leads = Lead::factory()->count(2)->for($this->page)->create([
            'client_id' => $this->client->id, 'status' => LeadStatus::Pending, 'next_check_at' => now()->subMinute(),
        ]);

        // The first lead's matcher lookup blows up.
        $this->app->bind(LeadMatcher::class, fn () => new class extends LeadMatcher
        {
            public static ?int $brokenId = null;

            public function findInEngageflow(Lead $lead): ?EngageflowLead
            {
                if ($lead->id === self::$brokenId) {
                    throw new \RuntimeException('database hiccup');
                }

                return parent::findInEngageflow($lead);
            }
        });
        app(LeadMatcher::class)::$brokenId = $leads[0]->id;

        $this->artisan('leads:reconcile')->expectsOutputToContain('Errors: 1')->assertSuccessful();

        $this->assertSame(1, $leads[1]->fresh()->attempt_count); // the second lead was still sent
    }

    // --- 24: a repeat sign-up confirmed a lead outside its lock ---

    #[Test]
    public function a_repeat_sign_up_does_not_confirm_a_lead_that_a_send_is_working_on(): void
    {
        $lead = Lead::factory()->for($this->page)->create([
            'client_id' => $this->client->id, 'email' => 'ravi@example.com', 'status' => LeadStatus::Sent, 'next_check_at' => now()->addMinutes(5),
        ]);
        EngageflowLead::create(['client_id' => $this->client->id, 'engageflow_id' => 'ef-1', 'email' => 'ravi@example.com', 'received_at' => now()]);
        $lock = Cache::lock("lead:{$lead->id}", 30);
        $lock->get();

        $this->postJson('/api/webhooks/lp/'.$this->page->lp_key, ['email' => 'ravi@example.com'])->assertOk();
        $this->assertSame(LeadStatus::Sent, $lead->fresh()->status); // left for reconcile

        $lock->release();
        $this->postJson('/api/webhooks/lp/'.LandingPage::factory()->for($this->client)->create()->lp_key, ['email' => 'ravi@example.com'])->assertOk();
        $this->assertSame(LeadStatus::Synced, $lead->fresh()->status);
    }

    // --- 25: alerts with no recipients were skipped silently ---

    #[Test]
    public function skipped_alerts_are_logged_when_no_one_is_set_to_receive_them(): void
    {
        config(['leadsync.alerts.mail_to' => [], 'leadsync.alerts.slack_webhook_url' => null]);
        Log::spy();

        $this->artisan('leads:health-check')->assertSuccessful();

        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'no alert recipients are set'));
    }
}
