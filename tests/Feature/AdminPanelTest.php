<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Filament\Resources\Clients\Pages\CreateClient;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Resources\LandingPages\Pages\CreateLandingPage;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Models\Client;
use App\Models\EngageflowLead;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\User;
use App\Models\WebhookLog;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminPanelTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private LandingPage $page;

    private Lead $lead;

    private WebhookLog $log;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = Client::factory()->create(['name' => 'Coach Ravi', 'pabbly_webhook_url' => 'https://connect.pabbly.com/hook-a']);
        $this->page = LandingPage::factory()->for($this->client)->create(['name' => 'Free Webinar', 'field_mapping' => ['wa_no' => 'phone']]);
        $this->lead = Lead::factory()->for($this->page)->create([
            'client_id' => $this->client->id, 'status' => LeadStatus::Failed, 'attempt_count' => 3,
            'raw_payload' => ['email' => 'ravi@example.com'], 'engageflow_id' => null,
        ]);
        $this->lead->sources()->create(['landing_page_id' => $this->page->id, 'submitted_at' => now()]);
        $this->lead->syncAttempts()->create(['attempt_no' => 1, 'status_code' => 200, 'sent_at' => now()]);
        $this->log = WebhookLog::create([
            'source' => WebhookLog::SOURCE_LP, 'client_id' => $this->client->id, 'landing_page_id' => $this->page->id,
            'payload' => ['email' => 'ravi@example.com'], 'headers' => ['user-agent' => 'test'],
        ]);
        EngageflowLead::factory()->for($this->client)->create();

        $this->actingAs(User::factory()->create());
    }

    #[Test]
    public function guests_are_sent_to_the_login_page(): void
    {
        auth()->logout();

        $this->get('/admin')->assertRedirect('/admin/login');
        $this->get('/admin/leads')->assertRedirect('/admin/login');
    }

    #[Test]
    public function every_page_loads(): void
    {
        $urls = [
            '/admin',
            '/admin/clients', '/admin/clients/create', "/admin/clients/{$this->client->id}", "/admin/clients/{$this->client->id}/edit",
            '/admin/landing-pages', '/admin/landing-pages/create', "/admin/landing-pages/{$this->page->id}", "/admin/landing-pages/{$this->page->id}/edit",
            '/admin/leads', "/admin/leads/{$this->lead->id}",
            '/admin/webhook-logs', "/admin/webhook-logs/{$this->log->id}",
        ];

        foreach ($urls as $url) {
            $this->get($url)->assertOk();
        }
    }

    #[Test]
    public function leads_and_logs_cannot_be_created_or_edited_by_hand(): void
    {
        $this->get('/admin/leads/create')->assertNotFound();
        $this->get("/admin/leads/{$this->lead->id}/edit")->assertNotFound();
        $this->get("/admin/webhook-logs/{$this->log->id}/edit")->assertNotFound();
    }

    #[Test]
    public function the_pages_show_the_webhook_urls_to_copy(): void
    {
        $this->get("/admin/clients/{$this->client->id}")
            ->assertSee(route('webhooks.engageflow', $this->client->client_key));

        $this->get("/admin/landing-pages/{$this->page->id}")
            ->assertSee(route('webhooks.lp', $this->page->lp_key));
    }

    #[Test]
    public function secrets_are_not_shown_in_plain_text_on_view_pages(): void
    {
        $this->get("/admin/clients/{$this->client->id}")
            ->assertDontSee('https://connect.pabbly.com/hook-a')
            ->assertSee('••••••••');
    }

    #[Test]
    public function a_client_can_be_added_with_a_generated_secret(): void
    {
        Livewire::test(CreateClient::class)
            ->fillForm(['name' => 'New Coach', 'pabbly_webhook_url' => 'https://connect.pabbly.com/new'])
            ->call('create')
            ->assertHasNoFormErrors();

        $client = Client::where('name', 'New Coach')->sole();
        $this->assertSame('https://connect.pabbly.com/new', $client->pabbly_webhook_url);
        $this->assertSame(48, strlen($client->engageflow_webhook_secret));
        $this->assertSame(40, strlen($client->client_key));
    }

    #[Test]
    public function a_bad_pabbly_url_is_refused(): void
    {
        Livewire::test(CreateClient::class)
            ->fillForm(['name' => 'X', 'pabbly_webhook_url' => 'not a url'])
            ->call('create')
            ->assertHasFormErrors(['pabbly_webhook_url']);
    }

    #[Test]
    public function a_landing_page_mapping_must_point_to_known_fields(): void
    {
        Livewire::test(CreateLandingPage::class)
            ->fillForm(['client_id' => $this->client->id, 'name' => 'Bad', 'field_mapping' => ['mobile' => 'telephone']])
            ->call('create')
            ->assertHasFormErrors(['field_mapping']);

        Livewire::test(CreateLandingPage::class)
            ->fillForm(['client_id' => $this->client->id, 'name' => 'Good', 'field_mapping' => ['mobile' => 'phone']])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(['mobile' => 'phone'], LandingPage::where('name', 'Good')->sole()->field_mapping);
    }

    #[Test]
    public function a_failed_lead_can_be_retried(): void
    {
        $this->lead->update(['notified_at' => now()]);

        Livewire::test(ViewLead::class, ['record' => $this->lead->id])
            ->callAction('retry')
            ->assertNotified('Lead queued for a retry');

        $lead = $this->lead->fresh();
        $this->assertSame(LeadStatus::Pending, $lead->status);
        $this->assertSame(0, $lead->attempt_count);
        $this->assertNotNull($lead->next_check_at);
        $this->assertNull($lead->notified_at);
    }

    #[Test]
    public function synced_leads_have_no_retry_button(): void
    {
        $this->lead->update(['status' => LeadStatus::Synced]);

        Livewire::test(ViewLead::class, ['record' => $this->lead->id])
            ->assertActionHidden('retry');
    }

    #[Test]
    public function selected_leads_can_be_retried_together_skipping_synced_ones(): void
    {
        $synced = Lead::factory()->for($this->page)->create(['client_id' => $this->client->id, 'status' => LeadStatus::Synced]);

        Livewire::test(ListLeads::class)
            ->selectTableRecords([$this->lead->id, $synced->id])
            ->callAction(TestAction::make('retry')->table()->bulk())
            ->assertNotified('1 lead(s) queued for a retry');

        $this->assertSame(LeadStatus::Pending, $this->lead->fresh()->status);
        $this->assertSame(LeadStatus::Synced, $synced->fresh()->status);
    }

    #[Test]
    public function the_leads_list_can_be_filtered_by_status(): void
    {
        $synced = Lead::factory()->for($this->page)->create(['client_id' => $this->client->id, 'status' => LeadStatus::Synced]);

        Livewire::test(ListLeads::class)
            ->filterTable('status', [LeadStatus::Failed->value])
            ->assertCanSeeTableRecords([$this->lead])
            ->assertCanNotSeeTableRecords([$synced]);
    }

    #[Test]
    public function a_test_lead_can_be_sent_to_pabbly(): void
    {
        Http::fake(['*' => Http::response('OK', 200)]);

        Livewire::test(ViewClient::class, ['record' => $this->client->id])
            ->callAction('sendTestLead')
            ->assertNotified('Pabbly accepted the test lead');

        Http::assertSent(fn (Request $r) => $r->url() === 'https://connect.pabbly.com/hook-a'
            && $r['test'] === true && $r['name'] === 'Lead Sync Test');
    }

    #[Test]
    public function a_failing_test_lead_says_why(): void
    {
        Http::fake(['*' => Http::response('Not found', 404)]);

        Livewire::test(ViewClient::class, ['record' => $this->client->id])
            ->callAction('sendTestLead')
            ->assertNotified('The test lead was not accepted');
    }
}
