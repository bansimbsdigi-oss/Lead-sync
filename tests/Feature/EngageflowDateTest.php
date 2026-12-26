<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Models\Client;
use App\Models\EngageflowLead;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\SyncedTally;
use App\Models\WebhookLog;
use App\Services\EngageflowPayloadParser;
use App\Services\LeadMatcher;
use App\Services\LeadRetrier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** EngageFlow's own date for a contact must be close to the sign-up. */
class EngageflowDateTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'ef-secret-123';

    private const NOW = '2026-12-24T12:00:00+00:00';

    private Client $client;

    private LandingPage $page;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::NOW);
        config(['leadsync.delete_matched_leads' => false, 'leadsync.grace_minutes' => 0,
            'leadsync.confirmation_lookback_minutes' => 60, 'leadsync.date_match_hours' => 24,
            'leadsync.early_webhook_seconds' => 60]); // the edges below are counted from this
        Http::fake(['*' => Http::response('ok')]);
        $this->client = Client::factory()->create([
            'pabbly_webhook_url' => 'https://connect.pabbly.com/workflow/sendwebhookdata/x',
            'engageflow_webhook_secret' => self::SECRET,
        ]);
        $this->page = LandingPage::factory()->for($this->client)->create();
    }

    private function signUp(): void
    {
        $this->postJson('/api/webhooks/lp/'.$this->page->lp_key, ['email' => 'asha@example.com'])->assertOk();
    }

    private function engageflowSends(array $dates = []): void
    {
        $this->withHeaders(['X-Webhook-Secret' => self::SECRET])
            ->postJson('/api/webhooks/engageflow/'.$this->client->client_key, [
                'event' => 'contact.created',
                'data' => ['id' => 'ef-asha', 'email' => 'asha@example.com', ...$dates],
            ])
            ->assertOk();
    }

    private function storedDate(): ?string
    {
        return EngageflowLead::sole()->engageflow_at?->toIso8601String();
    }

    public static function dates(): array
    {
        return [
            'updated_at with an offset' => [['updated_at' => '2026-12-24T15:45:30+05:30', 'created_at' => '2026-01-01T00:00:00Z'], '2026-12-24T10:15:30+00:00'],
            'no timezone is UTC' => [['updated_at' => '2026-12-24 10:15:30'], '2026-12-24T10:15:30+00:00'],
            'fraction and Z' => [['updated_at' => '2026-12-24T10:15:30.123456Z'], '2026-12-24T10:15:30+00:00'],
            'unix timestamp' => [['updated_at' => 1798107330], '2026-12-24T10:15:30+00:00'],
            'unix timestamp as text' => [['updated_at' => '1798107330'], '2026-12-24T10:15:30+00:00'],
        ];
    }

    #[Test]
    #[DataProvider('dates')]
    public function the_contact_date_is_read_and_stored(array $sent, string $expected): void
    {
        $this->engageflowSends($sent);

        $this->assertSame($expected, $this->storedDate());
    }

    public static function unreadable(): array
    {
        return [
            'missing' => [[]],
            'empty' => [['updated_at' => '']],
            'words' => [['updated_at' => 'tomorrow']],
            'date without a time' => [['updated_at' => '2026-12-24']],
            'impossible date' => [['updated_at' => '2026-02-31T10:00:00Z']],
            'zero date' => [['updated_at' => '0000-00-00 00:00:00']],
            'milliseconds' => [['updated_at' => 1798107330000]],
            'not text' => [['updated_at' => ['date' => '2026-12-24']]],
            'only an old created_at' => [['created_at' => '2026-01-01T00:00:00Z']],
            'unreadable updated_at and an old created_at' => [['updated_at' => 'tomorrow', 'created_at' => '2026-01-01T00:00:00Z']],
        ];
    }

    #[Test]
    #[DataProvider('unreadable')]
    public function an_unreadable_date_is_ignored_and_the_receive_time_counts(array $sent): void
    {
        $this->signUp();
        $this->engageflowSends($sent);

        $this->assertNull($this->storedDate());
        $this->assertSame(LeadStatus::Synced, Lead::sole()->status);
    }

    #[Test]
    public function a_newer_report_without_a_date_clears_it(): void
    {
        $this->engageflowSends(['updated_at' => self::NOW]);
        $this->travel(1)->minutes();
        $this->engageflowSends();

        $this->assertNull($this->storedDate());
    }

    public static function windows(): array
    {
        return [
            'same moment' => ['+0 seconds', true],
            'one second inside the lower limit' => ['-59 seconds', true],
            'at the lower limit' => ['-60 seconds', true],
            'one second before the lower limit' => ['-61 seconds', false],
            'one second inside the upper limit' => ['+86399 seconds', true],
            'at the upper limit' => ['+86400 seconds', true],
            'one second after the upper limit' => ['+86401 seconds', false],
        ];
    }

    /** Sign-up first, contact reported now: matched by ProcessEngageflowLead. */
    #[Test]
    #[DataProvider('windows')]
    public function a_waiting_lead_is_confirmed_only_by_a_date_inside_the_window(string $offset, bool $confirms): void
    {
        $this->signUp();
        $this->engageflowSends(['updated_at' => now()->modify($offset)->toIso8601String()]);

        $this->assertSame($confirms ? LeadStatus::Synced : LeadStatus::Sent, Lead::sole()->status);
    }

    /** Not sent yet, so only a contact dated about when the form came in counts. */
    public static function unsentWindows(): array
    {
        return [
            'same moment' => ['+0 seconds', true],
            'one second inside the lower limit' => ['-59 seconds', true],
            'at the lower limit' => ['-60 seconds', true],
            'one second before the lower limit' => ['-61 seconds', false],
            'at the upper limit' => ['+60 seconds', true],
            'one second after the upper limit' => ['+61 seconds', false],
        ];
    }

    /** Contact first: matched by the SQL in findInEngageflow(). */
    #[Test]
    #[DataProvider('unsentWindows')]
    public function a_new_sign_up_finds_only_a_contact_dated_inside_the_window(string $offset, bool $confirms): void
    {
        $this->engageflowSends(['updated_at' => now()->modify($offset)->toIso8601String()]);
        $this->signUp();

        $this->assertSame($confirms ? LeadStatus::Synced : LeadStatus::Sent, Lead::sole()->status);
    }

    #[Test]
    public function zero_hours_means_no_upper_limit(): void
    {
        config(['leadsync.date_match_hours' => 0]);
        $this->signUp();
        $this->engageflowSends(['updated_at' => now()->addDays(30)->toIso8601String()]);

        $this->assertSame(1, SyncedTally::since(now()));
    }

    #[Test]
    public function a_contact_without_a_date_received_too_late_does_not_confirm(): void
    {
        $this->signUp();
        $this->travel(25)->hours();
        $this->engageflowSends();

        $this->assertNotSame(LeadStatus::Synced, Lead::sole()->status);
        $this->assertNull(app(LeadMatcher::class)->findInEngageflow(Lead::sole()));
    }

    #[Test]
    public function an_older_lead_outside_the_window_does_not_hide_a_newer_one(): void
    {
        $old = Lead::factory()->for($this->page)->create([
            'client_id' => $this->client->id, 'email' => 'asha@example.com',
            'status' => LeadStatus::Failed, 'created_at' => now()->subDays(3),
        ]);
        $new = Lead::factory()->for($this->page)->create([
            'client_id' => $this->client->id, 'email' => 'asha@example.com', 'status' => LeadStatus::Sent,
        ]);

        $this->engageflowSends();

        $this->assertSame(LeadStatus::Failed, $old->fresh()->status);
        $this->assertSame(LeadStatus::Synced, $new->fresh()->status);
    }

    #[Test]
    public function a_lead_sent_late_after_a_hold_is_confirmed(): void
    {
        $this->client->update(['hold_sends' => true]);
        $this->signUp();
        $this->travel(30)->hours();
        $this->client->update(['hold_sends' => false]);
        $this->artisan('leads:reconcile');
        $this->assertSame(LeadStatus::Sent, Lead::sole()->status);

        $this->travel(10)->seconds();
        $this->engageflowSends(['updated_at' => now()->toIso8601String()]);

        $this->assertSame(LeadStatus::Synced, Lead::sole()->status);
    }

    #[Test]
    public function a_failed_lead_retried_days_later_is_confirmed(): void
    {
        $this->signUp();
        Lead::sole()->markFailed();
        $this->travel(2)->days();
        $this->assertTrue(app(LeadRetrier::class)->retry(Lead::sole()));
        $this->artisan('leads:reconcile');
        $this->assertSame(LeadStatus::Sent, Lead::sole()->status);

        $this->travel(10)->seconds();
        $this->engageflowSends(['updated_at' => now()->toIso8601String()]);

        $this->assertSame(LeadStatus::Synced, Lead::sole()->status);
    }

    #[Test]
    public function a_late_delivery_with_the_original_date_is_confirmed(): void
    {
        $this->signUp();
        $original = now()->toIso8601String();
        $this->travel(30)->hours();
        $this->engageflowSends(['updated_at' => $original]);

        $this->assertSame(LeadStatus::Synced, Lead::sole()->status);
    }

    public static function lateSendLimits(): array
    {
        return [
            'at the upper limit' => [0, true],
            'one second after it' => [1, false],
        ];
    }

    /** The SQL and the PHP check count the upper limit from the same send. */
    #[Test]
    #[DataProvider('lateSendLimits')]
    public function the_upper_limit_counts_from_the_latest_send(int $extra, bool $fits): void
    {
        $this->client->update(['hold_sends' => true]);
        $this->signUp();
        $this->travel(30)->hours();
        $this->client->update(['hold_sends' => false]);
        $this->artisan('leads:reconcile');

        $contact = EngageflowLead::create([
            'client_id' => $this->client->id, 'engageflow_id' => 'ef-asha', 'email' => 'asha@example.com',
            'engageflow_at' => now()->addHours(24)->addSeconds($extra), 'received_at' => now(),
        ]);
        $matcher = app(LeadMatcher::class);

        $this->assertSame($fits, $matcher->findInEngageflow(Lead::sole()) !== null);
        $this->assertSame($fits, $matcher->canConfirm($contact, Lead::sole()));
    }

    /** Offset from the sign-up, in seconds, and whether that date confirms. */
    private const EDGES = [[-61, false], [-60, true], [86400, true], [86401, false]];

    /** A repeat on a lead already sent reaches back to the look-back limit. */
    private const REPEAT_EDGES = [[-3601, false], [-3600, true], [86400, true], [86401, false]];

    /** Still waiting out the grace period: only a contact dated about now. */
    private const UNSENT_EDGES = [[-61, false], [-60, true], [360, true], [361, false]];

    public static function setups(): array
    {
        $cases = [];

        foreach (['delete mode', 'grace period', 'phone only', 'lead_ref', 'repeat sign-up'] as $setup) {
            $edges = match ($setup) {
                'repeat sign-up' => self::REPEAT_EDGES,
                'grace period' => self::UNSENT_EDGES,
                default => self::EDGES,
            };

            foreach ($edges as [$offset, $confirms]) {
                $cases["{$setup}, {$offset} seconds"] = [$setup, $offset, $confirms];
            }
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('setups')]
    public function the_window_holds_in_other_setups(string $setup, int $offset, bool $confirms): void
    {
        config(match ($setup) {
            'delete mode' => ['leadsync.delete_matched_leads' => true],
            'grace period' => ['leadsync.grace_minutes' => 5],
            default => [],
        });
        $form = $setup === 'phone only' ? ['phone' => '919876543210'] : ['email' => 'asha@example.com'];
        $this->postJson('/api/webhooks/lp/'.$this->page->lp_key, $form)->assertOk();

        if ($setup === 'repeat sign-up') {
            $this->travel(3)->days();
            $this->postJson('/api/webhooks/lp/'.$this->page->lp_key, $form)->assertOk();
            $this->assertSame(2, Lead::sole()->sources()->count());
            // The first send is older than this sign-up: it does not move the window.
        }

        $contact = match ($setup) {
            'phone only' => $form,
            'lead_ref' => ['email' => null, 'custom_fields' => ['lead_ref' => (string) Lead::sole()->id]],
            default => [],
        };
        $this->engageflowSends([...$contact, 'updated_at' => now()->addSeconds($offset)->toIso8601String()]);

        $this->assertSame($confirms ? 1 : 0, SyncedTally::since(now()->subWeek()));
    }

    #[Test]
    public function a_date_rejection_is_noted_on_the_webhook_log(): void
    {
        $this->signUp();
        $this->engageflowSends(['updated_at' => now()->subDays(2)->toIso8601String()]);

        $note = WebhookLog::where('source', WebhookLog::SOURCE_ENGAGEFLOW)->sole()->error;
        $this->assertSame('Record 0: lead '.Lead::sole()->id.' not confirmed: contact date 2026-12-22T12:00:00+00:00 is outside the allowed time.', $note);
    }

    #[Test]
    public function the_parser_reads_the_date_of_each_contact_in_a_list(): void
    {
        $records = app(EngageflowPayloadParser::class)->parse(['data' => [
            ['id' => 'a', 'email' => 'a@x.com', 'updated_at' => self::NOW],
            ['id' => 'b', 'email' => 'b@x.com'],
        ]]);

        $this->assertSame(self::NOW, $records[0]['engageflow_at']->toIso8601String());
        $this->assertNull($records[1]['engageflow_at']);
    }
}
