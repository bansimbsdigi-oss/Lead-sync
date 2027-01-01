<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Filament\Resources\Clients\Pages\CreateClient;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\Clients\Pages\ListClients;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\User;
use App\Support\HostResolver;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ClientWithoutPabblyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
    }

    #[Test]
    public function a_client_can_be_created_without_a_pabbly_address_and_starts_on_hold(): void
    {
        Livewire::test(CreateClient::class)
            ->fillForm(['name' => 'New Coach'])
            ->call('create')
            ->assertHasNoFormErrors();

        $client = Client::where('name', 'New Coach')->sole();

        $this->assertNull($client->pabbly_webhook_url);
        $this->assertTrue($client->is_active);
        $this->assertTrue($client->hold_sends);
        $this->assertSame(Client::NO_PABBLY_HOLD, $client->hold_reason);
    }

    #[Test]
    public function a_client_created_with_a_pabbly_address_is_not_put_on_hold(): void
    {
        $this->mock(HostResolver::class, fn ($mock) => $mock->shouldReceive('resolve')->andReturn(['52.1.2.3']));

        Livewire::test(CreateClient::class)
            ->fillForm(['name' => 'Ready Coach', 'pabbly_webhook_url' => 'https://connect.pabbly.com/workflow/sendwebhookdata/abc'])
            ->call('create')
            ->assertHasNoFormErrors();

        $client = Client::where('name', 'Ready Coach')->sole();

        $this->assertFalse($client->hold_sends);
        $this->assertNull($client->hold_reason);
    }

    #[Test]
    public function adding_the_pabbly_address_later_releases_that_hold(): void
    {
        $this->mock(HostResolver::class, fn ($mock) => $mock->shouldReceive('resolve')->andReturn(['52.1.2.3']));
        $client = Client::factory()->create(['pabbly_webhook_url' => null, 'hold_sends' => true, 'hold_reason' => Client::NO_PABBLY_HOLD]);

        Livewire::test(EditClient::class, ['record' => $client->getRouteKey()])
            ->fillForm(['pabbly_webhook_url' => 'https://connect.pabbly.com/workflow/sendwebhookdata/abc'])
            ->call('save')
            ->assertHasNoFormErrors();

        $client->refresh();

        $this->assertSame('https://connect.pabbly.com/workflow/sendwebhookdata/abc', $client->pabbly_webhook_url);
        $this->assertFalse($client->hold_sends);
        $this->assertNull($client->hold_reason);
    }

    #[Test]
    public function a_hold_set_for_another_reason_stays_when_the_address_changes(): void
    {
        $this->mock(HostResolver::class, fn ($mock) => $mock->shouldReceive('resolve')->andReturn(['52.1.2.3']));
        $client = Client::factory()->create(['hold_sends' => true, 'hold_reason' => 'EngageFlow confirmed nothing.']);

        Livewire::test(EditClient::class, ['record' => $client->getRouteKey()])
            ->fillForm(['pabbly_webhook_url' => 'https://connect.pabbly.com/workflow/sendwebhookdata/new'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($client->fresh()->hold_sends);
    }

    #[Test]
    public function a_client_can_be_deleted_from_the_list(): void
    {
        $client = Client::factory()->create();
        $page = LandingPage::factory()->for($client)->create();
        Lead::factory()->for($client)->create(['landing_page_id' => $page->id, 'status' => LeadStatus::Failed]);

        Livewire::test(ListClients::class)
            ->callAction(TestAction::make('delete')->table($client), ['confirm_name' => $client->name]);

        $this->assertModelMissing($client);
        $this->assertSame(0, Lead::count());
    }

    #[Test]
    public function a_client_can_be_deleted_from_its_view_page(): void
    {
        $client = Client::factory()->create();

        Livewire::test(ViewClient::class, ['record' => $client->getRouteKey()])
            ->callAction('delete', ['confirm_name' => $client->name]);

        $this->assertModelMissing($client);
    }

    #[Test]
    public function an_active_client_with_waiting_leads_cannot_be_deleted_from_the_list(): void
    {
        $client = Client::factory()->create();
        Lead::factory()->for($client)->create(['status' => LeadStatus::Pending]);

        Livewire::test(ListClients::class)
            ->assertActionDisabled(TestAction::make('delete')->table($client));

        $this->assertModelExists($client);
    }

    #[Test]
    public function a_client_needs_its_name_typed_to_be_deleted_whether_it_is_on_or_off(): void
    {
        $active = Client::factory()->create(['name' => 'Busy Coach']);

        Livewire::test(ListClients::class)
            ->callAction(TestAction::make('delete')->table($active), ['confirm_name' => ''])
            ->assertHasFormErrors(['confirm_name']);

        $this->assertModelExists($active);

        $client = Client::factory()->create(['name' => 'Old Coach', 'is_active' => false]);

        Livewire::test(ListClients::class)
            ->callAction(TestAction::make('delete')->table($client), ['confirm_name' => 'Wrong'])
            ->assertHasFormErrors(['confirm_name']);

        $this->assertModelExists($client);

        Livewire::test(ListClients::class)
            ->callAction(TestAction::make('delete')->table($client), ['confirm_name' => 'Old Coach']);

        $this->assertModelMissing($client);
    }
}
