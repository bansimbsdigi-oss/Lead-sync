<?php

namespace Tests\Feature;

use App\Enums\LeadEventType;
use App\Enums\LeadStatus;
use App\Filament\Pages\Auth\Login;
use App\Filament\Resources\Clients\Pages\ListClients;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Resources\LeadEvents\Pages\ListLeadEvents;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\Schemas\LeadNotice;
use App\Filament\Resources\WebhookLogs\Pages\ListWebhookLogs;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\LeadEvent;
use App\Models\User;
use App\Models\WebhookLog;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
        $this->travelTo('2026-12-20 10:00:00');
        config([
            'leadsync.wait_for_engageflow' => true,
            'leadsync.engageflow_max_wait_hours' => 24,
            'leadsync.wait_minutes' => [480, 480, 480],
            'leadsync.max_attempts' => 3,
            'leadsync.alerts.timezone' => 'UTC',
        ]);

        $this->client = Client::factory()->create();
    }

    /** @param  array<string, mixed>  $attributes */
    private function lead(array $attributes = [], ?Client $client = null): Lead
    {
        $client ??= $this->client;
        $page = LandingPage::factory()->for($client)->create();

        return Lead::factory()->for($page)->create(['client_id' => $client->id, ...$attributes]);
    }

    private function line(LeadEventType $type, ?Client $client = null): LeadEvent
    {
        $lead = $this->lead([], $client);
        LeadEvent::record($lead, $type, 'x');

        return LeadEvent::where('lead_id', $lead->id)->latest('id')->firstOrFail();
    }

    // --- C1 ---

    #[Test]
    public function sync_history_tab_numbers_follow_the_filters(): void
    {
        $other = Client::factory()->create();
        $this->line(LeadEventType::Sent);
        $this->line(LeadEventType::Sent, $other);
        $this->line(LeadEventType::Failed, $other);

        $page = Livewire::test(ListLeadEvents::class);

        // One request: all the badges from one grouped query.
        DB::enableQueryLog();
        $page->filterTable('client', $this->client->id);
        $counts = array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'group by'));
        DB::disableQueryLog();

        $badges = array_map(fn ($tab) => (int) $tab->getBadge(), $page->instance()->getCachedTabs());

        $this->assertSame(1, $badges['all']);
        $this->assertSame(1, $badges['sent']);
        $this->assertSame(0, $badges['failed']);
        $this->assertCount(1, $counts);
    }

    // --- C2 ---

    #[Test]
    public function a_sync_history_tab_and_the_event_filter_never_contradict(): void
    {
        $sent = $this->line(LeadEventType::Sent);
        $failed = $this->line(LeadEventType::Failed);

        Livewire::test(ListLeadEvents::class)
            ->filterTable('event', ['sent'])
            ->set('activeTab', 'failed')
            ->assertCanSeeTableRecords([$failed])
            ->assertCanNotSeeTableRecords([$sent])
            ->filterTable('event', ['sent'])
            ->assertSet('activeTab', 'all')
            ->assertCanSeeTableRecords([$sent])
            ->assertCanNotSeeTableRecords([$failed]);
    }

    // --- C3 ---

    #[Test]
    public function webhook_log_filters_are_not_remembered(): void
    {
        $log = WebhookLog::create(['source' => WebhookLog::SOURCE_LP, 'client_id' => $this->client->id, 'payload' => []]);

        Livewire::test(ListWebhookLogs::class)->filterTable('processed', true)->assertCanNotSeeTableRecords([$log]);

        $this->assertFalse(Livewire::test(ListWebhookLogs::class)->instance()->getTable()->persistsFiltersInSession());
        Livewire::test(ListWebhookLogs::class)->assertCanSeeTableRecords([$log]);
    }

    // --- C4 ---

    #[Test]
    public function release_hold_says_when_the_hold_goes_by_itself(): void
    {
        $tip = function (?string $reason): ?string {
            $client = Client::factory()->create(['pabbly_webhook_url' => null, 'hold_sends' => true, 'hold_reason' => $reason]);
            $client->forceFill(['hold_reason' => $reason])->saveQuietly();
            $table = Livewire::test(ListClients::class)->instance()->getTable();

            return $table->getAction('releaseHold')->record($client->fresh())->getTooltip();
        };

        $this->assertStringContainsString('released by itself', $tip(Client::NO_PABBLY_HOLD));
        $this->assertStringContainsString('Then press Release hold.', $tip(null));
        $this->assertStringContainsString('Then press Release hold.', $tip('EngageFlow is silent.'));
    }

    // --- C5 ---

    #[Test]
    public function every_spelling_of_an_account_shares_one_attempt_counter(): void
    {
        User::factory()->create(['username' => 'Sabhiadmin', 'email' => 'Boss@Example.com']);

        $key = Login::attemptKeys('Sabhiadmin', '1.1.1.1');

        foreach (['sabhiadmin', 'SABHIADMIN', 'boss@example.com', 'BOSS@EXAMPLE.COM'] as $spelling) {
            $this->assertSame($key, Login::attemptKeys($spelling, '1.1.1.1'), $spelling);
        }
    }

    // --- C6 ---

    #[Test]
    public function the_engageflow_secret_is_only_sent_to_the_page_on_request(): void
    {
        $secret = 'very-secret-value-12345678';
        $this->client->update(['engageflow_webhook_secret' => $secret]);

        $this->get("/admin/clients/{$this->client->id}")->assertOk()->assertSee('5678')->assertDontSee($secret);

        Livewire::test(ViewClient::class, ['record' => $this->client->id])
            ->assertDontSee($secret)
            ->mountAction(TestAction::make('showSecret')->schemaComponent('engageflow_secret', 'infolist'))
            ->assertMountedActionModalSee($secret);
    }

    // --- C7 ---

    /** @return array<string, array{string}> */
    public static function lists(): array
    {
        return collect(['leads', 'clients', 'landing-pages', 'sync-history', 'lead-fields', 'webhook-logs'])
            ->mapWithKeys(fn (string $path) => [$path => [$path]])->all();
    }

    #[Test]
    #[DataProvider('lists')]
    public function a_hand_edited_address_does_not_break_the_list(string $path): void
    {
        foreach (['search[]=x', 'search[a][b]=x', 'filters[received][from][]=x', 'filters[received][until][a]=x'] as $query) {
            $this->get("/admin/{$path}?{$query}")->assertOk();
        }
    }

    #[Test]
    public function a_list_as_a_column_search_is_ignored(): void
    {
        $lead = $this->lead(['name' => 'Asha']);

        Livewire::test(ListLeads::class)
            ->set('tableColumnSearches.name', ['x'])
            ->assertOk()
            ->assertCanSeeTableRecords([$lead]);
    }

    #[Test]
    public function normal_search_and_filters_still_work(): void
    {
        $asha = $this->lead(['name' => 'Asha', 'status' => LeadStatus::Failed]);
        $bina = $this->lead(['name' => 'Bina']);

        $this->get('/admin/leads?search=Asha&filters[status][values][0]=failed&filters[received][from]=2026-12-01')
            ->assertOk()->assertSee('Asha')->assertDontSee('Bina');

        Livewire::test(ListLeads::class)
            ->filterTable('status', ['failed'])
            ->assertCanSeeTableRecords([$asha])
            ->assertCanNotSeeTableRecords([$bina]);
    }

    // --- C8 ---

    #[Test]
    public function bulk_retry_stops_in_time_and_says_how_many_are_left(): void
    {
        WebhookLog::create(['source' => WebhookLog::SOURCE_ENGAGEFLOW, 'client_id' => $this->client->id, 'payload' => []]);
        $leads = collect(range(1, 3))->map(fn () => $this->lead(['status' => LeadStatus::Failed]));
        Lead::updated(fn () => $this->travel(21)->seconds());

        Livewire::test(ListLeads::class)->callTableBulkAction('retry', $leads)->assertNotified(
            Notification::make()->warning()->title('1 lead(s) queued for a retry')
                ->body('2 not retried yet, to keep the page from timing out: select them and retry again.'),
        );

        $this->assertSame(1, Lead::where('status', LeadStatus::Pending)->count());
    }

    #[Test]
    public function bulk_delete_stops_in_time_and_says_how_many_are_left(): void
    {
        $leads = collect(range(1, 3))->map(fn () => $this->lead(['status' => LeadStatus::Failed]));
        Lead::deleted(fn () => $this->travel(21)->seconds());

        Livewire::test(ListLeads::class)->callTableBulkAction('deleteLead', $leads)->assertNotified(
            Notification::make()->warning()->title('1 lead(s) deleted')
                ->body('2 not deleted yet, to keep the page from timing out: select them and delete again.'),
        );

        $this->assertSame(2, Lead::count());
    }

    // --- C10 ---

    private function notice(Lead $lead): string
    {
        return LeadNotice::text($lead->fresh()->load('client', 'syncAttempts'));
    }

    private function send(Lead $lead, int $attempt, ?string $error = null): void
    {
        $lead->syncAttempts()->create(['attempt_no' => $attempt, 'error' => $error, 'sent_at' => now()]);
        $lead->update(['status' => LeadStatus::Sent, 'attempt_count' => $attempt, 'next_check_at' => now()->addMinutes(480)]);
    }

    #[Test]
    public function the_notice_of_a_never_sent_lead_gives_the_latest_send_time(): void
    {
        config(['leadsync.engageflow_max_wait_hours' => 30]);
        $text = $this->notice($this->lead(['next_check_at' => now()]));

        $this->assertStringContainsString('It is sent to Pabbly when data arrives, or at Dec 21, 2026 16:00:00 at the latest (after 30 hours of waiting).', $text);
    }

    #[Test]
    public function the_notice_after_a_refused_send_gives_the_next_try(): void
    {
        $lead = $this->lead();
        $this->send($lead, 1, 'HTTP 500');

        $text = $this->notice($lead);

        $this->assertStringContainsString('Next check: Dec 20, 2026 18:00:00.', $text);
        $this->assertStringContainsString('it is sent to Pabbly again.', $text);
        $this->assertStringNotContainsString('EngageFlow data', $text);
    }

    #[Test]
    public function the_notice_after_an_accepted_send_gives_both_times(): void
    {
        $lead = $this->lead();
        $this->send($lead, 1);

        $this->assertStringContainsString(
            'it is sent to Pabbly again after Dec 20, 2026 18:00:00 once EngageFlow sends new data, or at Dec 21, 2026 18:00:00 at the latest (24 hours later).',
            $this->notice($lead),
        );

        $this->travel(9)->hours();

        $this->assertStringContainsString('it is sent to Pabbly again once EngageFlow sends new data, or at Dec 21, 2026 18:00:00', $this->notice($lead));
    }

    #[Test]
    public function the_notice_says_marked_failed_when_no_tries_are_left(): void
    {
        $lead = $this->lead();
        $this->send($lead, 3);

        $this->assertStringContainsString('it is marked Failed after', $this->notice($lead));
        $this->assertStringNotContainsString('sent to Pabbly again', $this->notice($lead));
    }

    #[Test]
    public function the_retry_texts_use_the_configured_wait(): void
    {
        config(['leadsync.engageflow_max_wait_hours' => 30]);
        $lead = $this->lead(['status' => LeadStatus::Failed]);

        Livewire::test(ListLeads::class)->callTableAction('retry', $lead)->assertNotified(
            Notification::make()->success()->title('Lead queued for a retry')
                ->body('The lead waits until EngageFlow data arrives for its client, or for 30 hours at most. No try is counted until then.'),
        );
    }

    #[Test]
    public function a_lead_with_nowhere_to_send_it_says_it_waits_for_an_address(): void
    {
        // The client has an address on one page only, so it is not on hold.
        $client = Client::factory()->create(['pabbly_webhook_url' => null]);
        LandingPage::factory()->for($client)->create(['pabbly_webhook_url' => 'https://example.com/hook']);
        $client->update(['hold_sends' => false]);
        $lead = $this->lead(['status' => LeadStatus::Failed], $client->fresh());

        Livewire::test(ListLeads::class)->callTableAction('retry', $lead)->assertNotified(
            Notification::make()->success()->title('Lead queued for a retry')
                ->body('No Pabbly webhook address is set: the lead waits until one is added. No try is counted until then.'),
        );

        $this->assertStringContainsString('It waits, and no try is counted, until one is added.', $this->notice($lead));
    }

    // --- C11 ---

    #[Test]
    public function the_client_page_names_the_landing_pages_without_an_address(): void
    {
        $client = Client::factory()->create(['pabbly_webhook_url' => null]);
        LandingPage::factory()->for($client)->create(['pabbly_webhook_url' => 'https://example.com/hook']);
        $view = fn () => Livewire::test(ViewClient::class, ['record' => $client->id]);

        $view()->assertDontSee('Some landing pages have no Pabbly address');

        foreach (range(1, 7) as $i) {
            LandingPage::factory()->for($client)->create(['name' => "Page {$i}", 'pabbly_webhook_url' => null]);
        }

        $view()->assertSee('Some landing pages have no Pabbly address')
            ->assertSee('Leads from these pages wait until an address is added: Page 1, Page 2, Page 3, Page 4, Page 5 and 2 more');

        $client->update(['pabbly_webhook_url' => 'https://example.com/client']);

        $view()->assertDontSee('Some landing pages have no Pabbly address');
    }
}
