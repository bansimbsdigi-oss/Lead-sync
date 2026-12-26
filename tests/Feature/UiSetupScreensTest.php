<?php

namespace Tests\Feature;

use App\Filament\Resources\Clients\Pages\CreateClient;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\Clients\Pages\ListClients;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Resources\Clients\RelationManagers\LandingPagesRelationManager;
use App\Filament\Resources\LandingPages\Pages\ListLandingPages;
use App\Filament\Resources\LeadFields\Pages\ListLeadFields;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\LeadField;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class UiSetupScreensTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    #[Test]
    public function client_switches_set_a_fixed_value_and_only_the_fitting_action_shows(): void
    {
        $client = Client::factory()->create();
        $list = Livewire::test(ListClients::class);
        $action = fn (string $name) => TestAction::make($name)->table($client);

        $list->assertActionHidden($action('turnOn'))
            ->assertActionHidden($action('releaseHold'))
            ->callAction($action('turnOff'));
        $this->assertFalse($client->fresh()->is_active);

        $list->assertActionHidden($action('turnOff'))->callAction($action('turnOn'));
        $this->assertTrue($client->fresh()->is_active);

        $list->callAction($action('holdSends'));
        $this->assertTrue($client->fresh()->hold_sends);

        $client->update(['hold_reason' => 'Automatic: test']);
        $list->assertActionHidden($action('holdSends'))->callAction($action('releaseHold'));

        $client->refresh();
        $this->assertFalse($client->hold_sends);
        $this->assertNull($client->hold_reason);
        $this->assertNotNull($client->hold_released_at);
    }

    #[Test]
    public function a_hold_applied_while_the_pop_up_is_open_is_not_undone(): void
    {
        $client = Client::factory()->create();
        $list = Livewire::test(ListClients::class)->mountAction(TestAction::make('holdSends')->table($client));

        $client->update(['hold_sends' => true, 'hold_reason' => 'Automatic: test']);

        $list->callMountedAction();

        $this->assertTrue($client->fresh()->hold_sends);
        $this->assertSame('Automatic: test', $client->fresh()->hold_reason);
    }

    #[Test]
    public function client_filters(): void
    {
        $normal = Client::factory()->create();
        $off = Client::factory()->create(['is_active' => false]);
        $held = Client::factory()->create(['hold_sends' => true]);

        Livewire::test(ListClients::class)
            ->filterTable('is_active', false)
            ->assertCanSeeTableRecords([$off])->assertCanNotSeeTableRecords([$normal, $held])
            ->removeTableFilters()
            ->filterTable('hold_sends', true)
            ->assertCanSeeTableRecords([$held])->assertCanNotSeeTableRecords([$normal, $off]);
    }

    #[Test]
    public function the_client_page_says_when_it_is_held_or_off(): void
    {
        $client = Client::factory()->create();

        Livewire::test(ViewClient::class, ['record' => $client->id])
            ->assertDontSee('Pabbly sends are on hold')->assertDontSee('This client is turned off');

        $client->update(['hold_sends' => true, 'hold_reason' => 'Automatic: nothing confirmed', 'is_active' => false]);

        Livewire::test(ViewClient::class, ['record' => $client->id])
            ->assertSee('Pabbly sends are on hold')->assertSee('Automatic: nothing confirmed')->assertSee('This client is turned off');
    }

    #[Test]
    public function a_new_secret_needs_confirmation_only_when_editing(): void
    {
        $client = Client::factory()->create(['engageflow_webhook_secret' => 'old-secret']);
        $action = TestAction::make('generateSecret')->schemaComponent('engageflow_webhook_secret');

        $edit = Livewire::test(EditClient::class, ['record' => $client->id])
            ->mountAction($action)
            ->assertMountedActionModalSee('It only takes effect when you save')
            ->assertFormSet(['engageflow_webhook_secret' => 'old-secret'])
            ->callMountedAction();

        $this->assertNotSame('old-secret', $edit->get('data.engageflow_webhook_secret'));
        $this->assertSame('old-secret', $client->fresh()->engageflow_webhook_secret);

        $create = Livewire::test(CreateClient::class);
        $before = $create->get('data.engageflow_webhook_secret');
        $create->mountAction($action);

        $this->assertNotSame($before, $create->get('data.engageflow_webhook_secret'));
        $this->assertSame([], $create->get('mountedActions'));
    }

    #[Test]
    public function landing_page_switches_work_on_the_list_and_inside_a_client(): void
    {
        $page = LandingPage::factory()->create();
        $action = fn (string $name) => TestAction::make($name)->table($page);

        $screens = [
            Livewire::test(ListLandingPages::class),
            Livewire::test(LandingPagesRelationManager::class, ['ownerRecord' => $page->client, 'pageClass' => ViewClient::class]),
        ];

        foreach ($screens as $screen) {
            $screen->call('$refresh')
                ->assertActionHidden($action('turnOn'))
                ->mountAction($action('turnOff'))
                ->assertMountedActionModalSee('will refuse new leads')
                ->callMountedAction();
            $this->assertFalse($page->fresh()->is_active);

            $screen->assertActionHidden($action('turnOff'))->callAction($action('turnOn'));
            $this->assertTrue($page->fresh()->is_active);
        }
    }

    #[Test]
    public function landing_page_filters(): void
    {
        $byHand = LandingPage::factory()->create();
        $auto = LandingPage::factory()->create(['auto_created' => true]);
        $off = LandingPage::factory()->create(['is_active' => false]);

        Livewire::test(ListLandingPages::class)
            ->filterTable('is_active', false)
            ->assertCanSeeTableRecords([$off])->assertCanNotSeeTableRecords([$byHand, $auto])
            ->removeTableFilters()
            ->filterTable('auto_created', true)
            ->assertCanSeeTableRecords([$auto])->assertCanNotSeeTableRecords([$byHand, $off]);
    }

    #[Test]
    public function only_the_main_list_offers_a_new_page_button_when_empty(): void
    {
        Livewire::test(ListLandingPages::class)->assertSee('No landing pages yet')->assertSee('New landing page');

        Livewire::test(LandingPagesRelationManager::class, ['ownerRecord' => Client::factory()->create(), 'pageClass' => ViewClient::class])
            ->assertSee('No landing pages yet')->assertDontSee('New landing page');
    }

    #[Test]
    public function empty_lists_explain_themselves(): void
    {
        Livewire::test(ListClients::class)->assertSee('No clients yet');
        LeadField::query()->delete(); // the migration adds the common ones
        Livewire::test(ListLeadFields::class)->assertSee('No lead fields yet');
    }

    #[Test]
    public function setup_pages_open_with_and_without_data(): void
    {
        foreach (['/admin/clients', '/admin/clients/create', '/admin/landing-pages', '/admin/landing-pages/create', '/admin/lead-fields'] as $url) {
            $this->get($url)->assertOk();
        }

        $page = LandingPage::factory()->create(['field_mapping' => ['mob' => 'phone']]);
        LeadField::create(['key' => 'city', 'match_key' => 'city', 'label' => 'City']);

        $urls = ['/admin/clients', '/admin/clients/create', '/admin/landing-pages', '/admin/landing-pages/create', '/admin/lead-fields'];

        foreach (["clients/{$page->client_id}", "landing-pages/{$page->id}"] as $record) {
            array_push($urls, "/admin/{$record}", "/admin/{$record}/edit");
        }

        foreach ($urls as $url) {
            $this->get($url)->assertOk();
        }
    }
}
