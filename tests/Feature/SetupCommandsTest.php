<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\LandingPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SetupCommandsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_creates_a_client(): void
    {
        $this->artisan('client:create', ['name' => 'Coach Ravi', '--pabbly' => 'https://connect.pabbly.com/x', '--notify-to' => 'ops@example.com'])
            ->assertSuccessful();

        $client = Client::sole();
        $this->assertSame('Coach Ravi', $client->name);
        $this->assertSame('https://connect.pabbly.com/x', $client->pabbly_webhook_url);
        $this->assertSame('ops@example.com', $client->notify_to);
        $this->assertSame(48, strlen($client->engageflow_webhook_secret)); // generated
    }

    #[Test]
    public function it_prints_the_engageflow_webhook_url_and_honours_secret_options(): void
    {
        $this->artisan('client:create', ['name' => 'A', '--engageflow-secret' => 'my-secret'])
            ->expectsOutputToContain('/api/webhooks/engageflow/')
            ->expectsOutputToContain('my-secret')
            ->assertSuccessful();

        $this->artisan('client:create', ['name' => 'B', '--no-secret' => true])->assertSuccessful();

        $this->assertSame('my-secret', Client::where('name', 'A')->first()->engageflow_webhook_secret);
        $this->assertNull(Client::where('name', 'B')->first()->engageflow_webhook_secret);
    }

    #[Test]
    public function it_rejects_a_bad_pabbly_url(): void
    {
        $this->artisan('client:create', ['name' => 'X', '--pabbly' => 'not a url'])->assertFailed();
        $this->assertDatabaseCount('clients', 0);
    }

    #[Test]
    public function it_creates_a_landing_page_and_prints_its_webhook_url(): void
    {
        $client = Client::factory()->create();

        $this->artisan('lp:create', [
            'client' => $client->id,
            'name' => 'Free Webinar',
            '--map' => ['your_mobile=phone', 'mail_id=email'],
            '--tag' => 'fb-ads',
        ])->assertSuccessful();

        $page = LandingPage::sole();
        $this->assertSame(['your_mobile' => 'phone', 'mail_id' => 'email'], $page->field_mapping);
        $this->assertSame('fb-ads', $page->tag);

        $this->artisan('lp:create', ['client' => $client->id, 'name' => 'Second'])
            ->expectsOutputToContain('/api/webhooks/lp/')
            ->assertSuccessful();
    }

    #[Test]
    public function it_rejects_a_bad_mapping_or_unknown_client(): void
    {
        $client = Client::factory()->create();

        $this->artisan('lp:create', ['client' => $client->id, 'name' => 'X', '--map' => ['mobile=telephone']])->assertFailed();
        $this->artisan('lp:create', ['client' => 999, 'name' => 'X'])->assertFailed();
        $this->assertDatabaseCount('landing_pages', 0);
    }
}
