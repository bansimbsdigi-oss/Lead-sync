<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Events\PabblyWebhookBroken;
use App\Jobs\SendLeadToPabbly;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\SyncAttempt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PabblySendTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT_URL = 'https://connect.pabbly.com/workflow/sendwebhookdata/client-a';

    private Client $client;

    private LandingPage $page;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        config(['leadsync.wait_minutes' => [5, 15, 30], 'leadsync.max_attempts' => 3]);
        Event::fake([PabblyWebhookBroken::class]);

        $this->client = Client::factory()->create(['name' => 'Coach Ravi', 'pabbly_webhook_url' => self::CLIENT_URL]);
        $this->page = LandingPage::factory()->for($this->client)->create([
            'name' => 'Free Webinar', 'url' => 'https://ravi.example/webinar', 'list' => 'Webinar Dec', 'tag' => 'fb-ads',
        ]);
    }

    private function lead(array $attributes = []): Lead
    {
        return Lead::factory()->for($this->page)->create([
            'client_id' => $this->client->id, 'name' => 'Ravi Kumar', 'email' => 'ravi@example.com', 'phone' => '919876543210',
            ...$attributes,
        ]);
    }

    private function runJob(Lead $lead): Lead
    {
        dispatch_sync(new SendLeadToPabbly($lead->id));

        return $lead->fresh();
    }

    #[Test]
    public function it_posts_the_agreed_payload_to_the_clients_pabbly_url(): void
    {
        Http::fake(['*' => Http::response(['status' => 'success'], 200)]);
        $lead = $this->lead();

        $this->runJob($lead);

        Http::assertSent(fn (Request $request) => $request->url() === self::CLIENT_URL
            && $request->method() === 'POST'
            && $request->data() === [
                'lead_id' => $lead->id,
                'client' => 'Coach Ravi',
                'landing_page' => 'Free Webinar',
                'landing_page_url' => 'https://ravi.example/webinar',
                'name' => 'Ravi Kumar',
                'email' => 'ravi@example.com',
                'phone' => '919876543210',
                'list' => 'Webinar Dec',
                'tag' => 'fb-ads',
                'campaign' => null,
                'attempt' => 1,
                'submitted_at' => $lead->created_at->toIso8601String(),
            ]);
    }

    #[Test]
    public function the_landing_pages_own_pabbly_url_wins(): void
    {
        Http::fake();
        $this->page->update(['pabbly_webhook_url' => 'https://connect.pabbly.com/page-only']);

        $this->runJob($this->lead());

        Http::assertSent(fn (Request $request) => $request->url() === 'https://connect.pabbly.com/page-only');
    }

    #[Test]
    public function an_accepted_send_marks_the_lead_sent_and_waits_5_minutes(): void
    {
        Http::fake(['*' => Http::response('OK', 200)]);

        $lead = $this->runJob($this->lead());

        $this->assertSame(LeadStatus::Sent, $lead->status);
        $this->assertSame(1, $lead->attempt_count);
        $this->assertTrue($lead->next_check_at->equalTo(now()->addMinutes(5)));

        $attempt = SyncAttempt::sole();
        $this->assertSame(1, $attempt->attempt_no);
        $this->assertSame(200, $attempt->status_code);
        $this->assertSame('OK', $attempt->response_body);
        $this->assertNull($attempt->error);
        $this->assertSame(self::CLIENT_URL, $attempt->pabbly_url_used);
        Event::assertNotDispatched(PabblyWebhookBroken::class);
    }

    #[Test]
    public function later_tries_wait_15_then_30_minutes(): void
    {
        Http::fake();

        $second = $this->runJob($this->lead(['status' => LeadStatus::Sent, 'attempt_count' => 1]));
        $third = $this->runJob($this->lead(['email' => 'b@x.com', 'phone' => null, 'status' => LeadStatus::Sent, 'attempt_count' => 2]));

        $this->assertTrue($second->next_check_at->equalTo(now()->addMinutes(15)));
        $this->assertTrue($third->next_check_at->equalTo(now()->addMinutes(30)));
        $this->assertSame(3, $third->attempt_count);
    }

    #[Test]
    public function a_server_error_still_counts_as_a_try_but_is_not_called_broken(): void
    {
        Http::fake(['*' => Http::response('oops', 503)]);

        $lead = $this->runJob($this->lead());

        $this->assertSame(1, $lead->attempt_count);
        $this->assertSame(LeadStatus::Sent, $lead->status);
        $this->assertSame('Pabbly rejected it (HTTP 503).', SyncAttempt::sole()->error);
        Event::assertNotDispatched(PabblyWebhookBroken::class);
    }

    #[Test]
    public function a_timeout_counts_as_a_try_and_is_logged(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection timed out'));

        $lead = $this->runJob($this->lead());

        $this->assertSame(1, $lead->attempt_count);
        $this->assertNull(SyncAttempt::sole()->status_code);
        $this->assertStringContainsString('Could not reach Pabbly: Connection timed out', SyncAttempt::sole()->error);
    }

    #[Test]
    public function a_4xx_raises_the_broken_webhook_alert(): void
    {
        Http::fake(['*' => Http::response('Not found', 404)]);

        $lead = $this->runJob($this->lead());

        Event::assertDispatched(PabblyWebhookBroken::class, fn ($e) => $e->lead->is($lead) && $e->result->statusCode === 404);
    }

    #[Test]
    public function a_429_is_a_normal_failure_not_a_broken_webhook(): void
    {
        Http::fake(['*' => Http::response('slow down', 429)]);

        $this->runJob($this->lead());

        Event::assertNotDispatched(PabblyWebhookBroken::class);
    }

    #[Test]
    public function a_missing_pabbly_url_raises_the_alert_without_any_http_call(): void
    {
        Http::fake();
        $this->client->update(['pabbly_webhook_url' => null]);

        $lead = $this->runJob($this->lead());

        Http::assertNothingSent();
        $this->assertSame(1, $lead->attempt_count);
        $this->assertSame('No Pabbly webhook URL is set for this client or landing page.', SyncAttempt::sole()->error);
        Event::assertDispatched(PabblyWebhookBroken::class);
    }

    #[Test]
    public function nothing_is_sent_for_a_lead_confirmed_or_out_of_tries_while_queued(): void
    {
        Http::fake();

        $this->runJob($this->lead(['status' => LeadStatus::Synced]));
        $this->runJob($this->lead(['email' => 'b@x.com', 'phone' => null, 'status' => LeadStatus::Sent, 'attempt_count' => 3]));

        Http::assertNothingSent();
        $this->assertDatabaseCount('sync_attempts', 0);
    }
}
