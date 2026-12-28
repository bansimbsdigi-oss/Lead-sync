<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Filament\Pages\Auth\Login;
use App\Filament\Resources\Clients\Pages\CreateClient;
use App\Filament\Resources\Clients\Pages\EditClient;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Resources\Clients\RelationManagers\LandingPagesRelationManager;
use App\Filament\Resources\LandingPages\Pages\CreateLandingPage;
use App\Filament\Resources\LandingPages\Pages\EditLandingPage;
use App\Filament\Resources\LandingPages\Pages\ViewLandingPage;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Filament\Widgets\LeadStatsOverview;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\SyncedTally;
use App\Models\User;
use App\Rules\SafeWebhookUrl;
use Database\Seeders\AdminUserSeeder;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class AdminFixesTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = Client::factory()->create();
        $this->actingAs(User::factory()->create());
    }

    /** The field mapping as the browser sends it: a list of rows. */
    private function rows(array ...$pairs): array
    {
        return array_map(fn (array $pair) => ['key' => $pair[0], 'value' => $pair[1]], $pairs);
    }

    private function page(array $attributes = []): LandingPage
    {
        return LandingPage::factory()->for($this->client)->create($attributes);
    }

    #[Test]
    public function a_page_can_be_created_with_the_mapping_rows_a_browser_sends(): void
    {
        Livewire::test(CreateLandingPage::class)
            ->fillForm(['client_id' => $this->client->id, 'name' => 'Rows'])
            ->set('data.field_mapping', $this->rows(['mobile', 'phone'], ['contact.mail', 'email'], ['', '']))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(['mobile' => 'phone', 'contact.mail' => 'email'], LandingPage::where('name', 'Rows')->sole()->field_mapping);
    }

    #[Test]
    public function a_page_with_a_mapping_can_be_edited(): void
    {
        $page = $this->page(['field_mapping' => ['wa_no' => 'phone']]);

        Livewire::test(EditLandingPage::class, ['record' => $page->id])
            ->fillForm(['name' => 'Renamed'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['Renamed', ['wa_no' => 'phone']], [$page->fresh()->name, $page->fresh()->field_mapping]);
    }

    #[Test]
    public function mapping_rows_with_an_unknown_target_are_refused(): void
    {
        foreach ([['mobile', 'telephone'], ['mobile', '']] as $row) {
            Livewire::test(CreateLandingPage::class)
                ->fillForm(['client_id' => $this->client->id, 'name' => 'Bad'])
                ->set('data.field_mapping', $this->rows($row))
                ->call('create')
                ->assertHasFormErrors(['field_mapping']);
        }
    }

    #[Test]
    public function the_clients_page_list_accepts_mapping_rows(): void
    {
        $page = $this->page(['field_mapping' => ['wa_no' => 'phone']]);
        $list = ['ownerRecord' => $this->client, 'pageClass' => ViewClient::class];

        Livewire::test(LandingPagesRelationManager::class, $list)
            ->mountAction(TestAction::make('edit')->table($page))
            ->set('mountedActions.0.data.name', 'Renamed')
            ->callMountedAction()
            ->assertHasNoFormErrors();

        Livewire::test(LandingPagesRelationManager::class, $list)
            ->mountAction(TestAction::make('create')->table())
            ->set('mountedActions.0.data.name', 'Added')
            ->set('mountedActions.0.data.field_mapping', $this->rows(['mobile', 'phone']))
            ->callMountedAction()
            ->assertHasNoFormErrors();

        $this->assertSame('Renamed', $page->fresh()->name);
        $this->assertSame(['mobile' => 'phone'], $this->client->landingPages()->where('name', 'Added')->sole()->field_mapping);
    }

    #[Test]
    public function a_pages_client_cannot_be_changed(): void
    {
        $page = $this->page();
        $other = Client::factory()->create();

        Livewire::test(EditLandingPage::class, ['record' => $page->id])
            ->assertFormFieldIsDisabled('client_id')
            ->set('data.client_id', $other->id)
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($this->client->id, $page->fresh()->client_id);
    }

    #[Test]
    public function the_page_address_must_be_a_web_address_of_sensible_length(): void
    {
        foreach (['ftp://coach.com/x', 'https://coach.com/'.str_repeat('a', 2040)] as $url) {
            Livewire::test(CreateLandingPage::class)
                ->fillForm(['client_id' => $this->client->id, 'name' => 'X', 'url' => $url])
                ->call('create')
                ->assertHasFormErrors(['url']);
        }
    }

    #[Test]
    public function only_web_addresses_are_shown_as_links(): void
    {
        $bad = $this->page(['url' => 'javascript://evil.com/%0aalert(1)']);
        $good = $this->page(['url' => 'https://coach.com/webinar']);

        Livewire::test(ViewLandingPage::class, ['record' => $bad->id])
            ->assertSee('javascript://evil.com')
            ->assertDontSeeHtml('href="javascript:');

        Livewire::test(ViewLandingPage::class, ['record' => $good->id])
            ->assertSeeHtml('href="https://coach.com/webinar"');
    }

    #[Test]
    public function leads_today_does_not_fall_when_a_lead_is_confirmed_and_deleted(): void
    {
        config(['leadsync.delete_matched_leads' => true]);
        Lead::factory()->for($this->page())->create(['client_id' => $this->client->id]);
        SyncedTally::record($this->client->id);
        SyncedTally::record($this->client->id);

        Livewire::test(LeadStatsOverview::class)->assertSeeInOrder(['Leads today', '3', 'Waiting']);

        config(['leadsync.delete_matched_leads' => false]); // kept leads are not counted twice

        Livewire::test(LeadStatsOverview::class)->assertSeeInOrder(['Leads today', '1', 'Waiting']);
    }

    #[Test]
    public function a_page_shows_no_synced_count_when_confirmed_leads_are_deleted(): void
    {
        config(['leadsync.delete_matched_leads' => true]);
        $page = $this->page();

        Livewire::test(ViewLandingPage::class, ['record' => $page->id])
            ->assertSee('Leads not yet confirmed')
            ->assertDontSee('Synced');
    }

    #[Test]
    public function saving_an_old_form_keeps_a_hold_applied_meanwhile(): void
    {
        $form = Livewire::test(EditClient::class, ['record' => $this->client->id]);

        $this->client->update(['hold_sends' => true, 'hold_reason' => 'Automatic: test']);

        $form->fillForm(['name' => 'Renamed'])->call('save')->assertHasNoFormErrors()
            ->assertFormSet(['hold_sends' => true]);

        $client = $this->client->fresh();
        $this->assertSame(['Renamed', true, 'Automatic: test'], [$client->name, $client->hold_sends, $client->hold_reason]);

        // Now that the form shows the hold, turning it off there releases it.
        $form->fillForm(['hold_sends' => false])->call('save')->assertHasNoFormErrors();

        $this->assertFalse($this->client->fresh()->hold_sends);
        $this->assertNotNull($this->client->fresh()->hold_released_at);
    }

    #[Test]
    public function saving_an_old_form_does_not_switch_a_client_back_on(): void
    {
        $form = Livewire::test(EditClient::class, ['record' => $this->client->id]);

        $this->client->update(['is_active' => false]);

        $form->fillForm(['name' => 'Renamed'])->call('save')->assertHasNoFormErrors()
            ->assertFormSet(['is_active' => false]);
        $this->assertSame(['Renamed', false], [$this->client->fresh()->name, $this->client->fresh()->is_active]);

        // Changing it in the form still works.
        $form->fillForm(['is_active' => true])->call('save')->assertHasNoFormErrors();
        $this->assertTrue($this->client->fresh()->is_active);
    }

    #[Test]
    public function a_mistyped_alert_timezone_does_not_break_admin_pages(): void
    {
        config(['leadsync.alerts.timezone' => 'Asia/Kolkatta']);
        $lead = Lead::factory()->for($this->page())->create([
            'client_id' => $this->client->id, 'created_at' => '2026-12-22 20:00:00',
        ]);

        Livewire::test(ViewLead::class, ['record' => $lead->id])->assertSee('Dec 22, 2026 20:00:00');
        $this->get('/admin/leads')->assertOk();
    }

    #[Test]
    public function the_release_time_is_set_only_when_a_hold_ends(): void
    {
        $this->client->update(['name' => 'Never held']);
        $this->client->update(['hold_sends' => true]);
        $this->assertNull($this->client->fresh()->hold_released_at);

        $this->client->update(['hold_sends' => false]);
        $released = $this->client->fresh()->hold_released_at;
        $this->assertNotNull($released);

        $this->travel(1)->hours();
        $this->client->update(['name' => 'Again']);
        $this->assertEquals($released, $this->client->fresh()->hold_released_at);
    }

    public static function unsafeUrls(): array
    {
        return array_map(fn (string $url) => [$url], [
            'http://connect.pabbly.com/x', 'ftp://connect.pabbly.com/x', 'https://localhost/x', 'https://localhost./x',
            'https://app.localhost/x', 'https://127.0.0.1/x', 'https://127.1/x', 'https://0x7f.0.0.1/x', 'https://2130706433/x',
            'https://10.0.0.5/x', 'https://192.168.1.1/x', 'https://169.254.169.254/x', 'https://100.64.0.1/x',
            'https://[::1]/x', 'https://[::ffff:127.0.0.1]/x', 'https://intranet/x', 'https://db.internal/x',
        ]);
    }

    #[Test]
    #[DataProvider('unsafeUrls')]
    public function unsafe_webhook_addresses_are_refused(string $url): void
    {
        $this->assertTrue(Validator::make(['url' => $url], ['url' => new SafeWebhookUrl])->fails());
    }

    #[Test]
    public function public_https_webhook_addresses_are_accepted(): void
    {
        foreach (['https://connect.pabbly.com/workflow/x', 'https://8.8.8.8/x'] as $url) {
            $this->assertTrue(Validator::make(['url' => $url], ['url' => new SafeWebhookUrl])->passes(), $url);
        }
    }

    #[Test]
    public function the_forms_check_new_webhook_addresses_but_keep_saved_ones(): void
    {
        Livewire::test(CreateClient::class)
            ->fillForm(['name' => 'X', 'pabbly_webhook_url' => 'http://127.0.0.1/x'])
            ->call('create')
            ->assertHasFormErrors(['pabbly_webhook_url']);

        Livewire::test(CreateLandingPage::class)
            ->fillForm(['client_id' => $this->client->id, 'name' => 'X', 'pabbly_webhook_url' => 'https://localhost/x'])
            ->call('create')
            ->assertHasFormErrors(['pabbly_webhook_url']);

        $this->client->update(['pabbly_webhook_url' => 'http://old.example.com/hook']);
        $page = $this->page(['pabbly_webhook_url' => 'http://old.example.com/page']);

        Livewire::test(EditClient::class, ['record' => $this->client->id])
            ->fillForm(['name' => 'Renamed'])->call('save')->assertHasNoFormErrors();
        Livewire::test(EditLandingPage::class, ['record' => $page->id])
            ->fillForm(['name' => 'Renamed'])->call('save')->assertHasNoFormErrors();

        $this->assertSame('http://old.example.com/hook', $this->client->fresh()->pabbly_webhook_url);
        $this->assertSame('http://old.example.com/page', $page->fresh()->pabbly_webhook_url);
    }

    #[Test]
    public function a_username_containing_an_at_sign_can_sign_in(): void
    {
        auth()->logout();
        User::factory()->create(['username' => 'team@admin', 'password' => 'Right-pass-123']);

        Livewire::test(Login::class)
            ->fillForm(['email' => 'team@admin', 'password' => 'Right-pass-123'])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        $this->assertAuthenticated();
    }

    #[Test]
    public function capital_letters_in_the_username_or_email_do_not_matter_when_signing_in(): void
    {
        auth()->logout();
        $user = User::factory()->create(['username' => 'Sabhiadmin', 'email' => 'Boss@Example.com', 'password' => 'Right-pass-123']);

        foreach (['sabhiadmin', 'SABHIADMIN', 'boss@example.com'] as $login) {
            Livewire::test(Login::class)
                ->fillForm(['email' => $login, 'password' => 'Right-pass-123'])
                ->call('authenticate')
                ->assertHasNoFormErrors();

            $this->assertAuthenticatedAs($user);
            auth()->logout();
        }

        Livewire::test(Login::class)
            ->fillForm(['email' => 'sabhiadmin', 'password' => 'wrong'])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);
    }

    #[Test]
    public function sign_in_attempts_are_limited_per_name_whatever_the_address(): void
    {
        auth()->logout();
        User::factory()->create(['username' => 'teamadmin', 'password' => 'Right-pass-123']);

        $attempt = function (string $password) {
            // As if each try came from a new address: forget Filament's per-address count.
            RateLimiter::clear('livewire-rate-limiter:'.sha1(Login::class.'|authenticate|'.request()->ip()));

            return Livewire::test(Login::class)
                ->fillForm(['email' => 'teamadmin', 'password' => $password])
                ->call('authenticate');
        };

        foreach (range(1, 10) as $try) {
            $attempt('wrong')->assertHasFormErrors(['email']);
        }

        $attempt('Right-pass-123')->assertNotified();
        $this->assertGuest();

        $this->travel(6)->minutes();
        $attempt('Right-pass-123');
        $this->assertAuthenticated();
    }

    #[Test]
    public function times_are_shown_in_the_configured_timezone(): void
    {
        config(['leadsync.alerts.timezone' => 'Asia/Kolkata']);
        $lead = Lead::factory()->for($this->page())->create([
            'client_id' => $this->client->id, 'created_at' => '2026-12-22 20:00:00',
        ]);

        Livewire::test(ViewLead::class, ['record' => $lead->id])->assertSee('Dec 23, 2026 01:30:00');
        $this->assertSame('2026-12-22 20:00:00', $lead->fresh()->created_at->toDateTimeString());

        config(['leadsync.alerts.timezone' => null]);

        Livewire::test(ViewLead::class, ['record' => $lead->id])->assertSee('Dec 22, 2026 20:00:00');
    }

    #[Test]
    public function addresses_in_send_errors_show_only_the_host(): void
    {
        $lead = Lead::factory()->for($this->page())->create(['client_id' => $this->client->id, 'status' => LeadStatus::Failed]);
        $lead->syncAttempts()->create([
            'attempt_no' => 1, 'sent_at' => now(),
            'error' => 'cURL error 28: timed out for https://connect.pabbly.com/workflow/sendwebhookdata/SECRET',
        ]);

        Livewire::test(ViewLead::class, ['record' => $lead->id])
            ->assertSee('timed out for connect.pabbly.com')
            ->assertDontSee('SECRET');
    }

    private function seedAdmin(string $email, string $password, string $username): void
    {
        app()->loadEnvironmentFrom('.env.not-there'); // never read the real .env here

        foreach (['ADMIN_EMAIL' => $email, 'ADMIN_PASSWORD' => $password, 'ADMIN_USERNAME' => $username] as $key => $value) {
            $_ENV[$key] = $_SERVER[$key] = $value;
        }

        try {
            $this->seed(AdminUserSeeder::class);
        } finally {
            foreach (['ADMIN_EMAIL', 'ADMIN_PASSWORD', 'ADMIN_USERNAME'] as $key) {
                unset($_ENV[$key], $_SERVER[$key]);
            }
        }
    }

    #[Test]
    public function the_admin_seeder_refuses_a_weak_password(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('at least 12 characters');

        $this->seedAdmin('admin@example.com', 'short', 'boss');
    }

    #[Test]
    public function the_admin_seeder_handles_a_changed_email_and_a_taken_username(): void
    {
        $this->seedAdmin('old@example.com', 'Right-pass-123', 'boss');
        $this->seedAdmin('new@example.com', 'Right-pass-123', 'boss');

        $this->assertSame('new@example.com', User::where('username', 'boss')->sole()->email);

        User::factory()->create(['email' => 'other@example.com']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('belongs to another user');

        $this->seedAdmin('other@example.com', 'Right-pass-123', 'boss');
    }

    #[Test]
    public function the_default_seeder_creates_no_test_user_in_production(): void
    {
        app()->detectEnvironment(fn () => 'production');

        (new DatabaseSeeder)->run();

        $this->assertDatabaseMissing('users', ['email' => 'test@example.com']);
    }

    #[Test]
    public function forwarded_address_and_scheme_are_trusted_but_not_the_host(): void
    {
        Route::get('/_probe', fn (Request $request) => [$request->ip(), $request->getHost(), $request->isSecure()]);

        $probe = fn () => $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])->withHeaders([
            'X-Forwarded-For' => '203.0.113.9', 'X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'evil.example',
        ])->get('http://localhost/_probe')->json();

        $this->assertSame('*', config('app.trusted_proxies'));
        $this->assertSame(['203.0.113.9', 'localhost', true], $probe());

        TrustProxies::at('192.0.2.0/24, 198.51.100.7'); // TRUSTED_PROXIES not including the caller

        $this->assertSame(['10.0.0.1', 'localhost', false], $probe());
    }
}
