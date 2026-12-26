<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Events\PabblyWebhookBroken;
use App\Filament\Actions\RetryLeadActions;
use App\Jobs\ProcessEngageflowLead;
use App\Jobs\ProcessLpLead;
use App\Jobs\SendLeadToPabbly;
use App\Models\Client;
use App\Models\EngageflowLead;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\SyncAttempt;
use App\Models\SyncedTally;
use App\Models\WebhookLog;
use App\Services\LeadMatcher;
use App\Services\LeadRetrier;
use App\Services\PabblyClient;
use App\Services\PabblyResult;
use App\Services\PabblyTester;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Lead lifecycle, matching and sending: TEST_REPORT.md group B. */
class LifecycleFixesTest extends TestCase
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
        config(['leadsync.delete_matched_leads' => true, 'leadsync.grace_minutes' => 0]);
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

    private function engageflowSends(string $event = 'contact.created', array $body = ['email' => 'asha@example.com']): void
    {
        $this->withHeaders(['X-Webhook-Secret' => self::SECRET])
            ->postJson('/api/webhooks/engageflow/'.$this->client->client_key, ['event' => $event, 'id' => 'ef-asha', ...$body])
            ->assertOk();
    }

    /** @return list<string> the tags Pabbly received, in order */
    private function tagsSent(): array
    {
        return Http::recorded()->map(fn (array $pair) => $pair[0]->data()['tag'])->values()->all();
    }

    #[Test]
    #[DataProvider('modes')]
    public function a_later_engageflow_event_does_not_swallow_the_next_sign_up(bool $delete): void
    {
        config(['leadsync.delete_matched_leads' => $delete]);
        Http::fake(['*' => Http::response('ok')]);

        $this->signUp($this->pageA);
        $this->engageflowSends();
        $this->engageflowSends('contact.updated');
        $this->assertSame($delete ? 0 : 1, EngageflowLead::count()); // no stray personal data

        $this->travel(30)->minutes();
        $this->signUp($this->pageB);
        $this->artisan('leads:reconcile');

        $this->assertSame(['tag-a', 'tag-b'], $this->tagsSent());
        $this->assertSame(LeadStatus::Sent, Lead::sole()->status);

        // EngageFlow reports the contact after page B's send: that confirms it.
        $this->travel(1)->minutes();
        $this->engageflowSends('contact.updated');

        $this->assertSame(2, SyncedTally::since(now()));
        $this->assertSame($delete ? 0 : 1, Lead::count());
    }

    #[Test]
    #[DataProvider('modes')]
    public function a_used_contact_does_not_confirm_a_sign_up_that_has_not_been_sent(bool $delete): void
    {
        config(['leadsync.delete_matched_leads' => $delete]);
        Http::fake(['*' => Http::response('ok')]);
        $this->signUp($this->pageA);
        $this->engageflowSends();

        // On hold, so the second sign-up stays unsent (no grace period).
        $this->client->update(['hold_sends' => true]);
        $this->travel(10)->minutes();
        $this->signUp($this->pageB);
        $this->engageflowSends('contact.updated');
        $this->assertSame(LeadStatus::Pending, Lead::sole()->status);

        $this->client->update(['hold_sends' => false]);
        $this->travel(5)->minutes();
        $this->artisan('leads:reconcile');

        $this->assertSame(['tag-a', 'tag-b'], $this->tagsSent());
    }

    /** A contact that already confirmed page A's sign-up, some hours ago. */
    private function usedContact(bool $delete): void
    {
        config(['leadsync.delete_matched_leads' => $delete]);
        Http::fake(['*' => Http::response('ok')]);
        $this->signUp($this->pageA);
        $this->engageflowSends();
        $this->travel(3)->hours();
    }

    private function assertBothSignUpsConfirmed(bool $delete): void
    {
        $this->assertSame(2, (int) SyncedTally::sum('count'));
        $this->assertSame($delete ? 0 : 1, Lead::count());
        $this->assertSame(0, Lead::where('status', '!=', LeadStatus::Synced)->count());
    }

    #[Test]
    #[DataProvider('modes')]
    public function within_the_grace_period_a_used_contact_confirms_without_sending(bool $delete): void
    {
        $this->usedContact($delete);
        config(['leadsync.grace_minutes' => 5]);

        $this->signUp($this->pageB);
        $this->travel(3)->seconds();
        $this->engageflowSends('contact.updated');
        $this->travel(10)->minutes();
        $this->artisan('leads:reconcile');

        $this->assertSame(['tag-a'], $this->tagsSent());
        $this->assertBothSignUpsConfirmed($delete);
    }

    #[Test]
    #[DataProvider('modes')]
    public function with_a_grace_period_an_event_from_before_the_sign_up_still_does_not_confirm_it(bool $delete): void
    {
        $this->usedContact($delete);
        config(['leadsync.grace_minutes' => 5]);
        $this->engageflowSends('contact.updated');

        // Longer before the sign-up than a form's own webhook could be (early_webhook_seconds).
        $this->travel(3)->minutes();
        $this->signUp($this->pageB);
        $this->travel(6)->minutes();
        $this->artisan('leads:reconcile');

        $this->assertSame(['tag-a', 'tag-b'], $this->tagsSent());
        $this->assertSame(LeadStatus::Sent, Lead::sole()->status);
    }

    #[Test]
    #[DataProvider('modes')]
    public function a_queued_event_from_after_the_first_try_confirms_after_the_second(bool $delete): void
    {
        $this->usedContact($delete);
        $this->signUp($this->pageB);
        $this->travel(4)->minutes();
        $log = WebhookLog::create([
            'source' => WebhookLog::SOURCE_ENGAGEFLOW, 'client_id' => $this->client->id,
            'payload' => ['id' => 'ef-asha', 'email' => 'asha@example.com'],
        ]);
        $this->travel(2)->hours();
        $this->artisan('leads:reconcile'); // second try
        $this->assertSame(2, Lead::sole()->attempt_count);

        dispatch_sync(new ProcessEngageflowLead($log->id));

        $this->assertBothSignUpsConfirmed($delete);
    }

    #[Test]
    #[DataProvider('modes')]
    public function a_manual_retry_keeps_the_proof_that_the_lead_was_sent(bool $delete): void
    {
        $this->usedContact($delete);
        $this->signUp($this->pageB);
        $this->travel(2)->minutes();
        $this->assertTrue(app(LeadRetrier::class)->retry(Lead::where('status', LeadStatus::Sent)->sole()));

        $this->engageflowSends('contact.updated');

        $this->assertBothSignUpsConfirmed($delete);
        $this->assertSame(['tag-a', 'tag-b'], $this->tagsSent());
    }

    #[Test]
    public function a_lead_without_a_stored_first_send_uses_its_send_history(): void
    {
        $this->usedContact(true);
        $this->signUp($this->pageB);
        Lead::query()->update(['first_sent_at' => null]); // sent by the previous version
        $this->travel(2)->minutes();
        app(LeadRetrier::class)->retry(Lead::sole());

        $this->engageflowSends('contact.updated');

        $this->assertBothSignUpsConfirmed(true);
    }

    #[Test]
    #[DataProvider('modes')]
    public function a_repeat_sign_up_on_an_open_lead_keeps_the_proof_that_it_was_sent(bool $delete): void
    {
        $this->usedContact($delete);
        $this->signUp($this->pageB);
        $this->assertNotNull(Lead::sole()->first_sent_at);

        // Signs up again while the lead is still waiting: it is not sent again,
        // so EngageFlow's report must still be able to confirm it.
        $this->travel(150)->seconds();
        $this->signUp($this->pageB);
        $this->assertNotNull(Lead::sole()->first_sent_at);

        $this->travel(20)->seconds();
        $this->engageflowSends('contact.updated');

        $this->assertBothSignUpsConfirmed($delete);
        $this->assertSame(['tag-a', 'tag-b'], $this->tagsSent());
    }

    #[Test]
    public function a_repeat_sign_up_after_the_last_try_is_still_confirmed(): void
    {
        $this->usedContact(true);
        $this->signUp($this->pageB);
        Lead::query()->update(['attempt_count' => 3, 'next_check_at' => now()->addMinutes(30)]);

        $this->travel(25)->minutes();
        $this->signUp($this->pageB);
        $this->travel(20)->seconds();
        $this->engageflowSends('contact.updated');

        $this->assertBothSignUpsConfirmed(true);
    }

    #[Test]
    public function a_reopened_lead_starts_a_new_round(): void
    {
        $this->usedContact(true);
        $this->signUp($this->pageB);
        Lead::query()->update(['status' => LeadStatus::Failed]);

        // On hold, so the reopened lead stays unsent.
        $this->client->update(['hold_sends' => true]);
        $this->travel(5)->minutes();
        $this->signUp($this->pageB);

        $lead = Lead::sole();
        $this->assertSame(LeadStatus::Pending, $lead->status);
        $this->assertNull($lead->first_sent_at);
    }

    #[Test]
    public function a_phone_only_sign_up_does_not_rename_a_lead_that_has_an_email(): void
    {
        config(['leadsync.grace_minutes' => 5]);
        $this->signUp($this->pageA, ['name' => 'Asha', 'email' => 'asha@example.com', 'phone' => '9876543210']);
        $this->travel(1)->minutes();
        $this->signUp($this->pageA, ['name' => 'Ravi', 'phone' => '9876543210']);
        $this->assertSame(['Asha', 'asha@example.com'], [Lead::sole()->name, Lead::sole()->email]);

        $this->travel(1)->minutes();
        $this->signUp($this->pageB, ['name' => 'Asha K', 'email' => 'asha@example.com']);
        $this->assertSame('Asha K', Lead::sole()->name);
    }

    #[Test]
    public function a_phone_only_lead_takes_the_newer_name(): void
    {
        config(['leadsync.grace_minutes' => 5]);
        $this->signUp($this->pageA, ['name' => 'Asha', 'phone' => '9876543210']);
        $this->travel(1)->minutes();
        $this->signUp($this->pageB, ['name' => 'Asha K', 'phone' => '9876543210']);

        $this->assertSame('Asha K', Lead::sole()->name);
    }

    #[Test]
    public function a_contact_without_an_id_is_the_same_with_and_without_a_lead_ref(): void
    {
        config(['leadsync.delete_matched_leads' => false]);

        $this->engageflowSends(body: ['id' => null, 'email' => 'asha@example.com']);
        $this->engageflowSends(body: ['id' => null, 'email' => 'asha@example.com', 'custom_fields' => ['lead_ref' => '7']]);
        $this->assertSame(1, EngageflowLead::count());

        $this->engageflowSends(body: ['id' => null, 'custom_fields' => ['lead_ref' => '8']]);
        $this->engageflowSends(body: ['id' => null, 'custom_fields' => ['lead_ref' => '9']]);
        $this->assertSame(3, EngageflowLead::count());
    }

    #[Test]
    #[DataProvider('modes')]
    public function engageflow_first_still_confirms_a_new_contact_without_sending(bool $delete): void
    {
        config(['leadsync.delete_matched_leads' => $delete]);
        Http::fake();

        $this->engageflowSends();
        $this->engageflowSends('contact.updated');
        $this->signUp($this->pageA);

        Http::assertNothingSent();
        $this->assertSame(1, SyncedTally::since(now()));
        $this->assertSame($delete ? 0 : 1, Lead::count());
    }

    #[Test]
    #[DataProvider('modes')]
    public function a_late_confirmation_still_recovers_a_failed_lead(bool $delete): void
    {
        config(['leadsync.delete_matched_leads' => $delete, 'leadsync.max_attempts' => 1]);
        Http::fake(['*' => Http::response('ok')]);
        $this->signUp($this->pageA);
        $this->travel(2)->hours();
        $this->artisan('leads:reconcile');
        $this->assertSame(LeadStatus::Failed, Lead::sole()->status);

        $this->engageflowSends();

        $this->assertSame(1, SyncedTally::since(now()));
        $this->assertSame($delete ? 0 : 1, Lead::count());
    }

    #[Test]
    #[DataProvider('modes')]
    public function the_same_post_again_after_confirmation_is_not_sent_again(bool $delete): void
    {
        config(['leadsync.delete_matched_leads' => $delete]);
        Http::fake(['*' => Http::response('ok')]);
        $this->signUp($this->pageA);
        $this->travel(10)->seconds();
        $this->engageflowSends();
        $this->travel(20)->seconds();

        $this->signUp($this->pageA);

        $this->assertSame(['tag-a'], $this->tagsSent());
        $this->assertSame($delete ? 0 : 1, Lead::count());
        $this->assertSame(0, WebhookLog::whereNull('processed_at')->count());

        // Much later it is a new sign-up (delete mode) or stays done (keep mode).
        $this->travel(30)->minutes();
        $this->signUp($this->pageA);
        $this->assertSame($delete ? ['tag-a', 'tag-a'] : ['tag-a'], $this->tagsSent());
    }

    #[Test]
    public function a_job_rerun_after_an_immediate_match_does_not_send(): void
    {
        Http::fake();
        $this->engageflowSends();
        $this->signUp($this->pageA);
        $log = WebhookLog::where('source', WebhookLog::SOURCE_LP)->sole();
        $log->update(['processed_at' => null]); // crashed before saving it

        dispatch_sync(new ProcessLpLead($log->id));

        Http::assertNothingSent();
        $this->assertSame(0, Lead::count());
    }

    #[Test]
    public function a_reopened_lead_is_sent_with_the_newest_details(): void
    {
        config(['leadsync.max_attempts' => 1]);
        Http::fake(['*' => Http::response('ok')]);
        $this->signUp($this->pageA, ['name' => 'Old Name', 'email' => 'asha@example.com', 'phone' => '9876543210']);
        $this->travel(2)->hours();
        $this->artisan('leads:reconcile'); // Failed

        $this->travel(90)->days();
        $this->signUp($this->pageB, ['name' => 'New Name', 'email' => 'asha@example.com', 'phone' => '9123456780']);

        $payload = Http::recorded()->last()[0]->data();
        $this->assertSame(['New Name', '919123456780', 'tag-b'], [$payload['name'], $payload['phone'], $payload['tag']]);
        $this->assertSame(now()->startOfSecond()->toIso8601String(), $payload['submitted_at']);
    }

    #[Test]
    #[DataProvider('redirects')]
    public function a_redirect_is_not_followed_or_accepted(int $status): void
    {
        Event::fake([PabblyWebhookBroken::class]);
        Http::fake(['*' => Http::response('', $status, ['Location' => 'https://elsewhere.test/x'])]);
        config(['leadsync.grace_minutes' => 5]);
        $this->signUp($this->pageA);
        $lead = Lead::sole();

        dispatch_sync(new SendLeadToPabbly($lead->id, 0));
        $tested = app(PabblyTester::class)->send($this->client);

        Http::assertSentCount(2);
        $this->assertStringContainsString('redirects', SyncAttempt::sole()->error);
        $this->assertFalse($tested->accepted());
        $this->assertTrue($tested->urlLooksBroken());
        Event::assertDispatched(PabblyWebhookBroken::class);
    }

    public static function redirects(): array
    {
        return [[301], [302], [303], [307]];
    }

    #[Test]
    public function the_pabbly_url_never_reaches_stored_errors_or_queued_events(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 6: Could not resolve host for '.self::URL));
        config(['leadsync.grace_minutes' => 5]);
        $this->signUp($this->pageA);
        $lead = Lead::sole();

        $result = app(PabblyClient::class)->send($lead, 1);
        $tested = app(PabblyTester::class)->send($this->client);
        (new SendLeadToPabbly($lead->id, 0))->failed(new \RuntimeException('Bad address '.self::URL));

        foreach ([$result->error, $result->summary(), $tested->summary(), serialize($result), SyncAttempt::sole()->error] as $text) {
            $this->assertStringNotContainsString('SECRETPATH', $text);
        }
        $this->assertStringContainsString('connect.pabbly.com', $result->summary());
        $this->assertSame(self::URL, $result->url);
        $this->assertSame('connect.pabbly.com', unserialize(serialize($result))->url);
        $this->assertSame('to connect.pabbly.com now', PabblyResult::redact('to https://user:pw@connect.pabbly.com/a?b=1 now'));
    }

    #[Test]
    public function retrying_a_deleted_lead_returns_false_and_bulk_retry_carries_on(): void
    {
        $leads = Lead::factory()->count(3)->for($this->pageA)->create([
            'client_id' => $this->client->id, 'status' => LeadStatus::Failed,
        ]);
        Lead::whereKey($leads[1]->id)->delete();

        $this->assertFalse(app(LeadRetrier::class)->retry($leads[1]));

        RetryLeadActions::bulk()->getActionFunction()($leads, app(LeadRetrier::class));

        $this->assertSame(2, Lead::where('status', LeadStatus::Pending)->count());
    }

    #[Test]
    public function the_confirm_job_and_reconcile_tolerate_a_lead_deleted_meanwhile(): void
    {
        config(['leadsync.grace_minutes' => 5]);
        $this->signUp($this->pageA);

        $this->app->bind(LeadMatcher::class, fn () => new class extends LeadMatcher
        {
            public function findOpenLeads(EngageflowLead $efLead): Collection
            {
                $leads = parent::findOpenLeads($efLead);
                Lead::query()->delete(); // confirmed elsewhere right after we read it

                return $leads;
            }
        });
        $log = WebhookLog::create([
            'source' => WebhookLog::SOURCE_ENGAGEFLOW, 'client_id' => $this->client->id,
            'payload' => ['id' => 'ef-asha', 'email' => 'asha@example.com'],
        ]);

        dispatch_sync(new ProcessEngageflowLead($log->id));

        $this->assertNotNull($log->fresh()->processed_at);
        $this->assertSame(0, SyncedTally::count());

        Lead::factory()->count(2)->for($this->pageA)->create([
            'client_id' => $this->client->id, 'status' => LeadStatus::Pending, 'next_check_at' => now()->subMinute(),
        ]);
        $this->app->bind(LeadMatcher::class, fn () => new class extends LeadMatcher
        {
            public function findInEngageflow(Lead $lead): ?EngageflowLead
            {
                Lead::whereKeyNot($lead->id)->delete(); // the next one goes while we work

                return null;
            }
        });
        Http::fake();

        $this->artisan('leads:reconcile')->doesntExpectOutputToContain('Errors')->assertSuccessful();
    }

    #[Test]
    public function an_old_webhook_processed_late_neither_overwrites_nor_confirms(): void
    {
        config(['leadsync.grace_minutes' => 5]);
        $old = WebhookLog::create([
            'source' => WebhookLog::SOURCE_ENGAGEFLOW, 'client_id' => $this->client->id,
            'payload' => ['id' => 'ef-asha', 'name' => 'Old', 'email' => 'old@example.com'],
        ]);
        $this->travel(5)->hours();
        $this->signUp($this->pageA, ['email' => 'old@example.com']);
        dispatch_sync(new ProcessEngageflowLead($old->id));
        $this->assertSame(1, Lead::count());

        $this->engageflowSends('contact.updated', ['email' => 'new@example.com']);
        $old->update(['processed_at' => null]);
        dispatch_sync(new ProcessEngageflowLead($old->id));

        $this->assertSame('new@example.com', EngageflowLead::sole()->email);
    }

    /** Form-first: the page posts to EngageFlow and to us; a returning person's webhook may reach us first. */
    private function aReturningPersonWithGrace(bool $delete): void
    {
        config(['leadsync.delete_matched_leads' => $delete, 'leadsync.grace_minutes' => 5]);
        Http::fake(['*' => Http::response('ok')]);

        $this->signUp($this->pageA);
        $this->engageflowSends();
        $this->assertSame(1, SyncedTally::since(now()->subDay()));
        $this->travel(30)->minutes();
    }

    #[Test]
    #[DataProvider('modes')]
    public function a_returning_persons_webhook_just_before_our_copy_confirms_the_sign_up(bool $delete): void
    {
        $this->aReturningPersonWithGrace($delete);

        $this->engageflowSends('contact.updated');
        $this->travel(5)->seconds();
        $this->signUp($this->pageB);

        $this->assertSame(2, SyncedTally::since(now()->subDay()));
        $this->assertSame(0, Lead::whereIn('status', LeadStatus::matchable())->count());
        Http::assertNothingSent();
    }

    #[Test]
    #[DataProvider('modes')]
    public function a_returning_persons_older_webhook_does_not_confirm_the_sign_up(bool $delete): void
    {
        $this->aReturningPersonWithGrace($delete);

        $this->engageflowSends('contact.updated');
        $this->travel(3)->minutes(); // well before the sign-up: about something else
        $this->signUp($this->pageB);

        $this->assertSame(1, SyncedTally::since(now()->subDay()));
        $this->assertSame(1, Lead::whereIn('status', LeadStatus::matchable())->count());
    }

    #[Test]
    public function kept_reports_of_used_contacts_are_deleted_after_the_grace_period(): void
    {
        $this->aReturningPersonWithGrace(true);

        $this->engageflowSends('contact.updated');
        $this->assertSame(1, EngageflowLead::count());

        $this->travel(4)->minutes();
        $this->artisan('leads:reconcile');
        $this->assertSame(1, EngageflowLead::count());

        $this->travel(3)->minutes();
        $this->artisan('leads:reconcile');
        $this->assertSame(0, EngageflowLead::count());
    }

    #[Test]
    #[DataProvider('modes')]
    public function a_phone_only_sign_up_is_confirmed_by_a_contact_that_has_an_email(bool $delete): void
    {
        config(['leadsync.delete_matched_leads' => $delete, 'leadsync.grace_minutes' => 5]);
        Http::fake(['*' => Http::response('ok')]);

        $this->engageflowSends('contact.created', ['email' => 'asha@example.com', 'phone' => '919876543210']);
        $this->signUp($this->pageA, ['phone' => '9876543210']);

        $this->assertSame(1, SyncedTally::since(now()->subDay()));
        $this->assertSame(0, Lead::whereIn('status', LeadStatus::matchable())->count());
    }
}
