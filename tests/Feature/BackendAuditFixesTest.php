<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Events\PabblyWebhookBroken;
use App\Jobs\SendLeadToPabbly;
use App\Models\Client;
use App\Models\EngageflowLead;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\WebhookLog;
use App\Notifications\AlertCheckNotification;
use App\Services\AlertRecipients;
use App\Services\LeadMatcher;
use App\Services\LeadSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Fixes from the backend audit. */
class BackendAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    private const PABBLY = 'https://connect.pabbly.com/workflow/sendwebhookdata/abc';

    private const SLACK = 'https://hooks.slack.com/services/T000/B000/verysecrettoken';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        config(['leadsync.grace_minutes' => 0, 'leadsync.wait_for_engageflow' => false]);
        Http::preventStrayRequests();
    }

    /** A client whose only address is on one page, and a second page without one. */
    private function mixedClient(): array
    {
        $client = Client::factory()->create(['pabbly_webhook_url' => null]);
        $with = LandingPage::factory()->for($client)->create(['pabbly_webhook_url' => self::PABBLY]);
        $without = LandingPage::factory()->for($client)->create();

        return [$client->fresh(), $with, $without];
    }

    private function lead(LandingPage $page, array $attributes = []): Lead
    {
        return Lead::factory()->for($page)->create(['client_id' => $page->client_id, ...$attributes]);
    }

    // --- B1: no address for this lead -----------------------------------------

    #[Test]
    public function a_lead_with_nowhere_to_go_waits_without_using_a_try(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        Event::fake([PabblyWebhookBroken::class]);
        [$client, , $without] = $this->mixedClient();
        $this->assertFalse($client->hold_sends);
        $lead = $this->lead($without);
        $second = $this->lead($without);

        for ($run = 0; $run < 4; $run++) {
            $this->artisan('leads:reconcile')->assertSuccessful();
            $this->travel(16)->minutes();
        }

        Http::assertNothingSent();
        $lead->refresh();
        $this->assertSame(LeadStatus::Pending, $lead->status);
        $this->assertSame(0, $lead->attempt_count);
        $this->assertDatabaseCount('sync_attempts', 0);
        Event::assertDispatchedTimes(PabblyWebhookBroken::class, 4); // once a run for the client, not per lead

        $without->update(['pabbly_webhook_url' => self::PABBLY]);
        $this->artisan('leads:reconcile')->assertSuccessful();

        $this->assertSame(1, $lead->fresh()->attempt_count);
        $this->assertSame(1, $second->fresh()->attempt_count);
    }

    #[Test]
    public function the_first_send_and_the_send_job_leave_such_a_lead_alone(): void
    {
        Http::fake();
        [, , $without] = $this->mixedClient();

        $this->postJson(route('webhooks.lp', $without->lp_key), ['email' => 'a@x.com'])->assertOk();
        $lead = Lead::sole();
        $this->assertSame(0, $lead->attempt_count);

        (new SendLeadToPabbly($lead->id, 0))->handle(app(LeadSender::class));

        $lead->refresh();
        $this->assertSame(0, $lead->attempt_count);
        $this->assertTrue($lead->next_check_at->isFuture());
        $this->assertDatabaseCount('sync_attempts', 0);
        Http::assertNothingSent();

        $lead->update(['status' => LeadStatus::Failed]);
        $outcome = app(LeadSender::class)->sendByHand($lead, null);
        $this->assertFalse($outcome['ok']);
        $this->assertSame('No usable Pabbly webhook address is set for its client or landing page.', $outcome['body']);
    }

    // --- B2: every path to "no address" ends on hold --------------------------

    private function assertHeld(Client $client): void
    {
        $client->refresh();
        $this->assertTrue($client->hold_sends);
        $this->assertSame(Client::NO_PABBLY_HOLD, $client->hold_reason);
    }

    #[Test]
    public function a_client_made_by_the_command_without_an_address_is_on_hold(): void
    {
        $this->artisan('client:create', ['name' => 'No Url'])
            ->expectsOutputToContain('sends are on hold')
            ->assertSuccessful();

        $this->assertHeld(Client::sole());
    }

    #[Test]
    public function a_client_model_created_without_an_address_is_on_hold(): void
    {
        $this->assertHeld(Client::create(['name' => 'No Url']));
        $this->assertFalse(Client::create(['name' => 'With Url', 'pabbly_webhook_url' => self::PABBLY])->fresh()->hold_sends);
    }

    #[Test]
    public function clearing_or_deleting_the_only_page_address_holds_the_client_and_adding_one_releases_it(): void
    {
        [$client, $with] = $this->mixedClient();

        $with->update(['pabbly_webhook_url' => null]);
        $this->assertHeld($client);

        $with->update(['pabbly_webhook_url' => self::PABBLY]);
        $this->assertFalse($client->fresh()->hold_sends);

        $with->delete();
        $this->assertHeld($client);

        $client->update(['pabbly_webhook_url' => self::PABBLY]);
        $this->assertFalse($client->fresh()->hold_sends);
        $this->assertNull($client->fresh()->hold_reason);
    }

    #[Test]
    public function another_hold_is_neither_renamed_nor_released(): void
    {
        $client = Client::factory()->create(['pabbly_webhook_url' => null, 'hold_sends' => true, 'hold_reason' => 'EngageFlow confirmed nothing.']);
        $page = LandingPage::factory()->for($client)->create();
        $this->assertSame('EngageFlow confirmed nothing.', $client->fresh()->hold_reason);

        $page->update(['pabbly_webhook_url' => self::PABBLY]);
        $client->fresh()->update(['pabbly_webhook_url' => self::PABBLY]);

        $this->assertTrue($client->fresh()->hold_sends);
    }

    // --- B3: unreadable bodies are masked --------------------------------------

    #[Test]
    public function secrets_in_an_unreadable_body_are_masked(): void
    {
        $page = LandingPage::factory()->create();
        $bodies = [
            '{"name":"Ravi","password":"hunter2","cvv":123,"note":"4111 1111-1111 1111","city":"Pune",}',
            "name=Ravi&Your Password=hunter2&card=4111111111111111&city=Pune\n{\"user_password\": \"hunter2",
        ];

        foreach ($bodies as $body) {
            $this->call('POST', route('webhooks.lp', $page->lp_key), server: ['CONTENT_TYPE' => 'application/xml'], content: $body)
                ->assertStatus(422);

            $stored = WebhookLog::latest('id')->first()->payload['_unreadable_body'];

            $this->assertStringNotContainsString('hunter2', $stored);
            $this->assertStringNotContainsString('1111', $stored);
            $this->assertStringNotContainsString('123', $stored);
            $this->assertStringContainsString('Ravi', $stored);
            $this->assertStringContainsString('Pune', $stored);
        }
    }

    // --- B4: the Slack URL stays secret ----------------------------------------

    #[Test]
    public function an_unreachable_slack_does_not_put_its_url_in_the_log_or_on_screen(): void
    {
        config(['leadsync.alerts.mail_to' => [], 'leadsync.alerts.slack_webhook_url' => self::SLACK]);
        Http::fake(fn () => throw new ConnectionException('cURL error 6: Could not resolve host for '.self::SLACK));
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = $e->message.' '.($e->context['exception'] ?? '');
        });
        $recipients = app(AlertRecipients::class);

        $this->assertFalse($recipients->deliver($recipients->team(), new AlertCheckNotification('Slack')));
        Artisan::call('leadsync:test-alert');
        $screen = Artisan::output();

        $this->assertStringContainsString('Could not send by Slack', $screen);
        $this->assertNotEmpty($logged);
        $this->assertStringNotContainsString('verysecrettoken', $screen.implode("\n", $logged));
    }

    // --- B5: a waiting lead is cheap -------------------------------------------

    #[Test]
    public function fifty_waiting_leads_stay_within_a_query_budget(): void
    {
        config(['leadsync.wait_for_engageflow' => true]);
        $page = LandingPage::factory()->create();

        foreach (range(1, 50) as $i) {
            $this->lead($page);
        }

        DB::enableQueryLog();
        $this->artisan('leads:reconcile')->assertSuccessful();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThan(50 * 8, $queries);
        $this->assertSame(50, Lead::where('next_check_at', '>', now())->where('attempt_count', 0)->count());
    }

    #[Test]
    #[DataProvider('contacts')]
    public function the_quick_check_still_finds_a_contact_by_each_rule(array $contact): void
    {
        $page = LandingPage::factory()->create();
        $lead = $this->lead($page, ['email' => 'a@x.com', 'phone' => '919876543210']);
        $found = EngageflowLead::factory()->create([
            'client_id' => $page->client_id, 'email' => null, 'phone' => null, 'lead_ref' => null,
            'received_at' => now(), 'engageflow_at' => null,
            ...array_map(fn ($v) => $v === 'ID' ? $lead->id : $v, $contact),
        ]);

        $this->assertTrue($found->is(app(LeadMatcher::class)->findInEngageflow($lead)));
    }

    public static function contacts(): array
    {
        return [
            'lead ref' => [['lead_ref' => 'ID']],
            'email' => [['email' => 'a@x.com']],
            'phone' => [['phone' => '919876543210']],
        ];
    }

    // --- B6: common input is not Invalid ----------------------------------------

    #[Test]
    #[DataProvider('forms')]
    public function a_common_form_shape_makes_a_valid_lead(array $payload, ?string $email, ?string $phone): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $page = LandingPage::factory()->create();

        $this->postJson(route('webhooks.lp', $page->lp_key), $payload)->assertOk();

        $lead = Lead::sole();
        $this->assertNotSame(LeadStatus::Invalid, $lead->status);
        $this->assertSame($email, $lead->email);
        $this->assertSame($phone, $lead->phone);
        // What was read as email or phone isn't kept again as an extra field.
        $this->assertStringNotContainsString('9876543210', json_encode($lead->fields ?? []));
    }

    public static function forms(): array
    {
        $phone = '919876543210';

        return [
            'Your Phone Number' => [['Your Phone Number' => '9876543210'], null, $phone],
            'Mobile No.' => [['Mobile No.' => '9876543210'], null, $phone],
            'phone no' => [['phone no' => '9876543210'], null, $phone],
            'mobile number' => [['mobile number' => '9876543210'], null, $phone],
            'Email ID' => [['Email ID' => 'a@x.com'], 'a@x.com', null],
            'Email Address' => [['Email Address' => 'a@x.com'], 'a@x.com', null],
            'E-Mail' => [['E-Mail' => 'a@x.com'], 'a@x.com', null],
            'data wrapper' => [['data' => ['email' => 'a@x.com', 'phone' => '9876543210']], 'a@x.com', $phone],
            'one item list' => [[['email' => 'a@x.com', 'phone' => '9876543210']], 'a@x.com', $phone],
            'two numbers' => [['phone' => '9876543210 / 9123456780'], null, $phone],
            'Devanagari digits' => [['phone' => '९८७६५४३२१०'], null, $phone],
            'invisible characters' => [['email' => "\u{200B}a@x.com\u{00A0}", 'phone' => "\u{FEFF}98765\u{00A0}43210\u{200E}"], 'a@x.com', $phone],
        ];
    }

    #[Test]
    public function a_pages_own_mapping_still_wins(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $page = LandingPage::factory()->create(['field_mapping' => ['office' => 'phone']]);

        $this->postJson(route('webhooks.lp', $page->lp_key), ['office' => '9123456780', 'Mobile No.' => '9876543210'])->assertOk();

        $this->assertSame('919123456780', Lead::sole()->phone);
    }

    // --- B7: a late confirmation is still accepted ------------------------------

    #[Test]
    public function a_confirmation_within_the_longest_wait_is_not_refused(): void
    {
        config([
            'leadsync.wait_for_engageflow' => true, 'leadsync.date_match_hours' => 24,
            'leadsync.wait_minutes' => [480, 480, 480], 'leadsync.engageflow_max_wait_hours' => 24,
        ]);
        $page = LandingPage::factory()->create();
        $lead = $this->lead($page, ['status' => LeadStatus::Sent, 'attempt_count' => 1, 'first_sent_at' => now()]);
        $lead->syncAttempts()->create(['attempt_no' => 1, 'status_code' => 200, 'sent_at' => now()]);
        $contact = fn (int $hours) => EngageflowLead::factory()->make([
            'client_id' => $page->client_id, 'email' => $lead->email, 'lead_ref' => null,
            'received_at' => now()->addHours($hours), 'engageflow_at' => null,
        ]);

        $this->assertTrue(app(LeadMatcher::class)->canConfirm($contact(31), $lead));
        $this->assertFalse(app(LeadMatcher::class)->canConfirm($contact(33), $lead));

        config(['leadsync.date_match_hours' => 48]);
        $this->assertTrue(app(LeadMatcher::class)->canConfirm($contact(47), $lead));
    }

    // --- B8: the hold's text ----------------------------------------------------

    #[Test]
    public function a_hold_saved_with_the_old_text_gets_the_new_one(): void
    {
        $client = Client::factory()->create(['hold_sends' => true, 'hold_reason' => 'No Pabbly webhook address is set yet. Add it and the waiting leads are sent.']);

        (require database_path('migrations/2027_01_01_000002_reword_no_pabbly_hold.php'))->up();

        $this->assertSame(Client::NO_PABBLY_HOLD, $client->fresh()->hold_reason);
    }
}
