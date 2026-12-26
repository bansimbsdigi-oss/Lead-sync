<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Models\Client;
use App\Models\EngageflowLead;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\SyncedTally;
use App\Models\WebhookLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Audit findings L1, L10, L11 and R3: what may confirm a lead. */
class AuditLogicMatchingTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'engageflow-secret';

    private Client $client;

    private LandingPage $page;

    private int $pabblyStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfSecond());
        config(['leadsync.delete_matched_leads' => true, 'leadsync.grace_minutes' => 0]);
        Http::fake(['*' => fn () => Http::response('ok', $this->pabblyStatus)]);
        $this->client = Client::factory()->create([
            'pabbly_webhook_url' => 'https://connect.pabbly.com/workflow/sendwebhookdata/x',
            'engageflow_webhook_secret' => self::SECRET,
        ]);
        $this->page = LandingPage::factory()->for($this->client)->create();
    }

    private function signUp(array $form = ['email' => 'a@x.com']): void
    {
        $this->postJson('/api/webhooks/lp/'.$this->page->lp_key, $form)->assertOk();
    }

    private function engageflowSends(array $data = [], string $event = 'contact.updated'): void
    {
        $this->withHeaders(['X-Webhook-Secret' => self::SECRET])
            ->postJson('/api/webhooks/engageflow/'.$this->client->client_key, [
                'event' => $event,
                'data' => ['id' => 'ef-1', 'email' => 'a@x.com', 'updated_at' => now()->toIso8601String(), ...$data],
            ])
            ->assertOk();
    }

    public static function graces(): array
    {
        return ['no grace' => [0], 'grace' => [5]];
    }

    #[Test]
    #[DataProvider('graces')]
    public function a_contact_from_before_the_sign_up_does_not_swallow_it(int $grace): void
    {
        config(['leadsync.grace_minutes' => $grace]);
        $this->engageflowSends();
        $this->travel(20)->minutes();

        $this->signUp();
        $this->travel($grace + 1)->minutes();
        $this->artisan('leads:reconcile');

        Http::assertSentCount(1);
        $this->assertSame(LeadStatus::Sent, Lead::sole()->status);
        $this->assertSame(0, SyncedTally::since(now()->subDay()));
    }

    #[Test]
    public function a_deleted_contact_no_longer_confirms_anything(): void
    {
        config(['leadsync.grace_minutes' => 5]);
        $this->engageflowSends(event: 'contact.created');
        $this->engageflowSends(event: 'contact.deleted');
        $this->assertSame(0, EngageflowLead::count());

        $this->signUp();

        $this->assertSame(LeadStatus::Pending, Lead::sole()->status);
    }

    #[Test]
    #[DataProvider('graces')]
    public function an_unsent_lead_of_a_held_client_is_not_confirmed_by_a_later_update(int $grace): void
    {
        config(['leadsync.grace_minutes' => $grace]);
        $this->client->update(['hold_sends' => true]);
        $this->signUp();
        $this->travel(20)->minutes();

        $this->engageflowSends();
        $this->assertSame(1, Lead::count());

        $this->client->update(['hold_sends' => false]);
        $this->artisan('leads:reconcile');
        Http::assertSentCount(1);
        $this->assertSame(LeadStatus::Sent, Lead::sole()->status);
    }

    #[Test]
    public function the_form_first_flow_still_confirms_without_sending(): void
    {
        config(['leadsync.grace_minutes' => 5]);
        $this->engageflowSends();
        $this->travel(5)->seconds();
        $this->signUp();

        Http::assertNothingSent();
        $this->assertSame(0, Lead::count());
    }

    #[Test]
    public function a_rejected_send_is_not_proof_of_arrival(): void
    {
        $this->pabblyStatus = 500;
        $this->signUp();
        $this->travel(3)->minutes(); // past early_webhook_seconds

        $this->engageflowSends();

        $this->assertSame(1, Lead::count());

        // Our lead id shows it did arrive.
        $this->engageflowSends(['custom_fields' => ['lead_ref' => (string) Lead::sole()->id]]);
        $this->assertSame(0, Lead::count());
    }

    #[Test]
    public function a_lead_ref_does_not_confirm_a_different_email(): void
    {
        $this->signUp();
        $id = Lead::sole()->id;

        $this->engageflowSends(['email' => 'other@x.com', 'custom_fields' => ['lead_ref' => (string) $id]]);

        $this->assertSame(LeadStatus::Sent, Lead::sole()->status);
        $this->assertStringContainsString("lead {$id} not confirmed: lead_ref", WebhookLog::latest('id')->first()->error);
        $this->artisan('leads:reconcile');
        $this->assertSame(1, Lead::count());
    }

    #[Test]
    public function one_contact_confirms_every_open_lead_of_that_person(): void
    {
        $this->signUp(['email' => 'a@x.com']);
        $this->signUp(['phone' => '919876543210']);
        $this->assertSame(2, Lead::count());

        $this->engageflowSends(['phone' => '919876543210']);

        $this->assertSame(0, Lead::count());
        $this->assertSame(2, SyncedTally::since(now()));
    }

    #[Test]
    public function a_phone_only_contact_does_not_confirm_a_whole_family(): void
    {
        $this->signUp(['email' => 'a@x.com', 'phone' => '919876543210']);
        $this->signUp(['email' => 'b@x.com', 'phone' => '919876543210']);

        $this->engageflowSends(['email' => null, 'phone' => '919876543210']);

        $this->assertSame(['b@x.com'], Lead::pluck('email')->all());
    }
}
