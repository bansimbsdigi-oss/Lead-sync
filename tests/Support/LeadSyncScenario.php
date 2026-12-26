<?php

namespace Tests\Support;

use App\Models\Client;
use App\Models\LandingPage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

/**
 * Runs the whole tool the way production does: webhooks over HTTP, a sync
 * queue, a fake Pabbly + EngageFlow, and a clock that fires the scheduled
 * commands on the same cron times as routes/console.php.
 */
trait LeadSyncScenario
{
    protected const SECRET = 'engageflow-secret';

    protected FakePabbly $pabbly;

    /** The secret EngageFlow sends with its webhooks (change it to simulate a rotated secret). */
    protected string $secretEngageflowSends = self::SECRET;

    protected function startScenario(): void
    {
        config([
            'leadsync.grace_minutes' => 5,
            'leadsync.wait_minutes' => [5, 15, 30],
            'leadsync.max_attempts' => 3,
            'leadsync.notify_every_minutes' => 15,
            'leadsync.alerts.mail_to' => ['ops@example.com'],
            'leadsync.alerts.slack_webhook_url' => null,
            'leadsync.alerts.notify_clients' => false,
            'leadsync.alerts.timezone' => 'UTC',
        ]);

        Notification::fake();
        $this->travelTo(Carbon::parse('2026-12-17 10:00:00'));

        $this->pabbly = new FakePabbly(fn (Client $client, array $body) => $this->engageflowSends($client, $body));
    }

    /** A client whose Pabbly workflow is the fake one, with one landing page. */
    protected function client(string $name, array $page = []): array
    {
        $client = Client::factory()->create(['name' => $name, 'engageflow_webhook_secret' => self::SECRET]);
        $client->update(['pabbly_webhook_url' => $this->pabbly->urlFor($client)]);

        return [$client, $this->page($client, $page)];
    }

    protected function page(Client $client, array $attributes = []): LandingPage
    {
        return LandingPage::factory()->for($client)->create($attributes);
    }

    /** Someone fills in the form on a landing page. */
    protected function submit(LandingPage $page, array $form): TestResponse
    {
        return $this->postJson('/api/webhooks/lp/'.$page->lp_key, $form)->assertOk();
    }

    /** EngageFlow's webhook tells us about a lead it has. */
    protected function engageflowSends(Client $client, array $body): TestResponse
    {
        return $this->withHeaders(['X-Webhook-Secret' => $this->secretEngageflowSends])
            ->postJson('/api/webhooks/engageflow/'.$client->client_key, $body);
    }

    /**
     * Lets the given minutes pass. Each minute: due EngageFlow webhooks arrive,
     * then the scheduled commands run as cron would run them.
     */
    protected function wait(int $minutes): void
    {
        for ($i = 0; $i < $minutes; $i++) {
            $this->travel(1)->minutes();
            $this->pabbly->deliverDue();
            $this->runScheduledCommands();
        }
    }

    protected function runScheduledCommands(): void
    {
        $this->artisan('leads:reconcile')->assertSuccessful();

        if (now()->minute % (int) config('leadsync.notify_every_minutes') === 0) {
            $this->artisan('leads:notify-failures')->assertSuccessful();
        }

        if (now()->minute === 0) {
            $this->artisan('leads:health-check')->assertSuccessful();
        }
    }
}
