<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Jobs\ProcessEngageflowLead;
use App\Models\Client;
use App\Models\EngageflowLead;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\WebhookLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EngageflowWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-secret-123';

    private Client $client;

    private LandingPage $page;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = Client::factory()->create(['engageflow_webhook_secret' => self::SECRET]);
        $this->page = LandingPage::factory()->for($this->client)->create();
    }

    private function url(?Client $client = null): string
    {
        return '/api/webhooks/engageflow/'.($client ?? $this->client)->client_key;
    }

    private function send(array $body, ?Client $client = null)
    {
        return $this->withHeaders(['X-Webhook-Secret' => self::SECRET])->postJson($this->url($client), $body);
    }

    private function lead(array $attributes = []): Lead
    {
        return Lead::factory()->for($this->page)->create(['client_id' => $this->client->id, 'status' => LeadStatus::Sent, ...$attributes]);
    }

    // --- Security -----------------------------------------------------------

    #[Test]
    public function unknown_clients_are_rejected_but_turned_off_clients_still_record_confirmations(): void
    {
        $this->postJson('/api/webhooks/engageflow/'.str_repeat('x', 40), ['id' => 1])->assertNotFound();

        $this->client->update(['is_active' => false]);
        $this->send(['id' => 1])->assertOk();
    }

    #[Test]
    public function a_wrong_or_missing_secret_is_rejected(): void
    {
        $this->postJson($this->url(), ['id' => 1])->assertUnauthorized();
        $this->withHeaders(['X-Webhook-Secret' => 'wrong'])->postJson($this->url(), ['id' => 1])->assertUnauthorized();
        $this->assertDatabaseCount('webhook_logs', 0);
    }

    #[Test]
    public function the_secret_can_come_as_header_query_or_hmac_signature(): void
    {
        $this->send(['id' => 1])->assertOk();
        $this->flushHeaders();
        $this->postJson($this->url().'?secret='.self::SECRET, ['id' => 2])->assertUnauthorized(); // off by default
        config(['leadsync.engageflow.allow_query_secret' => true]);
        $this->postJson($this->url().'?secret='.self::SECRET, ['id' => 2])->assertOk();

        $body = json_encode(['id' => 3, 'email' => 'a@x.com']);
        $signature = hash_hmac('sha256', $body, self::SECRET);

        $this->call('POST', $this->url(), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_ENGAGEFLOW_SIGNATURE' => 'sha256='.$signature,
        ], $body)->assertOk();

        $this->call('POST', $this->url(), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_ENGAGEFLOW_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body.'tampered', self::SECRET),
        ], $body)->assertUnauthorized();

        $this->assertSame(3, EngageflowLead::count());
    }

    #[Test]
    public function a_client_without_a_secret_is_accepted_unless_secrets_are_required(): void
    {
        $open = Client::factory()->create(['engageflow_webhook_secret' => null]);

        config(['leadsync.engageflow.require_secret' => false]);
        $this->postJson($this->url($open), ['id' => 1])->assertOk();

        config(['leadsync.engageflow.require_secret' => true]);
        $this->postJson($this->url($open), ['id' => 2])->assertUnauthorized();
    }

    #[Test]
    public function the_secret_is_not_saved_in_the_log(): void
    {
        Queue::fake();
        config(['leadsync.engageflow.allow_query_secret' => true]);
        $this->post($this->url().'?secret='.self::SECRET, ['id' => 'ef_1', 'email' => 'a@x.com'])->assertOk();

        $this->assertSame(['id' => 'ef_1', 'email' => 'a@x.com'], WebhookLog::sole()->payload);
        Queue::assertPushed(ProcessEngageflowLead::class);
    }

    #[Test]
    public function an_empty_body_is_rejected(): void
    {
        $this->send([])->assertStatus(422);
    }

    // --- Saving the local copy ---------------------------------------------

    #[Test]
    public function it_saves_a_clean_copy_of_the_engageflow_lead(): void
    {
        $this->send(['event' => 'lead.created', 'data' => ['id' => 'ef_1', 'name' => ' Ravi ', 'email' => 'A@X.com', 'phone' => '98765 43210']]);

        $ef = EngageflowLead::sole();
        $this->assertSame($this->client->id, $ef->client_id);
        $this->assertSame('ef_1', $ef->engageflow_id);
        $this->assertSame('Ravi', $ef->name);
        $this->assertSame('a@x.com', $ef->email);
        $this->assertSame('919876543210', $ef->phone);
        $this->assertNotNull(WebhookLog::sole()->processed_at);
    }

    #[Test]
    public function an_update_event_updates_the_same_row_and_keeps_known_details(): void
    {
        $this->send(['id' => 'ef_1', 'email' => 'a@x.com', 'phone' => '9876543210']);
        $this->send(['event' => 'lead.updated', 'id' => 'ef_1', 'name' => 'Ravi']);

        $ef = EngageflowLead::sole();
        $this->assertSame('Ravi', $ef->name);
        $this->assertSame('a@x.com', $ef->email);
        $this->assertSame('919876543210', $ef->phone);
    }

    #[Test]
    public function a_batch_saves_every_lead(): void
    {
        $this->send(['leads' => [['id' => 1, 'email' => 'a@x.com'], ['id' => 2, 'email' => 'b@x.com']]]);

        $this->assertSame(2, EngageflowLead::count());
    }

    #[Test]
    public function deleted_events_are_ignored(): void
    {
        $lead = $this->lead(['email' => 'a@x.com']);

        $this->send(['event' => 'lead.deleted', 'data' => ['id' => 'ef_1', 'email' => 'a@x.com']]);

        $this->assertDatabaseCount('engageflow_leads', 0);
        $this->assertSame(LeadStatus::Sent, $lead->fresh()->status);
        $this->assertStringContainsString('ignored event', WebhookLog::sole()->error);
    }

    #[Test]
    public function a_lead_without_an_id_gets_a_stable_stand_in_id(): void
    {
        $this->send(['email' => 'a@x.com']);
        $this->send(['email' => 'A@x.com', 'name' => 'Ravi']);

        $ef = EngageflowLead::sole();
        $this->assertStringStartsWith('noid:', $ef->engageflow_id);
        $this->assertSame('Ravi', $ef->name);
    }

    #[Test]
    public function the_same_engageflow_id_under_two_clients_is_two_rows(): void
    {
        $other = Client::factory()->create(['engageflow_webhook_secret' => self::SECRET]);

        $this->send(['id' => 'ef_1', 'email' => 'a@x.com']);
        $this->send(['id' => 'ef_1', 'email' => 'a@x.com'], $other);

        $this->assertSame(2, EngageflowLead::count());
    }

    // --- Confirming our leads ----------------------------------------------

    #[Test]
    public function it_confirms_a_sent_lead_by_lead_ref(): void
    {
        $lead = $this->lead(['email' => 'a@x.com']);

        $this->send(['data' => ['id' => 'ef_7', 'email' => 'a@x.com', 'custom_fields' => ['lead_ref' => (string) $lead->id]]]);

        $this->assertSame(LeadStatus::Synced, $lead->fresh()->status);
        $this->assertSame('ef_7', $lead->fresh()->engageflow_id);
        $this->assertNull($lead->fresh()->next_check_at);
    }

    #[Test]
    public function it_confirms_by_email_or_phone(): void
    {
        $byEmail = $this->lead(['email' => 'a@x.com']);
        $byPhone = $this->lead(['email' => 'b@x.com', 'phone' => '919876543210', 'status' => LeadStatus::Pending]);

        $this->send(['id' => 'ef_1', 'email' => 'A@x.com']);
        $this->send(['id' => 'ef_2', 'mobile' => '+91 98765 43210']);

        $this->assertSame(LeadStatus::Synced, $byEmail->fresh()->status);
        $this->assertSame(LeadStatus::Synced, $byPhone->fresh()->status);
    }

    #[Test]
    public function a_late_confirmation_recovers_a_failed_lead(): void
    {
        $lead = $this->lead(['email' => 'a@x.com', 'status' => LeadStatus::Failed, 'attempt_count' => 3]);

        $this->send(['id' => 'ef_1', 'email' => 'a@x.com']);

        $this->assertSame(LeadStatus::Synced, $lead->fresh()->status);
    }

    #[Test]
    public function it_never_confirms_another_clients_lead(): void
    {
        $otherClient = Client::factory()->create(['engageflow_webhook_secret' => self::SECRET]);
        $lead = $this->lead(['email' => 'a@x.com']);

        $this->send(['id' => 'ef_1', 'email' => 'a@x.com', 'lead_ref' => $lead->id], $otherClient);

        $this->assertSame(LeadStatus::Sent, $lead->fresh()->status);
    }

    #[Test]
    public function an_already_synced_lead_is_left_alone(): void
    {
        $lead = $this->lead(['email' => 'a@x.com', 'status' => LeadStatus::Synced, 'engageflow_id' => 'ef_old']);

        $this->send(['id' => 'ef_new', 'email' => 'a@x.com']);

        $this->assertSame('ef_old', $lead->fresh()->engageflow_id);
    }

    #[Test]
    public function engageflow_first_then_landing_page_still_matches(): void
    {
        $this->send(['id' => 'ef_1', 'email' => 'a@x.com']);

        $this->postJson('/api/webhooks/lp/'.$this->page->lp_key, ['email' => 'a@x.com'])->assertOk();

        $lead = Lead::sole();
        $this->assertSame(LeadStatus::Synced, $lead->status);
        $this->assertSame('ef_1', $lead->engageflow_id);
    }

    #[Test]
    public function the_job_does_nothing_when_run_twice(): void
    {
        Queue::fake();
        $this->send(['id' => 'ef_1', 'email' => 'a@x.com']);
        $logId = WebhookLog::sole()->id;

        app()->call([new ProcessEngageflowLead($logId), 'handle']);
        app()->call([new ProcessEngageflowLead($logId), 'handle']);

        $this->assertSame(1, EngageflowLead::count());
    }
}
