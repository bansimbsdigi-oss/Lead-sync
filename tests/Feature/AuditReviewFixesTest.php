<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Events\PabblyWebhookBroken;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\LeadField;
use App\Models\SyncedTally;
use App\Notifications\ClientHealthNotification;
use App\Notifications\PabblyWebhookBrokenNotification;
use App\Services\LeadFieldExtractor;
use App\Services\PabblyResult;
use App\Support\PayloadRedactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Fixes for the audit review findings V1-V10. */
class AuditReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'ef-secret-123';

    private const URL = 'https://connect.pabbly.com/workflow/sendwebhookdata/SECRETPATH';

    private Client $client;

    private LandingPage $pageA;

    private LandingPage $pageB;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'leadsync.delete_matched_leads' => true,
            'leadsync.grace_minutes' => 0,
            'leadsync.wait_minutes' => [5, 15, 30],
            'leadsync.max_attempts' => 3,
            'leadsync.alerts.mail_to' => ['ops@example.com'],
        ]);
        $this->travelTo('2026-12-17 10:00:00');
        $this->client = Client::factory()->create(['pabbly_webhook_url' => self::URL, 'engageflow_webhook_secret' => self::SECRET]);
        $this->pageA = LandingPage::factory()->for($this->client)->create(['tag' => 'tag-a']);
        $this->pageB = LandingPage::factory()->for($this->client)->create(['tag' => 'tag-b']);
    }

    public static function modes(): array
    {
        return ['delete matched leads' => [true], 'keep matched leads' => [false]];
    }

    private function signUp(LandingPage $page, array $data = ['email' => 'asha@example.com']): void
    {
        $this->postJson('/api/webhooks/lp/'.$page->lp_key, $data)->assertOk();
    }

    private function engageflowSends(array $body = []): void
    {
        $this->withHeaders(['X-Webhook-Secret' => self::SECRET])
            ->postJson('/api/webhooks/engageflow/'.$this->client->client_key,
                ['event' => 'contact.updated', 'id' => 'ef-asha', 'email' => 'asha@example.com', ...$body])
            ->assertOk();
    }

    private function signed(array $body)
    {
        $json = json_encode($body);

        return $this->call('POST', '/api/webhooks/engageflow/'.$this->client->client_key, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_ENGAGEFLOW_SIGNATURE' => 'sha256='.hash_hmac('sha256', $json, self::SECRET),
        ], $json);
    }

    /** @return list<string> the tags Pabbly received, in order */
    private function tagsSent(): array
    {
        return Http::recorded()->map(fn (array $pair) => $pair[0]->data()['tag'])->values()->all();
    }

    #[Test]
    public function v1_a_body_without_a_contact_date_is_never_taken_for_a_replay(): void
    {
        $body = ['id' => 'ef-asha', 'email' => 'asha@example.com'];

        $this->signed($body)->assertJson(['status' => 'received']);
        $this->travel(3)->hours();
        $this->signed($body)->assertJson(['status' => 'received']);

        $batch = ['data' => [['id' => 'ef-1', 'email' => 'a@x.com', 'updated_at' => '2026-12-17T10:00:00Z'], ['id' => 'ef-2', 'email' => 'b@x.com']]];

        $this->signed($batch)->assertJson(['status' => 'received']);
        $this->signed($batch)->assertJson(['status' => 'received']);
    }

    #[Test]
    public function v1_a_dated_body_is_still_ignored_when_replayed(): void
    {
        foreach ([
            ['id' => 'ef-asha', 'email' => 'asha@example.com', 'updated_at' => '2026-12-17T10:00:00Z'],
            ['data' => [['id' => 'ef-1', 'email' => 'a@x.com', 'updated_at' => '2026-12-17T10:00:00Z']]],
        ] as $body) {
            $this->signed($body)->assertJson(['status' => 'received']);
            $this->signed($body)->assertJson(['status' => 'duplicate ignored']);
        }
    }

    #[Test]
    #[DataProvider('modes')]
    public function v2_one_contact_does_not_confirm_a_second_lead_that_was_never_sent(bool $delete): void
    {
        config(['leadsync.delete_matched_leads' => $delete, 'leadsync.grace_minutes' => 5]);
        Http::fake(['*' => Http::response('ok')]);

        $this->signUp($this->pageA);
        $this->travel(5)->minutes();
        $this->artisan('leads:reconcile');
        $this->travel(20)->seconds();
        $this->signUp($this->pageB, ['phone' => '9876543210']);
        $this->travel(5)->seconds();
        $this->engageflowSends(['phone' => '9876543210']); // caused by the send for page A

        $b = Lead::whereNotNull('phone')->sole();
        $this->assertSame(LeadStatus::Pending, $b->status);
        $this->assertSame(1, (int) SyncedTally::sum('count'));

        $this->travel(6)->minutes();
        $this->artisan('leads:reconcile');

        $this->assertSame(['tag-a', 'tag-b'], $this->tagsSent());
        $this->assertSame(LeadStatus::Sent, $b->fresh()->status);
    }

    #[Test]
    public function v2_two_leads_that_were_both_sent_are_both_confirmed(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $this->signUp($this->pageA);
        $this->signUp($this->pageB, ['phone' => '9876543210']);

        $this->travel(1)->minutes();
        $this->engageflowSends(['phone' => '9876543210']);

        $this->assertSame(0, Lead::count());
        $this->assertSame(2, (int) SyncedTally::sum('count'));
    }

    #[Test]
    public function v2_a_single_unsent_lead_is_still_confirmed_within_the_grace_period(): void
    {
        config(['leadsync.grace_minutes' => 5]);
        Http::fake(['*' => Http::response('ok')]);
        $this->signUp($this->pageA);
        $this->travel(10)->seconds();
        $this->engageflowSends();

        $this->assertSame(0, Lead::count());
        Http::assertNothingSent();
    }

    #[Test]
    public function v3_an_early_unrelated_contact_does_not_confirm_a_lead_sent_late(): void
    {
        config(['leadsync.grace_minutes' => 5]);
        Http::fake(['*' => Http::response('ok')]);
        $this->client->update(['hold_sends' => true]);
        $this->signUp($this->pageA);
        $this->travel(30)->minutes();
        $this->engageflowSends(['updated_at' => now()->toIso8601String()]);

        $this->travel(3)->hours();
        $this->client->update(['hold_sends' => false]);
        $this->artisan('leads:reconcile'); // try 1
        $this->travel(6)->minutes();
        $this->artisan('leads:reconcile'); // no new evidence: try 2

        $this->assertSame(2, Lead::sole()->attempt_count);

        $this->engageflowSends(['updated_at' => now()->toIso8601String()]);
        $this->assertSame(0, Lead::count());
    }

    #[Test]
    public function v3_a_form_first_contact_reported_late_still_confirms_a_lead_sent_on_time(): void
    {
        config(['leadsync.grace_minutes' => 5]);
        Http::fake(['*' => Http::response('ok')]);
        $signedUp = now()->toIso8601String();
        $this->signUp($this->pageA);
        $this->travel(6)->minutes(); // the every-minute check, at its latest
        $this->artisan('leads:reconcile');
        $this->travel(4)->minutes();
        $this->engageflowSends(['updated_at' => $signedUp]);

        $this->assertSame(0, Lead::count());
        Http::assertSentCount(1);
    }

    #[Test]
    public function v4_a_contact_from_a_clock_100_seconds_behind_confirms_by_default(): void
    {
        $this->assertSame(120, config('leadsync.early_webhook_seconds'));
        Http::fake(['*' => Http::response('ok')]);
        $this->signUp($this->pageA);
        $this->engageflowSends(['updated_at' => now()->subSeconds(100)->toIso8601String()]);

        $this->assertSame(0, Lead::count());
    }

    #[Test]
    public function v4_many_contacts_outside_the_allowed_time_raise_one_alert_a_day(): void
    {
        config(['leadsync.alerts.misdated_contacts_threshold' => 2]);
        Notification::fake();
        Http::fake(['*' => Http::response('ok')]);
        $this->signUp($this->pageA);
        $old = ['updated_at' => now()->subHour()->toIso8601String()];
        $alerted = fn (ClientHealthNotification $n) => str_contains(implode(' ', $n->problems), 'outside the allowed time');

        $this->engageflowSends($old);
        $this->artisan('leads:health-check')->assertSuccessful();
        Notification::assertNothingSent();

        $this->engageflowSends($old);
        $this->artisan('leads:health-check')->assertSuccessful();
        $this->travel(2)->hours();
        $this->artisan('leads:health-check')->assertSuccessful();

        Notification::assertSentOnDemandTimes(ClientHealthNotification::class, 1);
        Notification::assertSentOnDemand(ClientHealthNotification::class, $alerted);
    }

    public static function gatewayAnswers(): array
    {
        return ['502' => [502, true], '504' => [504, true], '500' => [500, false]];
    }

    #[Test]
    #[DataProvider('gatewayAnswers')]
    public function v6_a_gateway_error_counts_as_maybe_delivered(int $status, bool $confirms): void
    {
        Http::fake(['*' => Http::response('bad gateway', $status)]);
        $this->signUp($this->pageA);
        $this->travel(4)->minutes();
        $this->engageflowSends();

        $this->assertSame($confirms ? 0 : 1, Lead::count());
    }

    #[Test]
    public function v7_secrets_are_recognised_inside_longer_field_names(): void
    {
        $secrets = ['Your Password' => 'a', 'Create Password' => 'b', 'CVV2' => 'c', 'cardCVC' => 'd', 'Credit Card No' => 'e', 'card' => ['number' => 'f']];
        $legit = ['passport' => 'P1', 'card_type' => 'visa', 'discard' => 'no', 'CV Copy' => 'yes', 'cv_confirmation' => 'ok', 'PAN card number' => 'ABCDE1234F', 'Do you have a credit card?' => 'maybe'];

        $fields = app(LeadFieldExtractor::class)->extract([...$secrets, ...$legit]);
        $this->assertEqualsCanonicalizing(['P1', 'visa', 'no', 'yes', 'ok', 'ABCDE1234F', 'maybe'], array_values($fields));

        $redacted = PayloadRedactor::redact([...$secrets, ...$legit]);
        $this->assertSame($legit, array_intersect_key($redacted, $legit));

        foreach (['Your Password', 'Create Password', 'CVV2', 'cardCVC', 'Credit Card No'] as $key) {
            $this->assertSame(PayloadRedactor::MASK, $redacted[$key], $key);
        }

        $this->assertSame(PayloadRedactor::MASK, $redacted['card']['number']);
    }

    #[Test]
    public function v8_the_clean_up_also_cleans_fields_and_sent_bodies(): void
    {
        $fields = ['your_password' => 'hunter2', 'city' => 'Pune'];
        $lead = Lead::factory()->create(['client_id' => $this->client->id, 'fields' => $fields]);
        $source = $lead->sources()->create(['landing_page_id' => $this->pageA->id, 'submitted_at' => now(), 'fields' => ['cvv2' => '123']]);
        $attempt = $lead->syncAttempts()->create(['attempt_no' => 1, 'sent_at' => now(), 'request_payload' => ['email' => 'a@x.com', 'your_password' => 'hunter2']]);

        $this->artisan('leadsync:redact-stored-payloads')
            ->expectsOutputToContain('1 lead field set(s), 1 sign-up field set(s) and 1 sent body(ies)')->assertSuccessful();

        $this->assertSame(['city' => 'Pune'], $lead->fresh()->fields);
        $this->assertNull($source->fresh()->fields);
        $this->assertSame(['email' => 'a@x.com', 'your_password' => PayloadRedactor::MASK], $attempt->fresh()->request_payload);

        $this->artisan('leadsync:redact-stored-payloads')
            ->expectsOutputToContain('0 lead field set(s), 0 sign-up field set(s) and 0 sent body(ies)')->assertSuccessful();
    }

    #[Test]
    public function v9_a_repeat_sign_up_during_a_merge_does_not_leave_both_fields(): void
    {
        config(['leadsync.grace_minutes' => 5]);
        Http::fake(['*' => Http::response('ok')]);
        $this->signUp($this->pageA, ['email' => 'asha@example.com', 'city' => 'Old']);
        LeadField::keyFor('town');
        // As mergeInto() leaves it while its job has not reached this lead yet.
        LeadField::where('key', 'city')->sole()->update(['merged_into_id' => LeadField::where('key', 'town')->sole()->id, 'merging' => true]);

        $this->travel(1)->minutes();
        $this->signUp($this->pageB, ['email' => 'asha@example.com', 'city' => 'New']);

        $this->assertSame(['town' => 'New'], Lead::sole()->fields);
    }

    #[Test]
    public function v10_one_broken_address_alerts_once_however_many_pages_share_it(): void
    {
        Notification::fake();
        $own = LandingPage::factory()->for($this->client)->create(['pabbly_webhook_url' => self::URL.'-other']);

        foreach ([$this->pageA, $this->pageB, $own] as $page) {
            $lead = Lead::factory()->create(['client_id' => $this->client->id, 'landing_page_id' => $page->id]);
            PabblyWebhookBroken::dispatch($lead, new PabblyResult($lead->pabblyUrl(), [], 404));
        }

        Notification::assertSentOnDemandTimes(PabblyWebhookBrokenNotification::class, 2);
    }
}
