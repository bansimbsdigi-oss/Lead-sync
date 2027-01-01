<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\Login;
use App\Filament\Resources\Clients\Pages\CreateClient;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\Clients\Pages\ListClients;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Resources\Clients\Tables\ClientsTable;
use App\Filament\Support\InitialsAvatar;
use App\Filament\Support\WebhookUrl;
use App\Filament\Widgets\ClientsOverview;
use App\Filament\Widgets\SystemHealthOverview;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\User;
use App\Support\HostResolver;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Fixes from FRONTEND_AUDIT.md: clients, the Pabbly hold, sign-in, avatar. */
class FrontendAuditClientsTest extends TestCase
{
    use RefreshDatabase;

    private const PABBLY = 'https://connect.pabbly.com/workflow/sendwebhookdata/abc';

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create(['name' => 'Asha Rao']));
        $this->mock(HostResolver::class, fn ($mock) => $mock->shouldReceive('resolve')->andReturn(['52.1.2.3']));
    }

    private function withoutAddress(array $attributes = []): Client
    {
        return Client::factory()->create(['pabbly_webhook_url' => null, 'hold_sends' => true, 'hold_reason' => Client::NO_PABBLY_HOLD, ...$attributes]);
    }

    // --- Nowhere to send ----------------------------------------------------

    #[Test]
    public function a_hold_cannot_be_released_while_there_is_no_pabbly_address(): void
    {
        $client = $this->withoutAddress();

        Livewire::test(ListClients::class)
            ->assertActionDisabled(TestAction::make('releaseHold')->table($client));

        $this->assertTrue($client->fresh()->hold_sends);
    }

    #[Test]
    public function a_hold_can_be_released_once_a_landing_page_has_its_own_address(): void
    {
        $client = Client::factory()->create(['pabbly_webhook_url' => null, 'hold_sends' => true]);
        LandingPage::factory()->for($client)->create(['pabbly_webhook_url' => self::PABBLY]);

        Livewire::test(ListClients::class)
            ->callAction(TestAction::make('releaseHold')->table($client));

        $this->assertFalse($client->fresh()->hold_sends);
    }

    #[Test]
    public function clearing_the_pabbly_address_puts_the_client_on_hold(): void
    {
        $client = Client::factory()->create(['pabbly_webhook_url' => self::PABBLY]);

        Livewire::test(EditClient::class, ['record' => $client->getRouteKey()])
            ->fillForm(['pabbly_webhook_url' => ''])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Sends are on hold: no Pabbly webhook address');

        $this->assertTrue($client->fresh()->hold_sends);
        $this->assertSame(Client::NO_PABBLY_HOLD, $client->fresh()->hold_reason);
    }

    #[Test]
    public function the_hold_switch_cannot_be_turned_off_on_the_edit_page_without_an_address(): void
    {
        $client = $this->withoutAddress();

        Livewire::test(EditClient::class, ['record' => $client->getRouteKey()])
            ->fillForm(['hold_sends' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($client->fresh()->hold_sends);
    }

    #[Test]
    public function a_hold_switched_on_by_hand_at_creation_is_not_released_by_adding_the_address(): void
    {
        Livewire::test(CreateClient::class)
            ->fillForm(['name' => 'Careful Coach', 'hold_sends' => true])
            ->call('create')
            ->assertHasNoFormErrors();

        $client = Client::where('name', 'Careful Coach')->sole();
        $this->assertTrue($client->hold_sends);
        $this->assertNull($client->hold_reason);

        Livewire::test(EditClient::class, ['record' => $client->getRouteKey()])
            ->fillForm(['pabbly_webhook_url' => self::PABBLY])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($client->fresh()->hold_sends);
    }

    #[Test]
    public function a_landing_pages_own_address_releases_a_no_pabbly_hold(): void
    {
        $client = $this->withoutAddress();
        $other = Client::factory()->create(['hold_sends' => true, 'hold_reason' => 'EngageFlow confirmed nothing.']);

        LandingPage::factory()->for($client)->create(['pabbly_webhook_url' => self::PABBLY]);
        LandingPage::factory()->for($other)->create(['pabbly_webhook_url' => self::PABBLY]);

        $this->assertFalse($client->fresh()->hold_sends);
        $this->assertTrue($other->fresh()->hold_sends); // held for another reason: stays
    }

    #[Test]
    public function existing_clients_without_any_address_are_put_on_hold_by_the_migration(): void
    {
        $none = Client::factory()->create(['pabbly_webhook_url' => null]);
        $own = Client::factory()->create();
        $viaPage = Client::factory()->create(['pabbly_webhook_url' => null]);
        LandingPage::factory()->for($viaPage)->create(['pabbly_webhook_url' => self::PABBLY]);
        DB::table('clients')->update(['hold_sends' => false, 'hold_reason' => null]);

        (require database_path('migrations/2026_12_28_000001_hold_clients_without_pabbly_address.php'))->up();

        $this->assertTrue($none->fresh()->hold_sends);
        $this->assertSame(Client::NO_PABBLY_HOLD, $none->fresh()->hold_reason);
        $this->assertFalse($own->fresh()->hold_sends);
        $this->assertFalse($viaPage->fresh()->hold_sends);
    }

    #[Test]
    public function the_sends_badge_says_when_there_is_no_address_or_a_hold(): void
    {
        $none = Client::factory()->create(['name' => 'Nowhere Coach', 'pabbly_webhook_url' => null]);
        $held = Client::factory()->create(['name' => 'Held Coach', 'hold_sends' => true]);
        $fine = Client::factory()->create(['name' => 'Fine Coach']);

        $this->assertSame(['none', 'hold', 'sending'], [$none->sendsState(), $held->sendsState(), $fine->sendsState()]);

        Livewire::test(ListClients::class)->assertSee(['No Pabbly address', 'On hold', 'Sending']);
        Livewire::test(ClientsOverview::class)->assertSee(['No Pabbly address', 'On hold', 'Sending']);
        Livewire::test(ViewClient::class, ['record' => $none->getRouteKey()])->assertSee(ClientsTable::NO_ADDRESS);
    }

    #[Test]
    public function the_clients_list_makes_no_extra_queries_per_client(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test(ListClients::class)->assertOk();

            return count(DB::getQueryLog());
        };

        Client::factory()->create();
        $one = $count();
        Client::factory()->count(6)->create();

        $this->assertSame($one, $count());
    }

    // --- Small things -------------------------------------------------------

    #[Test]
    public function a_clients_name_is_saved_without_spaces_around_it(): void
    {
        Livewire::test(CreateClient::class)
            ->fillForm(['name' => '  ritu  ', 'pabbly_webhook_url' => self::PABBLY])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame('ritu', Client::sole()->name);
    }

    #[Test]
    public function an_alert_email_needs_a_channel(): void
    {
        Livewire::test(CreateClient::class)
            ->fillForm(['name' => 'Coach', 'notify_to' => 'coach@example.com', 'notify_channel' => null])
            ->call('create')
            ->assertHasFormErrors(['notify_channel']);
    }

    #[Test]
    public function a_warning_shows_when_the_panel_is_not_opened_on_app_url(): void
    {
        $client = Client::factory()->create();

        config(['app.url' => request()->getSchemeAndHttpHost()]);
        $this->assertFalse(WebhookUrl::differsFromThisSite());
        Livewire::test(ViewClient::class, ['record' => $client->getRouteKey()])->assertDontSee('Check the webhook addresses below');

        config(['app.url' => 'https://sync.example.com']);
        $this->assertTrue(WebhookUrl::differsFromThisSite());
        Livewire::test(ViewClient::class, ['record' => $client->getRouteKey()])->assertSee('Check the webhook addresses below');
    }

    #[Test]
    public function the_avatar_is_drawn_here_not_fetched_from_another_site(): void
    {
        $avatar = (new InitialsAvatar)->get(auth()->user());

        $this->assertStringStartsWith('data:image/svg+xml;base64,', $avatar);
        $this->assertStringContainsString('>AR<', base64_decode(substr($avatar, 26)));
        $this->get('/admin')->assertOk()->assertDontSee('ui-avatars.com');
    }

    #[Test]
    public function system_cards_with_words_are_marked_small_and_problem_cards_red(): void
    {
        Livewire::test(SystemHealthOverview::class)->assertSeeHtml('ls-stat-text')->assertSeeHtml('ls-stat-bad');
    }

    #[Test]
    public function wrong_tries_from_other_addresses_do_not_lock_the_owner_out_at_ten(): void
    {
        auth()->logout();
        User::factory()->create(['username' => 'teamadmin', 'password' => 'Right-pass-123']);

        $signIn = fn () => Livewire::test(Login::class)
            ->fillForm(['email' => 'teamadmin', 'password' => 'Right-pass-123'])
            ->call('authenticate');

        // Twelve wrong tries on this name from somewhere else: only the all-addresses counter moves.
        [, $anywhere] = Login::attemptKeys('teamadmin', '203.0.113.9');

        foreach (range(1, 12) as $try) {
            RateLimiter::hit($anywhere, 300);
        }

        $signIn();
        $this->assertAuthenticated();

        // ...but thirty do block the name, from any address.
        auth()->logout();

        foreach (range(1, 30) as $try) {
            RateLimiter::hit($anywhere, 300);
        }

        $signIn()->assertNotified();
        $this->assertGuest();
    }
}
