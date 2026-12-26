<?php

namespace Tests\Feature;

use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Resources\LandingPages\Pages\CreateLandingPage;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\User;
use App\Models\WebhookLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** One landing page webhook per client: /api/webhooks/leads/{key}. */
class ClientWebhookTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private LandingPage $webinar;

    protected function setUp(): void
    {
        parent::setUp();
        config(['leadsync.auto_pages_per_day' => 20]);
        $this->client = Client::factory()->create();
        $this->webinar = LandingPage::factory()->for($this->client)->create(['name' => 'Webinar', 'url' => 'https://coach.com/webinar', 'tag' => 'webinar']);
    }

    private function send(array $data, array $headers = [], ?Client $client = null)
    {
        return $this->postJson('/api/webhooks/leads/'.($client ?? $this->client)->lp_webhook_key, $data, $headers);
    }

    #[Test]
    public function every_client_gets_its_own_webhook_key(): void
    {
        $this->assertNotNull($this->client->lp_webhook_key);
        $this->assertNotSame($this->client->lp_webhook_key, Client::factory()->create()->lp_webhook_key);
    }

    #[Test]
    public function a_lead_is_filed_under_the_page_with_the_same_address(): void
    {
        $this->send(['email' => 'a@example.com', 'page_url' => 'http://www.Coach.com/webinar/?utm_source=fb#form'])
            ->assertOk()->assertJson(['status' => 'received']);

        $lead = Lead::sole();
        $this->assertSame($this->webinar->id, $lead->landing_page_id);
        $this->assertSame($this->webinar->id, WebhookLog::sole()->landing_page_id);
        $this->assertSame(1, LandingPage::count()); // nothing new created
    }

    #[Test]
    public function a_new_page_address_creates_the_landing_page_once(): void
    {
        $this->send(['email' => 'a@example.com', 'page_url' => 'https://coach.com/masterclass?utm=ig'])->assertOk();
        $this->send(['email' => 'b@example.com', 'page_url' => 'https://www.coach.com/masterclass/'])->assertOk();

        $page = LandingPage::where('url_key', 'coach.com/masterclass')->sole();
        $this->assertTrue($page->auto_created);
        $this->assertSame($this->client->id, $page->client_id);
        $this->assertSame('https://coach.com/masterclass', $page->url);
        $this->assertSame(2, $page->leads()->count());
    }

    #[Test]
    public function without_a_page_address_leads_go_to_the_unknown_page(): void
    {
        $this->send(['email' => 'a@example.com'])->assertOk();
        $this->send(['email' => 'b@example.com', 'page_url' => '/relative/only'])->assertOk();

        $unknown = LandingPage::where('url_key', LandingPage::UNKNOWN_KEY)->sole();
        $this->assertSame(2, $unknown->leads()->count());
    }

    #[Test]
    public function the_browser_headers_are_used_when_no_field_is_sent(): void
    {
        // A browser posting from another site often sends only its origin.
        $this->send(['email' => 'a@example.com'], ['Origin' => 'https://coach.com'])->assertOk();
        $this->assertSame($this->webinar->id, Lead::sole()->landing_page_id); // the client's only page on that site

        $this->send(['email' => 'b@example.com'], ['Referer' => 'https://coach.com/webinar?x=1'])->assertOk();
        $this->assertSame($this->webinar->id, Lead::where('email', 'b@example.com')->sole()->landing_page_id);
    }

    #[Test]
    public function an_elementor_page_address_is_read(): void
    {
        $this->send(['fields' => ['email' => ['value' => 'x']], 'email' => 'a@example.com', 'meta' => ['page_url' => ['value' => 'https://coach.com/webinar']]])->assertOk();

        $this->assertSame($this->webinar->id, Lead::sole()->landing_page_id);
    }

    #[Test]
    public function junk_addresses_cannot_create_endless_pages(): void
    {
        config(['leadsync.auto_pages_per_day' => 2]);

        foreach (['a', 'b', 'c', 'd'] as $i => $path) {
            $this->send(['email' => "{$path}@example.com", 'page_url' => "https://spam.example/{$path}"])->assertOk();
        }

        $this->assertSame(2, LandingPage::where('url_key', 'like', 'spam.example/%')->count());
        $this->assertSame(2, LandingPage::where('url_key', LandingPage::UNKNOWN_KEY)->sole()->leads()->count());
    }

    #[Test]
    public function pages_of_other_clients_are_never_used(): void
    {
        $other = Client::factory()->create();

        $this->send(['email' => 'a@example.com', 'page_url' => 'https://coach.com/webinar'], client: $other)->assertOk();

        $lead = Lead::sole();
        $this->assertSame($other->id, $lead->client_id);
        $this->assertNotSame($this->webinar->id, $lead->landing_page_id);
    }

    #[Test]
    public function wrong_keys_empty_posts_and_turned_off_pages_are_refused(): void
    {
        $this->postJson('/api/webhooks/leads/'.str_repeat('x', 40), ['email' => 'a@example.com'])->assertNotFound();
        $this->send([])->assertStatus(422);

        $this->webinar->update(['is_active' => false]);
        $this->send(['email' => 'a@example.com', 'page_url' => 'https://coach.com/webinar'])->assertStatus(410);

        $this->assertSame(0, Lead::count());
    }

    #[Test]
    public function a_turned_off_client_still_collects_leads(): void
    {
        $this->client->update(['is_active' => false]);

        $this->send(['email' => 'a@example.com', 'page_url' => 'https://coach.com/webinar'])->assertOk();

        $this->assertSame(1, Lead::count());
    }

    #[Test]
    public function each_page_keeps_its_own_webhook_too(): void
    {
        $this->postJson('/api/webhooks/lp/'.$this->webinar->lp_key, ['email' => 'a@example.com'])->assertOk();

        $this->assertSame($this->webinar->id, Lead::sole()->landing_page_id);
    }

    public static function addresses(): array
    {
        return [
            'https and www' => ['https://www.Coach.com/Webinar/', 'coach.com/webinar'],
            'query and fragment' => ['http://coach.com/webinar?utm_source=fb#top', 'coach.com/webinar'],
            'no scheme' => ['coach.com/webinar', 'coach.com/webinar'],
            'site only' => ['https://coach.com/', 'coach.com'],
            'relative path' => ['/webinar', null],
            'not an address' => ['hello', null],
            'empty' => ['', null],
        ];
    }

    #[Test]
    #[DataProvider('addresses')]
    public function page_addresses_are_compared_in_a_simple_form(string $url, ?string $key): void
    {
        $this->assertSame($key, LandingPage::urlKey($url));
    }

    #[Test]
    public function two_pages_of_a_client_cannot_share_an_address(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(CreateLandingPage::class)
            ->fillForm(['client_id' => $this->client->id, 'name' => 'Copy', 'url' => 'https://www.coach.com/webinar/'])
            ->call('create')
            ->assertHasFormErrors(['url']);

        Livewire::test(CreateLandingPage::class)
            ->fillForm(['client_id' => Client::factory()->create()->id, 'name' => 'Other client', 'url' => 'https://coach.com/webinar'])
            ->call('create')
            ->assertHasNoFormErrors();
    }

    #[Test]
    public function the_client_page_shows_its_landing_page_webhook(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(ViewClient::class, ['record' => $this->client->id])
            ->assertSee(route('webhooks.client-lp', $this->client->lp_webhook_key));
    }
}
