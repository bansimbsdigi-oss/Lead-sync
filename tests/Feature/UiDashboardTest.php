<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Filament\Resources\Leads\LeadResource;
use App\Filament\Widgets\ClientsOverview;
use App\Filament\Widgets\LatestFailedLeads;
use App\Filament\Widgets\LeadActivityChart;
use App\Filament\Widgets\LeadStatsOverview;
use App\Filament\Widgets\SystemHealthOverview;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\SyncedTally;
use App\Models\User;
use App\Models\WebhookLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

class UiDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-20 12:00:00');
        $this->actingAs(User::factory()->create());
    }

    private function chartData(): array
    {
        $widget = new LeadActivityChart;

        return (new ReflectionMethod($widget, 'getData'))->invoke($widget);
    }

    private function log(string $source, string $at): void
    {
        $log = new WebhookLog(['source' => $source, 'payload' => []]);
        $log->created_at = $at;
        $log->save();
    }

    #[Test]
    public function every_widget_renders_without_data(): void
    {
        foreach ([LeadStatsOverview::class, SystemHealthOverview::class] as $widget) {
            Livewire::test($widget)->assertOk();
        }

        Livewire::test(ClientsOverview::class)->assertSee('No active clients');
        Livewire::test(LatestFailedLeads::class)->assertSee('No failed leads');
        Livewire::test(LeadActivityChart::class)->assertSee('No activity in the last 14 days');
        $this->assertSame([], $this->chartData());
    }

    #[Test]
    public function every_widget_renders_with_data(): void
    {
        $page = LandingPage::factory()->create();
        Lead::factory()->for($page)->create(['status' => LeadStatus::Failed, 'name' => 'Broken Lead']);
        SyncedTally::record($page->client_id);
        $this->log(WebhookLog::SOURCE_LP, '2026-12-20 01:00:00');

        foreach ([LeadStatsOverview::class, SystemHealthOverview::class] as $widget) {
            Livewire::test($widget)->assertOk();
        }

        Livewire::test(ClientsOverview::class)->assertSee($page->client->name);
        Livewire::test(LatestFailedLeads::class)->assertSee('Broken Lead');
        Livewire::test(LeadActivityChart::class)->assertSee('Last 14 days')->assertDontSee('No activity');
    }

    #[Test]
    public function the_chart_counts_utc_days_from_the_tallies_and_the_logs(): void
    {
        $client = Client::factory()->create();
        $other = Client::factory()->create();

        // Confirmed leads are deleted by default: no lead rows exist at all.
        foreach ([[$client, '2026-12-20'], [$client, '2026-12-19'], [$other, '2026-12-19'], [$client, '2026-12-07'], [$client, '2026-12-06']] as [$owner, $day]) {
            SyncedTally::create(['client_id' => $owner->id, 'day' => $day, 'count' => 2]);
        }

        $this->log(WebhookLog::SOURCE_LP, '2026-12-20 00:00:00');
        $this->log(WebhookLog::SOURCE_LP, '2026-12-19 23:59:59');
        $this->log(WebhookLog::SOURCE_LP, '2026-12-07 00:00:00');
        $this->log(WebhookLog::SOURCE_LP, '2026-12-06 23:59:59'); // too old
        $this->log(WebhookLog::SOURCE_ENGAGEFLOW, '2026-12-20 10:00:00'); // not a form

        $data = $this->chartData();

        $this->assertCount(14, $data['labels']);
        $this->assertSame(['Dec 7', 'Dec 20'], [$data['labels'][0], $data['labels'][13]]);
        $this->assertSame([1, ...array_fill(0, 11, 0), 1, 1], $data['datasets'][0]['data']);
        $this->assertSame([2, ...array_fill(0, 11, 0), 4, 2], $data['datasets'][1]['data']);
        $this->assertSame(0, Lead::count());
    }

    #[Test]
    public function the_chart_caches_plain_arrays_for_five_minutes(): void
    {
        $this->log(WebhookLog::SOURCE_LP, '2026-12-20 01:00:00');
        $this->chartData();

        $cached = Cache::get('leadsync:activity-chart:2026-12-20');
        $this->assertIsArray($cached);
        array_walk_recursive($cached, fn ($value) => $this->assertTrue(is_scalar($value)));

        $this->log(WebhookLog::SOURCE_LP, '2026-12-20 02:00:00');
        $this->assertSame(1, $this->chartData()['datasets'][0]['data'][13]);

        $this->travel(6)->minutes();
        $this->assertSame(2, $this->chartData()['datasets'][0]['data'][13]);
    }

    #[Test]
    public function stats_link_to_the_filtered_leads_and_show_the_synced_trend(): void
    {
        $client = Client::factory()->create();
        SyncedTally::create(['client_id' => $client->id, 'day' => '2026-12-18', 'count' => 3]);

        $this->assertSame([0, 0, 0, 0, 3, 0, 0], array_values(LeadActivityChart::confirmedPerDay(7)));

        $url = fn (string ...$statuses) => e(LeadResource::getUrl('index', ['filters' => ['status' => ['values' => $statuses]]]));

        Livewire::test(LeadStatsOverview::class)
            ->assertSeeHtml($url('pending', 'sent'))
            ->assertSeeHtml(e(LeadResource::getUrl('index', ['tab' => 'failed'])))
            ->assertSeeHtml(e(LeadResource::getUrl('index', ['tab' => 'invalid'])));
    }

    #[Test]
    public function only_the_five_newest_failed_leads_are_listed(): void
    {
        $page = LandingPage::factory()->create();

        $leads = collect(range(1, 6))->map(fn (int $i) => Lead::factory()->for($page)->create([
            'status' => LeadStatus::Failed, 'created_at' => now()->subHours(10 - $i),
        ]));
        $sent = Lead::factory()->for($page)->sent()->create();

        Livewire::test(LatestFailedLeads::class)
            ->assertCanSeeTableRecords($leads->slice(1)->reverse()->values(), inOrder: true)
            ->assertCanNotSeeTableRecords([$leads->first(), $sent])
            ->assertSeeHtml(LeadResource::getUrl('view', ['record' => $leads->last()]));
    }

    #[Test]
    public function the_dashboard_opens_with_and_without_data(): void
    {
        $this->get('/admin')->assertOk()->assertSee('css/admin.css?v=', false)->assertSee('images/logo.svg', false);

        Lead::factory()->create(['status' => LeadStatus::Failed]);

        $this->get('/admin')->assertOk();
    }
}
