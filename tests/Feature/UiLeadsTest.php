<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class UiLeadsTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private LandingPage $page;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = Client::factory()->create([
            'name' => 'Coach Ravi', 'pabbly_webhook_url' => 'https://connect.pabbly.com/workflow/SECRETPATH',
        ]);
        $this->page = LandingPage::factory()->for($this->client)->create();
        $this->actingAs(User::factory()->create());
    }

    private function lead(array $attributes = []): Lead
    {
        return Lead::factory()->for($this->page)->create(['client_id' => $this->client->id, ...$attributes]);
    }

    #[Test]
    public function the_list_loads_with_no_leads(): void
    {
        $this->get('/admin/leads')->assertOk()->assertSee('No leads to show');
        Livewire::test(ListLeads::class)->assertDontSee('Synced');
    }

    #[Test]
    public function the_list_and_view_load_with_every_status_and_a_deleted_page(): void
    {
        $leads = array_map(fn (LeadStatus $status) => $this->lead(['status' => $status]), LeadStatus::cases());
        $leads[] = $this->lead(['name' => null, 'email' => null, 'phone' => null, 'next_check_at' => null]);
        $this->page->delete();

        $this->get('/admin/leads')->assertOk();

        foreach ($leads as $lead) {
            $lead->refresh();
            $this->assertNull($lead->landing_page_id);
            $this->get("/admin/leads/{$lead->id}")->assertOk()->assertSee($lead->status->getDescription());
        }
    }

    #[Test]
    public function tabs_filter_the_list_and_count_in_one_query(): void
    {
        $pending = $this->lead();
        $sent = $this->lead(['status' => LeadStatus::Sent]);
        $failed = $this->lead(['status' => LeadStatus::Failed]);
        $invalid = $this->lead(['status' => LeadStatus::Invalid]);
        $all = [$pending, $sent, $failed, $invalid];

        DB::enableQueryLog();
        $component = Livewire::test(ListLeads::class)->assertCanSeeTableRecords($all);
        $grouped = array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'group by'));
        $this->assertCount(1, $grouped);
        DB::disableQueryLog();

        $tabs = $component->instance()->getCachedTabs();
        $this->assertSame(['all', 'waiting', 'sent', 'synced', 'failed', 'invalid'], array_keys($tabs));
        $this->assertEquals(
            ['all' => 4, 'waiting' => 1, 'sent' => 1, 'synced' => 0, 'failed' => 1, 'invalid' => 1],
            array_map(fn ($tab) => $tab->getBadge(), $tabs),
        );
        $this->assertFalse($tabs['synced']->isVisible());

        foreach (['waiting' => [$pending], 'sent' => [$sent], 'failed' => [$failed], 'invalid' => [$invalid]] as $tab => $shown) {
            $component->set('activeTab', $tab)
                ->assertCanSeeTableRecords($shown)
                ->assertCanNotSeeTableRecords(array_values(array_filter($all, fn (Lead $lead) => ! in_array($lead, $shown, true))));
        }
    }

    #[Test]
    public function the_synced_tab_appears_when_there_are_synced_leads(): void
    {
        $synced = $this->lead(['status' => LeadStatus::Synced]);
        $pending = $this->lead();

        $component = Livewire::test(ListLeads::class);
        $this->assertTrue($component->instance()->getCachedTabs()['synced']->isVisible());

        $component->set('activeTab', 'synced')
            ->assertCanSeeTableRecords([$synced])
            ->assertCanNotSeeTableRecords([$pending]);
    }

    #[Test]
    public function the_name_search_also_finds_by_email_and_the_email_column_is_hidden(): void
    {
        $asha = $this->lead(['name' => 'Asha', 'email' => 'asha@example.com']);
        $ben = $this->lead(['name' => 'Ben', 'email' => 'ben@example.org']);

        Livewire::test(ListLeads::class)
            ->assertTableColumnExists('email', fn ($column) => $column->isToggledHiddenByDefault())
            ->searchTable('example.org')
            ->assertCanSeeTableRecords([$ben])
            ->assertCanNotSeeTableRecords([$asha]);
    }

    #[Test]
    public function global_search_finds_by_name_email_and_phone_without_showing_secrets(): void
    {
        $lead = $this->lead([
            'name' => 'Meera Iyer', 'email' => 'meera@example.com', 'phone' => '919812345678',
            'raw_payload' => ['note' => 'RAWSECRET'],
        ]);

        foreach (['Meera', 'meera@example', '9198123'] as $search) {
            $results = LeadResource::getGlobalSearchResults($search);

            $this->assertCount(1, $results, $search);
            $result = $results->first();
            $this->assertSame('Meera Iyer', $result->title);
            $this->assertSame(['Client' => 'Coach Ravi', 'Status' => 'Waiting'], $result->details);
            $this->assertStringEndsWith("/admin/leads/{$lead->id}", $result->url);
            $this->assertStringNotContainsString('SECRET', json_encode([$result->details, $result->url]));
        }

        $lead->update(['name' => null]);
        $this->assertSame('meera@example.com', LeadResource::getGlobalSearchResultTitle($lead));
        $lead->update(['email' => null]);
        $this->assertSame('919812345678', LeadResource::getGlobalSearchResultTitle($lead));
        $this->assertCount(0, LeadResource::getGlobalSearchResults('RAWSECRET'));
    }

    #[Test]
    public function received_between_uses_whole_days_in_the_team_timezone(): void
    {
        config(['leadsync.alerts.timezone' => 'Asia/Kolkata']); // UTC+5:30

        // 1 Dec in India runs from 30 Nov 18:30 to 1 Dec 18:30 UTC.
        $before = $this->lead(['created_at' => '2026-11-30 18:29:59']);
        $first = $this->lead(['created_at' => '2026-11-30 18:30:00']);
        $last = $this->lead(['created_at' => '2026-12-01 18:29:59']);
        $after = $this->lead(['created_at' => '2026-12-01 18:30:00']);

        Livewire::test(ListLeads::class)
            ->filterTable('received', ['from' => '2026-12-01', 'until' => '2026-12-01'])
            ->assertCanSeeTableRecords([$first, $last])
            ->assertCanNotSeeTableRecords([$before, $after])
            ->assertSee('Received from Dec 1, 2026')
            ->assertSee('Received until Dec 1, 2026');

        Livewire::test(ListLeads::class)
            ->filterTable('received', ['from' => '2026-12-02', 'until' => null])
            ->assertCanSeeTableRecords([$after])
            ->assertCanNotSeeTableRecords([$before, $first, $last]);

        Livewire::test(ListLeads::class)
            ->filterTable('received', ['from' => null, 'until' => '2026-11-30'])
            ->assertCanSeeTableRecords([$before])
            ->assertCanNotSeeTableRecords([$first, $last, $after]);
    }

    #[Test]
    public function a_nonsense_date_in_the_address_is_ignored(): void
    {
        $this->lead();

        foreach (['nonsense', '2026-02-31'] as $value) {
            $this->get('/admin/leads?'.http_build_query(['filters' => ['received' => ['from' => $value]]]))->assertOk();
        }
    }

    #[Test]
    public function the_notice_says_what_happens_next_without_showing_addresses(): void
    {
        config(['leadsync.alerts.timezone' => 'UTC']);
        $this->travelTo('2026-12-20 10:00:00');

        $waiting = $this->lead(['next_check_at' => '2026-12-20 10:05:00']);
        Livewire::test(ViewLead::class, ['record' => $waiting->id])->assertSee('Next check: Dec 20, 2026 10:05:00.');

        $failed = $this->lead(['status' => LeadStatus::Failed, 'attempt_count' => 3]);
        $failed->syncAttempts()->create([
            'attempt_no' => 3, 'sent_at' => now(),
            'error' => 'Timed out for https://connect.pabbly.com/workflow/SECRETPATH',
        ]);
        Livewire::test(ViewLead::class, ['record' => $failed->id])
            ->assertSee('use Retry')
            ->assertSee('Last send: Timed out for connect.pabbly.com.')
            ->assertDontSee('SECRETPATH');

        $this->client->update(['hold_sends' => true]);
        Livewire::test(ViewLead::class, ['record' => $waiting->id])->assertSee('client is on hold')
            ->assertSee('until the hold is released');
    }

    #[Test]
    public function the_table_stops_refreshing_while_a_pop_up_is_open(): void
    {
        $lead = $this->lead(['status' => LeadStatus::Failed]);
        $component = Livewire::test(ListLeads::class);

        $this->assertSame('30s', $component->instance()->getTable()->getPollingInterval());

        $component->mountTableAction('retry', $lead);

        $this->assertNull($component->instance()->getTable()->getPollingInterval());
    }
}
