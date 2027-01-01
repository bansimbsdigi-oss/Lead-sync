<?php

namespace Tests\Feature;

use App\Enums\LeadEventType;
use App\Enums\LeadStatus;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Resources\LandingPages\Pages\ViewLandingPage;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Filament\Resources\WebhookLogs\Pages\ListWebhookLogs;
use App\Filament\Resources\WebhookLogs\Pages\ViewWebhookLog;
use App\Filament\Resources\WebhookLogs\WebhookLogResource;
use App\Filament\Widgets\LeadStatsOverview;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\LeadEvent;
use App\Models\User;
use App\Models\WebhookLog;
use Filament\Support\Enums\Width;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

class UiReviewFixesTest extends TestCase
{
    use RefreshDatabase;

    private LandingPage $page;

    protected function setUp(): void
    {
        parent::setUp();

        config(['leadsync.alerts.timezone' => 'Asia/Kolkata']); // UTC+5:30
        $this->travelTo('2026-12-20 12:00:00');
        $this->page = LandingPage::factory()->create();
        $this->actingAs(User::factory()->create());
    }

    private function lead(array $attributes = []): Lead
    {
        return Lead::factory()->for($this->page)->create(['client_id' => $this->page->client_id, ...$attributes]);
    }

    /** @return array<string, array{value: mixed, url: ?string}> keyed by the stat's label */
    private function stats(): array
    {
        $stats = (new ReflectionMethod(LeadStatsOverview::class, 'getStats'))->invoke(new LeadStatsOverview);

        return collect($stats)->mapWithKeys(fn ($stat) => [
            (string) $stat->getLabel() => ['value' => $stat->getValue(), 'url' => $stat->getUrl()],
        ])->all();
    }

    #[Test]
    public function each_dashboard_link_lists_exactly_what_its_stat_counts(): void
    {
        foreach (LeadStatus::cases() as $i => $status) {
            foreach (range(0, $i) as $ignored) {
                $this->lead(['status' => $status]);
            }
        }

        $this->lead(['status' => LeadStatus::Invalid, 'created_at' => now()->subDays(8)]);
        $stats = $this->stats();

        foreach (['In progress' => 3, 'Failed' => 4, 'Invalid (7 days)' => 5] as $label => $count) {
            $this->assertSame($count, $stats[$label]['value'], $label);
            parse_str((string) parse_url($stats[$label]['url'], PHP_URL_QUERY), $query);

            Livewire::withQueryParams($query)->test(ListLeads::class)->assertCountTableRecords($count);
        }
    }

    #[Test]
    public function a_status_filter_is_not_remembered_and_does_not_stay_on_another_tab(): void
    {
        $pending = $this->lead();
        $failed = $this->lead(['status' => LeadStatus::Failed]);

        Livewire::test(ListLeads::class)->filterTable('status', ['failed'])->assertCanNotSeeTableRecords([$pending]);

        Livewire::test(ListLeads::class)
            ->assertCanSeeTableRecords([$pending, $failed])
            ->set('activeTab', 'waiting')
            ->assertCanSeeTableRecords([$pending])
            ->assertCanNotSeeTableRecords([$failed]);

        Livewire::test(ListLeads::class)
            ->filterTable('status', ['failed'])
            ->set('activeTab', 'waiting')
            ->assertCanSeeTableRecords([$pending])
            ->assertCountTableRecords(1);
    }

    #[Test]
    public function leads_today_counts_the_teams_day(): void
    {
        config(['leadsync.delete_matched_leads' => false]);
        $this->travelTo('2026-12-19 18:29:59');
        LeadEvent::record($this->lead(), LeadEventType::Received);
        $this->travelTo('2026-12-19 18:30:00'); // 00:00 on the 20th in India
        LeadEvent::record($this->lead(), LeadEventType::Received);
        $this->travelTo('2026-12-20 12:00:00');

        $this->assertSame(1, $this->stats()['Leads today']['value']);
    }

    #[Test]
    public function the_lead_list_leaves_out_the_original_submission_and_actions_still_work(): void
    {
        $failed = $this->lead(['status' => LeadStatus::Failed, 'raw_payload' => ['note' => 'BIG']]);
        $invalid = $this->lead(['status' => LeadStatus::Invalid]);

        $list = Livewire::test(ListLeads::class);
        $this->assertArrayNotHasKey('raw_payload', $list->instance()->getTableRecords()->first()->getAttributes());

        $list->callTableAction('retry', $failed)->callTableAction('deleteLead', $invalid);

        $this->assertSame(LeadStatus::Pending, $failed->refresh()->status);
        $this->assertSame(['note' => 'BIG'], $failed->raw_payload);
        $this->assertModelMissing($invalid);
    }

    #[Test]
    public function needs_a_look_shows_the_webhooks_the_menu_badge_counts(): void
    {
        $log = function (array $attributes, string $at = '2026-12-20 11:59:00'): WebhookLog {
            $log = new WebhookLog(['source' => WebhookLog::SOURCE_LP, 'payload' => [], ...$attributes]);
            $log->created_at = $at;
            $log->updated_at = $at;
            $log->save();

            return $log;
        };

        $errored = $log(['error' => 'broke']);
        $givenUp = $log(['gave_up_at' => now()]);
        $stuck = $log([], '2026-12-20 09:00:00');
        $fresh = $log([]);
        $done = $log(['processed_at' => now(), 'error' => 'noted']);
        $old = $log(['error' => 'broke'], '2026-12-18 09:00:00');

        $this->assertSame('3', WebhookLogResource::getNavigationBadge());

        Livewire::test(ListWebhookLogs::class)
            ->set('activeTab', 'attention')
            ->assertCanSeeTableRecords([$errored, $givenUp, $stuck])
            ->assertCanNotSeeTableRecords([$fresh, $done, $old]);

        Livewire::test(ListWebhookLogs::class)
            ->filterTable('needs_a_look')
            ->assertCanSeeTableRecords([$errored, $givenUp, $stuck])
            ->assertCanNotSeeTableRecords([$fresh, $done, $old]);
    }

    #[Test]
    public function detail_pages_are_narrow(): void
    {
        $lead = $this->lead();
        $log = WebhookLog::create(['source' => WebhookLog::SOURCE_LP, 'payload' => []]);

        foreach ([[ViewLead::class, $lead->id], [ViewWebhookLog::class, $log->id]] as [$page, $id]) {
            $this->assertSame(Width::FiveExtraLarge, Livewire::test($page, ['record' => $id])->instance()->getMaxContentWidth());
        }
    }

    #[Test]
    public function the_view_pages_can_turn_off_and_on_and_hold_and_release(): void
    {
        $client = Client::factory()->create();

        Livewire::test(ViewClient::class, ['record' => $client->id])
            ->assertActionHidden('turnOn')->assertActionHidden('releaseHold')
            ->callAction('turnOff')->assertSee('This client is turned off')
            ->callAction('holdSends')->assertSee('Pabbly sends are on hold')
            ->callAction('turnOn')->assertDontSee('This client is turned off')
            ->callAction('releaseHold')->assertDontSee('Pabbly sends are on hold');

        $this->assertTrue($client->refresh()->is_active);
        $this->assertFalse($client->hold_sends);

        Livewire::test(ViewLandingPage::class, ['record' => $this->page->id])
            ->assertActionHidden('turnOn')
            ->callAction('turnOff')
            ->assertActionVisible('turnOn');

        $this->assertFalse($this->page->refresh()->is_active);
    }
}
