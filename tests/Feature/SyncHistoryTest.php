<?php

namespace Tests\Feature;

use App\Enums\LeadEventType;
use App\Enums\LeadStatus;
use App\Events\PabblyWebhookBroken;
use App\Filament\Resources\LeadEvents\Pages\ListLeadEvents;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Jobs\ProcessLpLead;
use App\Jobs\SendLeadToPabbly;
use App\Models\Client;
use App\Models\EngageflowLead;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\LeadEvent;
use App\Models\User;
use App\Models\WebhookLog;
use App\Services\LeadRetrier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class SyncHistoryTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private LandingPage $page;

    protected function setUp(): void
    {
        parent::setUp();
        config(['leadsync.grace_minutes' => 5]);
        Event::fake([PabblyWebhookBroken::class]);

        $this->client = Client::factory()->create();
        $this->page = LandingPage::factory()->for($this->client)->create();
    }

    private function lead(array $attributes = []): Lead
    {
        return Lead::factory()->for($this->page)->create(['client_id' => $this->client->id, ...$attributes]);
    }

    private function submit(array $payload): void
    {
        $log = WebhookLog::create([
            'source' => WebhookLog::SOURCE_LP, 'client_id' => $this->client->id,
            'landing_page_id' => $this->page->id, 'payload' => $payload,
        ]);

        app()->call([new ProcessLpLead($log->id), 'handle']);
    }

    /** @return list<string> */
    private function events(): array
    {
        return LeadEvent::orderBy('id')->get()->map(fn (LeadEvent $e) => $e->event->value)->all();
    }

    private function confirm(Lead $lead): void
    {
        $lead->markSynced(EngageflowLead::create([
            'client_id' => $this->client->id, 'engageflow_id' => 'ef-1', 'email' => $lead->email, 'received_at' => now(),
        ]));
    }

    #[Test]
    public function received_and_invalid_leads_are_listed(): void
    {
        $this->submit(['name' => 'Asha', 'email' => 'asha@example.com']);
        $this->submit(['name' => 'Nobody']);

        $this->assertSame(['received', 'invalid'], $this->events());
        $first = LeadEvent::oldest('id')->first();
        $this->assertSame(['Asha', 'asha@example.com', $this->client->id], [$first->name, $first->email, $first->client_id]);
    }

    #[Test]
    public function sends_and_a_crash_are_listed_without_secrets(): void
    {
        Http::fakeSequence()->push('ok', 200)->push('no', 500);
        $lead = $this->lead();

        dispatch_sync(new SendLeadToPabbly($lead->id));
        dispatch_sync(new SendLeadToPabbly($lead->id));
        (new SendLeadToPabbly($lead->id, 2))->failed(new RuntimeException('boom https://connect.pabbly.com/workflow/SECRET'));

        $this->assertSame(['sent', 'send_failed', 'send_failed'], $this->events());
        $details = LeadEvent::orderBy('id')->pluck('detail');
        $this->assertStringContainsString('Try 2: Pabbly rejected it (HTTP 500)', $details[1]);
        $this->assertStringNotContainsString('SECRET', $details->implode(' '));
    }

    #[Test]
    public function giving_up_and_retrying_are_listed(): void
    {
        $lead = $this->lead(['status' => LeadStatus::Sent, 'attempt_count' => 3, 'next_check_at' => now()->subMinute()]);

        $this->artisan('leads:reconcile')->assertSuccessful();
        $this->actingAs(User::factory()->create(['name' => 'Admin']));
        app(LeadRetrier::class)->retry($lead->fresh());

        $this->assertSame(['failed', 'retried'], $this->events());
        $this->assertSame('Retried by Admin', LeadEvent::latest('id')->first()->detail);
    }

    #[Test]
    public function a_kept_confirmed_lead_is_listed_as_synced(): void
    {
        $this->confirm($this->lead(['status' => LeadStatus::Sent]));

        $this->assertSame(['synced'], $this->events());
    }

    #[Test]
    public function the_history_outlives_a_lead_deleted_after_sync(): void
    {
        config(['leadsync.delete_matched_leads' => true]);
        $lead = $this->lead(['status' => LeadStatus::Sent]);

        $this->confirm($lead);

        $this->assertDatabaseCount('leads', 0);
        $this->assertSame(['synced', 'deleted'], $this->events());
        $event = LeadEvent::latest('id')->first();
        $this->assertSame([$lead->id, $lead->email, 'Deleted automatically after sync'], [$event->lead_id, $event->email, $event->detail]);
    }

    #[Test]
    public function deleting_by_hand_is_listed(): void
    {
        $this->actingAs(User::factory()->create(['name' => 'Admin']));
        $lead = $this->lead(['status' => LeadStatus::Failed]);

        Livewire::test(ListLeads::class)->callTableAction('deleteLead', $lead);

        $this->assertDatabaseCount('leads', 0);
        $this->assertSame(['deleted'], $this->events());
        $this->assertSame('Deleted by Admin', LeadEvent::sole()->detail);
    }

    #[Test]
    public function the_history_stays_when_a_client_is_deleted(): void
    {
        LeadEvent::record($this->lead(), LeadEventType::Received);

        $this->client->delete();

        $this->assertNull(LeadEvent::sole()->client_id);
    }

    #[Test]
    public function old_lines_are_pruned(): void
    {
        config(['leadsync.keep_lead_history_days' => 30]);
        $lead = $this->lead();
        $this->travel(-31)->days();
        LeadEvent::record($lead, LeadEventType::Received);
        $this->travelBack();
        LeadEvent::record($lead, LeadEventType::Sent);

        $this->artisan('model:prune')->assertSuccessful();

        $this->assertSame(['sent'], $this->events());
    }

    #[Test]
    public function guests_are_sent_to_the_login_page(): void
    {
        $this->get('/admin/sync-history')->assertRedirect('/admin/login');
    }

    #[Test]
    public function the_page_lists_filters_by_tab_searches_and_links_existing_leads(): void
    {
        $this->actingAs(User::factory()->create());
        $this->get('/admin/sync-history')->assertOk()->assertSee('No history to show');

        $lead = $this->lead(['name' => 'Asha', 'email' => 'asha@example.com']);
        $gone = $this->lead(['name' => 'Ben', 'email' => 'ben@example.org']);
        $lines = [];

        foreach (LeadEventType::cases() as $type) {
            LeadEvent::record($type === LeadEventType::Deleted ? $gone : $lead, $type);
            $lines[$type->value] = LeadEvent::latest('id')->first();
        }

        $gone->delete();

        $this->get('/admin/sync-history')->assertOk()
            ->assertSee('Sent to Pabbly')
            ->assertSee("/admin/leads/{$lead->id}")
            ->assertDontSee("/admin/leads/{$gone->id}\"", false);

        $component = Livewire::test(ListLeadEvents::class)->assertCanSeeTableRecords($lines);

        $tabs = [
            'received' => ['received', 'invalid'], 'sent' => ['sent'], 'synced' => ['synced'],
            'send_failed' => ['send_failed'], 'failed' => ['failed'], 'retried' => ['retried'], 'deleted' => ['deleted'],
        ];

        foreach ($tabs as $tab => $shown) {
            $component->set('activeTab', $tab)
                ->assertCanSeeTableRecords(array_intersect_key($lines, array_flip($shown)))
                ->assertCanNotSeeTableRecords(array_diff_key($lines, array_flip($shown)));
        }

        $component->set('activeTab', 'all')->searchTable('ben@example.org')
            ->assertCanSeeTableRecords([$lines['deleted']])
            ->assertCanNotSeeTableRecords([$lines['received']]);
    }
}
