<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Jobs\SendLeadToPabbly;
use App\Models\Client;
use App\Models\EngageflowLead;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\WebhookLog;
use App\Services\LeadNormalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Regression tests for the "before go-live" risks in RISKS.md. */
class GoLiveFixesTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'ef-secret-123';

    private Client $client;

    private LandingPage $march;

    private LandingPage $june;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        config(['leadsync.grace_minutes' => 5, 'leadsync.wait_minutes' => [5, 15, 30], 'leadsync.max_attempts' => 3,
            'leadsync.confirmation_lookback_minutes' => 60, 'leadsync.default_country_code' => '91', 'leadsync.local_phone_length' => 10]);

        $this->client = Client::factory()->create([
            'pabbly_webhook_url' => 'https://connect.pabbly.com/workflow/sendwebhookdata/a', 'engageflow_webhook_secret' => self::SECRET,
        ]);
        $this->march = LandingPage::factory()->for($this->client)->create(['name' => 'March webinar', 'tag' => 'march']);
        $this->june = LandingPage::factory()->for($this->client)->create(['name' => 'June webinar', 'tag' => 'june']);
    }

    private function signUp(LandingPage $page, array $data)
    {
        return $this->postJson('/api/webhooks/lp/'.$page->lp_key, $data)->assertOk();
    }

    private function engageflowSends(array $body)
    {
        return $this->withHeaders(['X-Webhook-Secret' => self::SECRET])
            ->postJson('/api/webhooks/engageflow/'.$this->client->client_key, $body)->assertOk();
    }

    private function inEngageflowSince(string $when, array $attributes): EngageflowLead
    {
        return EngageflowLead::create(['client_id' => $this->client->id, 'engageflow_id' => 'ef-'.uniqid(), 'received_at' => $when, ...$attributes]);
    }

    // --- 1. Returning registrants were never sent ---

    #[Test]
    public function someone_already_in_engageflow_from_an_old_campaign_is_still_sent(): void
    {
        $this->inEngageflowSince(now()->subMonths(3), ['email' => 'asha@example.com']);

        $this->signUp($this->june, ['email' => 'asha@example.com']);

        $lead = Lead::sole();
        $this->assertSame(LeadStatus::Pending, $lead->status);
        $this->assertTrue($lead->next_check_at->equalTo(now()->addMinutes(5)));

        // After the grace period it goes to Pabbly; EngageFlow then reports the
        // updated contact, which confirms it.
        Http::fake(['https://connect.pabbly.com/*' => Http::response('ok')]);
        $this->travel(5)->minutes();
        $this->artisan('leads:reconcile');
        Http::assertSent(fn ($request) => $request['tag'] === 'june');
        $this->assertSame(LeadStatus::Sent, $lead->fresh()->status);

        $this->engageflowSends(['id' => 'ef-asha', 'email' => 'asha@example.com', 'event' => 'contact.updated']);
        $this->assertSame(LeadStatus::Synced, $lead->fresh()->status);
    }

    #[Test]
    public function a_contact_engageflow_reported_just_before_the_sign_up_still_confirms_it(): void
    {
        $this->inEngageflowSince(now()->subSeconds(30), ['email' => 'asha@example.com']); // form also posts to EngageFlow directly

        $this->signUp($this->june, ['email' => 'asha@example.com']);

        $this->assertSame(LeadStatus::Synced, Lead::sole()->status);
    }

    #[Test]
    public function a_synced_person_signing_up_on_a_new_page_is_sent_again_for_that_page(): void
    {
        $this->signUp($this->march, ['email' => 'asha@example.com']);
        $lead = Lead::sole();
        $this->engageflowSends(['id' => 'ef-asha', 'email' => 'asha@example.com', 'lead_ref' => (string) $lead->id]);
        $this->assertSame(LeadStatus::Synced, $lead->fresh()->status);

        $this->travel(3)->months();
        $this->signUp($this->june, ['email' => 'asha@example.com']);

        $lead->refresh();
        $this->assertSame(1, Lead::count());
        $this->assertSame(LeadStatus::Pending, $lead->status); // reopened, even though the old contact carries its lead_ref
        $this->assertSame($this->june->id, $lead->landing_page_id); // sent with June's list and tag
        $this->assertSame(0, $lead->attempt_count);
    }

    #[Test]
    public function a_synced_person_signing_up_on_the_same_page_again_stays_done(): void
    {
        $this->signUp($this->march, ['email' => 'asha@example.com']);
        $this->engageflowSends(['id' => 'ef-asha', 'email' => 'asha@example.com']);
        $this->travel(1)->day();

        $this->signUp($this->march, ['email' => 'asha@example.com']);

        $this->assertSame(LeadStatus::Synced, Lead::sole()->status);
    }

    // --- 2. Shared or junk phones merged different people ---

    #[Test]
    public function junk_phone_numbers_are_treated_as_no_phone(): void
    {
        $normalizer = app(LeadNormalizer::class);

        foreach (['9999999999', '0000000000', '+91 1111111111', '1234567890', '0123456789'] as $junk) {
            $this->assertNull($normalizer->phone($junk), $junk);
        }
        $this->assertSame('919876543210', $normalizer->phone('9876543210'));
    }

    #[Test]
    public function family_members_sharing_a_phone_stay_separate_leads(): void
    {
        $this->signUp($this->march, ['name' => 'Dad', 'email' => 'dad@example.com', 'phone' => '9876501234']);
        $this->engageflowSends(['id' => 'ef-dad', 'email' => 'dad@example.com', 'phone' => '9876501234']);

        $this->signUp($this->march, ['name' => 'Daughter', 'email' => 'girl@example.com', 'phone' => '9876501234']);

        $daughter = Lead::where('email', 'girl@example.com')->sole();
        $this->assertSame(2, Lead::count());
        $this->assertSame(LeadStatus::Pending, $daughter->status); // Dad's EngageFlow contact doesn't confirm her
    }

    #[Test]
    public function a_junk_phone_does_not_join_strangers_into_one_lead(): void
    {
        $this->signUp($this->march, ['email' => 'a@example.com', 'phone' => '9999999999']);
        $this->signUp($this->march, ['phone' => '9999999999']); // no email, junk phone: invalid, not merged

        $this->assertSame(2, Lead::count());
        $this->assertSame(LeadStatus::Invalid, Lead::latest('id')->first()->status);
    }

    // --- 6. Non-UTF-8 posts crashed before anything was saved ---

    #[Test]
    public function a_latin1_form_post_is_saved_and_becomes_a_lead(): void
    {
        $this->post('/api/webhooks/lp/'.$this->march->lp_key, ['name' => "Jos\xE9 Mart\xEDn", 'email' => 'jose@example.com'])->assertOk();

        $this->assertSame('José Martín', Lead::sole()->name);
        $this->assertSame(1, WebhookLog::count());
    }

    #[Test]
    public function a_json_post_with_invalid_utf8_is_saved_too(): void
    {
        $this->call('POST', '/api/webhooks/lp/'.$this->march->lp_key, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            "{\"name\":\"Jos\xE9\",\"email\":\"jose@example.com\"}")->assertOk();

        $this->assertSame('José', Lead::sole()->name);
    }

    // --- 12. A reopened lead could be left with no check time ---

    #[Test]
    public function a_reopened_lead_gets_a_check_time_even_when_it_is_busy(): void
    {
        $lead = Lead::factory()->for($this->march)->create([
            'client_id' => $this->client->id, 'email' => 'asha@example.com', 'status' => LeadStatus::Failed, 'attempt_count' => 3, 'next_check_at' => null,
        ]);
        $lead->sources()->create(['landing_page_id' => $this->march->id, 'email' => 'asha@example.com', 'submitted_at' => now()->subDay()]);
        $this->inEngageflowSince(now()->subMinutes(10), ['email' => 'asha@example.com']);
        Cache::lock("lead:{$lead->id}", 30)->get(); // a send is busy with it

        $this->signUp($this->march, ['email' => 'asha@example.com']);

        $this->assertNotNull($lead->fresh()->next_check_at);
    }

    #[Test]
    public function an_open_lead_without_a_check_time_is_still_picked_up(): void
    {
        $lead = Lead::factory()->for($this->march)->create(['client_id' => $this->client->id, 'status' => LeadStatus::Pending, 'next_check_at' => null]);

        $this->assertFalse(Lead::dueForCheck()->whereKey($lead->id)->exists()); // may be mid-processing

        $this->travel(6)->minutes();
        $this->assertTrue(Lead::dueForCheck()->whereKey($lead->id)->exists());
    }

    // --- 13. Send jobs queued before a deploy crashed after it ---

    #[Test]
    public function a_send_job_queued_by_the_old_version_still_loads_and_runs(): void
    {
        Http::fake(['https://connect.pabbly.com/*' => Http::response('ok')]);
        $lead = Lead::factory()->for($this->march)->create(['client_id' => $this->client->id, 'status' => LeadStatus::Pending]);

        // How the old version serialized the job: no afterAttempts property.
        $old = sprintf('O:%d:"%s":1:{s:6:"leadId";i:%d;}', strlen(SendLeadToPabbly::class), SendLeadToPabbly::class, $lead->id);
        $job = unserialize($old);

        $this->assertNull($job->afterAttempts);
        app()->call([$job, 'handle']);
        $this->assertSame(1, $lead->fresh()->attempt_count);
    }

    // --- 4 and 16 ---

    #[Test]
    public function php_8_4_1_is_required_everywhere(): void
    {
        $this->assertSame('^8.4.1', json_decode(file_get_contents(base_path('composer.json')), true)['require']['php']);
        $this->assertStringContainsString('PHP_VERSION_ID >= 80401', file_get_contents(base_path('deploy.sh')));
        $this->assertStringNotContainsString('laravel.log', file_get_contents(app_path('Console/Commands/CheckSetup.php')));
    }
}
