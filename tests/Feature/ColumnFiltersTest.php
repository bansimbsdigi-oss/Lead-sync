<?php

namespace Tests\Feature;

use App\Enums\LeadEventType;
use App\Filament\Resources\Clients\Pages\ListClients;
use App\Filament\Resources\LandingPages\Pages\ListLandingPages;
use App\Filament\Resources\LeadEvents\Pages\ListLeadEvents;
use App\Filament\Resources\LeadFields\Pages\ListLeadFields;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\WebhookLogs\Pages\ListWebhookLogs;
use App\Filament\Support\WebhookUrl;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\LeadEvent;
use App\Models\LeadField;
use App\Models\User;
use App\Models\WebhookLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The search box under each column header, and the filters for the columns without one. */
class ColumnFiltersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    /** @return array{Client, LandingPage, Lead} */
    private function records(string $clientName, string $pageName, array $lead): array
    {
        $client = Client::factory()->create(['name' => $clientName]);
        $page = LandingPage::factory()->for($client)->create(['name' => $pageName]);

        return [$client, $page, Lead::factory()->for($page)->create(['client_id' => $client->id, ...$lead])];
    }

    /** @return array{array{Client, LandingPage, Lead}, array{Client, LandingPage, Lead}} */
    private function twoLeads(): array
    {
        return [
            $this->records('Asha Coaching', 'Webinar', ['name' => 'Meera', 'email' => 'meera@example.com', 'phone' => '919876543210']),
            $this->records('Bold Fitness', 'Bootcamp', ['name' => 'Kiran', 'email' => 'kiran@example.org', 'phone' => '918888899999']),
        ];
    }

    private function assertColumnFinds(string $list, string $column, string $search, object $match, object $other): void
    {
        $page = Livewire::test($list);

        // A search on a column that is switched off does nothing, so switch them all on.
        $page->toggleAllTableColumns();

        $this->assertTrue($page->instance()->getTable()->getColumn($column)->isIndividuallySearchable(), $column);

        $page->searchTableColumns([$column => $search])
            ->assertCanSeeTableRecords([$match])
            ->assertCanNotSeeTableRecords([$other]);
    }

    #[Test]
    public function each_text_column_of_the_leads_list_has_its_own_search(): void
    {
        [[, , $meera], [, , $kiran]] = $this->twoLeads();

        foreach ([
            'name' => 'Meera',
            'email' => 'example.com',
            'phone' => '+91 98765-43210',
            'client.name' => 'Asha',
            'landingPage.name' => 'Webin',
        ] as $column => $search) {
            $this->assertColumnFinds(ListLeads::class, $column, $search, $meera, $kiran);
        }

        // Letters are no phone number: nothing, not everything.
        Livewire::test(ListLeads::class)
            ->searchTableColumns(['phone' => 'abc'])
            ->assertCanNotSeeTableRecords([$meera, $kiran]);
    }

    #[Test]
    public function the_sync_history_columns_and_event_filter_narrow_the_list(): void
    {
        [[, , $meera], [, , $kiran]] = $this->twoLeads();
        LeadEvent::query()->delete();
        LeadEvent::record($meera, LeadEventType::Received, 'Came from the form');
        LeadEvent::record($kiran, LeadEventType::Failed, 'Gave up');
        [$mine, $theirs] = LeadEvent::orderBy('id')->get()->all();

        foreach ([
            'name' => 'meera@',
            'phone' => '98765 43210',
            'client.name' => 'Asha',
            'landingPage.name' => 'Webinar',
            'detail' => 'form',
        ] as $column => $search) {
            $this->assertColumnFinds(ListLeadEvents::class, $column, $search, $mine, $theirs);
        }

        Livewire::test(ListLeadEvents::class)
            ->filterTable('event', [LeadEventType::Failed->value])
            ->assertCanSeeTableRecords([$theirs])
            ->assertCanNotSeeTableRecords([$mine]);
    }

    #[Test]
    public function the_landing_page_columns_have_their_own_search(): void
    {
        [[, $webinar], [, $bootcamp]] = $this->twoLeads();

        foreach ([
            'name' => 'Webin',
            'client.name' => 'Asha',
            'webhook_url' => WebhookUrl::make('webhooks.lp', $webinar->lp_key),
        ] as $column => $search) {
            $this->assertColumnFinds(ListLandingPages::class, $column, $search, $webinar, $bootcamp);
        }

        $this->assertColumnFinds(ListLandingPages::class, 'webhook_url', substr($webinar->lp_key, 0, 20), $webinar, $bootcamp);

        Livewire::test(ListLandingPages::class)
            ->searchTableColumns(['webhook_url' => '%'])
            ->assertCanNotSeeTableRecords([$webinar, $bootcamp]);
    }

    #[Test]
    public function the_webhook_log_columns_and_processed_filter_narrow_the_list(): void
    {
        [[$asha, $webinar], [$bold, $bootcamp]] = $this->twoLeads();
        $log = fn (Client $client, LandingPage $page, array $data) => WebhookLog::create([
            'source' => WebhookLog::SOURCE_LP, 'client_id' => $client->id, 'landing_page_id' => $page->id,
            'payload' => ['email' => 'a@x.com'], ...$data,
        ]);
        $mine = $log($asha, $webinar, ['error' => 'No email or phone', 'ip' => '10.1.1.1']);
        $theirs = $log($bold, $bootcamp, ['processed_at' => now(), 'ip' => '10.2.2.2']);

        foreach ([
            'client.name' => 'Asha',
            'landingPage.name' => 'Webinar',
            'error' => 'phone',
            'ip' => '10.1.',
        ] as $column => $search) {
            $this->assertColumnFinds(ListWebhookLogs::class, $column, $search, $mine, $theirs);
        }

        Livewire::test(ListWebhookLogs::class)
            ->filterTable('processed', true)
            ->assertCanSeeTableRecords([$theirs])
            ->assertCanNotSeeTableRecords([$mine])
            ->filterTable('processed', false)
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$theirs]);
    }

    #[Test]
    public function the_client_list_can_be_searched_by_name_and_filtered_by_creation_day(): void
    {
        $this->travelTo('2026-12-20 12:00:00');
        $asha = Client::factory()->create(['name' => 'Asha Coaching', 'created_at' => '2026-03-01 12:00:00']);
        $bold = Client::factory()->create(['name' => 'Bold Fitness']);

        $this->assertColumnFinds(ListClients::class, 'name', 'Asha', $asha, $bold);

        Livewire::test(ListClients::class)
            ->filterTable('received', ['from' => '2026-12-01'])
            ->assertCanSeeTableRecords([$bold])
            ->assertCanNotSeeTableRecords([$asha]);
    }

    #[Test]
    public function the_lead_field_list_has_column_searches_and_filters(): void
    {
        $this->travelTo('2026-12-20 12:00:00');
        $budget = LeadField::create(['key' => 'budget', 'match_key' => 'budget', 'label' => 'Spend']);
        $town = LeadField::create(['key' => 'town', 'match_key' => 'town', 'label' => 'Home City']);
        $old = LeadField::create(['key' => 'village', 'match_key' => 'village', 'label' => 'Village', 'merged_into_id' => $town->id]);
        $old->forceFill(['created_at' => '2026-03-01 12:00:00'])->save();

        $this->assertColumnFinds(ListLeadFields::class, 'label', 'Home', $town, $budget);
        $this->assertColumnFinds(ListLeadFields::class, 'key', 'budg', $budget, $town);

        Livewire::test(ListLeadFields::class)
            ->filterTable('merged', true)
            ->assertCanSeeTableRecords([$old])
            ->assertCanNotSeeTableRecords([$budget, $town]);

        Livewire::test(ListLeadFields::class)
            ->filterTable('received', ['from' => '2026-12-01'])
            ->assertCanSeeTableRecords([$budget, $town])
            ->assertCanNotSeeTableRecords([$old]);
    }

    #[Test]
    public function the_search_box_above_the_list_still_works(): void
    {
        [[, , $meera], [, , $kiran]] = $this->twoLeads();

        Livewire::test(ListLeads::class)
            ->searchTable('meera@example.com')
            ->assertCanSeeTableRecords([$meera])
            ->assertCanNotSeeTableRecords([$kiran]);
    }
}
