<?php

namespace Tests\Feature;

use App\Enums\LeadEventType;
use App\Filament\Resources\LandingPages\Pages\ListLandingPages;
use App\Filament\Resources\LeadEvents\Pages\ListLeadEvents;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\WebhookLogs\Pages\ListWebhookLogs;
use App\Filament\Support\PeriodFilter;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\LeadEvent;
use App\Models\User;
use App\Models\WebhookLog;
use Filament\Tables\Enums\FiltersLayout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Every list that mixes clients has a client picker above it. */
class ClientPickerTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{class-string}> */
    public static function lists(): array
    {
        return [
            'leads' => [ListLeads::class],
            'sync history' => [ListLeadEvents::class],
            'landing pages' => [ListLandingPages::class],
            'webhook logs' => [ListWebhookLogs::class],
        ];
    }

    #[Test]
    #[DataProvider('lists')]
    public function picking_a_client_lists_only_that_clients_records(string $list): void
    {
        $this->actingAs(User::factory()->create());

        [$mine, $theirs] = collect(['Asha Coaching', 'Bold Fitness'])->map(function (string $name) {
            $client = Client::factory()->create(['name' => $name]);
            $page = LandingPage::factory()->for($client)->create();
            $lead = Lead::factory()->for($page)->create(['client_id' => $client->id]);
            $event = LeadEvent::record($lead, LeadEventType::Received, 'Received');
            $log = WebhookLog::create(['source' => WebhookLog::SOURCE_LP, 'client_id' => $client->id, 'landing_page_id' => $page->id, 'payload' => ['email' => 'a@x.com']]);

            return [
                ListLeads::class => $lead,
                ListLeadEvents::class => $event ?? LeadEvent::where('lead_id', $lead->id)->latest('id')->first(),
                ListLandingPages::class => $page,
                ListWebhookLogs::class => $log,
                'client' => $client,
            ];
        })->all();

        $page = Livewire::test($list);

        $this->assertSame(FiltersLayout::AboveContent, $page->instance()->getTable()->getFiltersLayout());
        $this->assertFalse($page->instance()->getTable()->hasDeferredFilters());

        $page->assertCanSeeTableRecords([$mine[$list], $theirs[$list]])
            ->filterTable('client', $mine['client']->id)
            ->assertCanSeeTableRecords([$mine[$list]])
            ->assertCanNotSeeTableRecords([$theirs[$list]]);
    }

    #[Test]
    public function the_quick_date_buttons_list_only_that_period(): void
    {
        $this->actingAs(User::factory()->create());
        $this->travelTo('2026-12-29 12:00:00');

        $client = Client::factory()->create();
        $page = LandingPage::factory()->for($client)->create();
        $lead = fn (string $at) => Lead::factory()->for($page)->create(['client_id' => $client->id, 'created_at' => $at]);

        $today = $lead('2026-12-29 09:00:00');
        $yesterday = $lead('2026-12-28 09:00:00');
        $lastWeek = $lead('2026-12-24 09:00:00');
        $old = $lead('2026-03-01 09:00:00');

        $list = fn (string $range) => Livewire::test(ListLeads::class)
            ->set('tableFilters.period.range', $range);

        $list('all')->assertCanSeeTableRecords([$today, $yesterday, $lastWeek, $old]);
        $list('today')->assertCanSeeTableRecords([$today])->assertCanNotSeeTableRecords([$yesterday, $lastWeek, $old]);
        $list('yesterday')->assertCanSeeTableRecords([$yesterday])->assertCanNotSeeTableRecords([$today, $lastWeek, $old]);
        $list('7d')->assertCanSeeTableRecords([$today, $yesterday, $lastWeek])->assertCanNotSeeTableRecords([$old]);
        $list('6m')->assertCanSeeTableRecords([$today, $yesterday, $lastWeek])->assertCanNotSeeTableRecords([$old]);
        // Anything else, such as a made-up value in the address bar, lists everything.
        $list('nonsense')->assertCanSeeTableRecords([$today, $yesterday, $lastWeek, $old]);
    }

    #[Test]
    public function a_day_is_the_teams_day_not_the_servers(): void
    {
        config(['leadsync.alerts.timezone' => 'Asia/Kolkata']);
        // 01:00 on the 29th in Kolkata, still the 28th on the server.
        $this->travelTo(Carbon::parse('2026-12-28 19:30:00', 'UTC'));

        [$from, $until] = PeriodFilter::bounds('yesterday');

        // The 28th in Kolkata: it starts at 18:30 UTC the day before.
        $this->assertTrue($from->equalTo(Carbon::parse('2026-12-27 18:30:00', 'UTC')));
        $this->assertTrue($until->equalTo(Carbon::parse('2026-12-28 18:30:00', 'UTC')));
        $this->assertSame(config('app.timezone'), $from->timezoneName);
    }

    #[Test]
    #[DataProvider('lists')]
    public function the_search_box_sits_in_the_filter_row(string $list): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test($list)
            ->assertSeeHtml('ls-filter-search')
            ->assertSeeHtml('wire:model.live.debounce.500ms="tableSearch"');
    }
}
