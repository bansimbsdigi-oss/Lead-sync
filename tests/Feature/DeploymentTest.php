<?php

namespace Tests\Feature;

use App\Console\Commands\CheckSetup;
use App\Enums\LeadStatus;
use App\Filament\Resources\Clients\Pages\CreateClient;
use App\Filament\Widgets\SystemHealthOverview;
use App\Jobs\SendLeadToPabbly;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\User;
use App\Models\WebhookLog;
use App\Services\SystemHealth;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Phase 8: what the live server needs (health, cron-run queue, rollout hold, setup check). */
class DeploymentTest extends TestCase
{
    use RefreshDatabase;

    private function scheduled(string $needle): bool
    {
        return collect(app(Schedule::class)->events())
            ->contains(fn (Event $e) => str_contains((string) ($e->command ?? $e->description), $needle));
    }

    private function queueJobWaiting(int $minutes): void
    {
        config(['queue.default' => 'database']);
        DB::table('jobs')->insert([
            'queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => null,
            'available_at' => now()->subMinutes($minutes)->getTimestamp(), 'created_at' => now()->subMinutes($minutes)->getTimestamp(),
        ]);
    }

    // --- Health ----------------------------------------------------------------

    #[Test]
    public function health_reports_a_problem_until_cron_has_run(): void
    {
        $this->getJson('/api/health')->assertStatus(503)->assertJsonPath('scheduler.ok', false);

        app(SystemHealth::class)->recordSchedulerRun();
        app(SystemHealth::class)->recordReconcileSuccess();

        $this->getJson('/api/health')->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('scheduler.last_run_minutes_ago', 0);
    }

    #[Test]
    public function health_notices_when_cron_stops(): void
    {
        app(SystemHealth::class)->recordSchedulerRun();
        app(SystemHealth::class)->recordReconcileSuccess();
        $this->travel(3)->minutes();

        $this->getJson('/api/health')->assertStatus(503)->assertJsonPath('scheduler.ok', false);
    }

    #[Test]
    public function health_notices_a_stuck_queue(): void
    {
        app(SystemHealth::class)->recordSchedulerRun();
        app(SystemHealth::class)->recordReconcileSuccess();

        $this->queueJobWaiting(2);
        $this->getJson('/api/health')->assertOk()->assertJsonPath('queue.waiting', 1);

        $this->queueJobWaiting(6);
        $this->getJson('/api/health')->assertStatus(503)
            ->assertJsonPath('queue.ok', false)
            ->assertJsonPath('queue.oldest_job_minutes', 6);
    }

    #[Test]
    public function health_shows_no_client_or_lead_data(): void
    {
        $client = Client::factory()->create(['name' => 'Secret Coach']);
        Lead::factory()->for(LandingPage::factory()->for($client))->create(['client_id' => $client->id, 'email' => 'who@example.com']);

        $body = $this->getJson('/api/health')->getContent();

        $this->assertStringNotContainsString('Secret Coach', $body);
        $this->assertStringNotContainsString('who@example.com', $body);
        $this->assertSame(['status', 'scheduler', 'lead_check', 'queue', 'settings'], array_keys(json_decode($body, true)));
    }

    #[Test]
    public function the_dashboard_shows_system_health(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(SystemHealthOverview::class)->assertSee('Never ran')->assertSee('Check the cron job');

        app(SystemHealth::class)->recordSchedulerRun();
        app(SystemHealth::class)->recordReconcileSuccess();
        Livewire::test(SystemHealthOverview::class)->assertSee('Running');
    }

    #[Test]
    public function the_home_page_goes_to_the_admin_panel(): void
    {
        $this->get('/')->assertRedirect('/admin');
    }

    // --- Scheduler ----------------------------------------------------------------

    #[Test]
    public function the_heartbeat_and_cleanups_are_scheduled(): void
    {
        $this->assertTrue($this->scheduled('scheduler-heartbeat'));
        $this->assertTrue($this->scheduled('model:prune'));
        $this->assertTrue($this->scheduled('queue:prune-failed'));
    }

    #[Test]
    public function cron_runs_the_queue_only_when_turned_on(): void
    {
        $this->assertFalse($this->scheduled('queue:work'), 'off by default (VPS uses Supervisor)');

        config(['leadsync.queue_from_scheduler' => true]);
        require base_path('routes/console.php');

        $event = collect(app(Schedule::class)->events())->first(fn (Event $e) => str_contains((string) $e->command, 'queue:work'));
        $this->assertNotNull($event);
        $this->assertStringContainsString('--stop-when-empty', $event->command);
        $this->assertStringContainsString('--max-time=50', $event->command);
        $this->assertTrue($event->runInBackground);
        $this->assertTrue($event->withoutOverlapping);
    }

    #[Test]
    public function old_webhook_logs_are_pruned(): void
    {
        config(['leadsync.keep_webhook_logs_days' => 90]);
        $old = WebhookLog::create(['source' => WebhookLog::SOURCE_LP, 'payload' => []]);
        $old->forceFill(['created_at' => now()->subDays(91)])->save();
        $recent = WebhookLog::create(['source' => WebhookLog::SOURCE_LP, 'payload' => []]);

        $this->artisan('model:prune', ['--model' => [WebhookLog::class]])->assertSuccessful();

        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
    }

    #[Test]
    public function pruning_never_goes_below_the_health_checks_7_days(): void
    {
        config(['leadsync.keep_webhook_logs_days' => 1]);
        $log = WebhookLog::create(['source' => WebhookLog::SOURCE_LP, 'payload' => []]);
        $log->forceFill(['created_at' => now()->subDays(5)])->save();

        $this->artisan('model:prune', ['--model' => [WebhookLog::class]]);

        $this->assertModelExists($log);
    }

    // --- Rollout: hold Pabbly sends ----------------------------------------------

    #[Test]
    public function a_client_on_hold_collects_leads_but_sends_nothing_until_released(): void
    {
        Http::fake(['*' => Http::response('OK')]);
        $client = Client::factory()->create(['hold_sends' => true]);
        $page = LandingPage::factory()->for($client)->create();
        $lead = Lead::factory()->for($page)->create(['client_id' => $client->id, 'next_check_at' => now()->subMinute()]);

        $this->artisan('leads:reconcile');
        $this->travel(2)->hours();
        $this->artisan('leads:reconcile');

        Http::assertNothingSent();
        $this->assertSame([LeadStatus::Pending, 0], [$lead->fresh()->status, $lead->fresh()->attempt_count]);

        $client->update(['hold_sends' => false]);
        $this->artisan('leads:reconcile');

        Http::assertSentCount(1);
        $this->assertSame([LeadStatus::Sent, 1], [$lead->fresh()->status, $lead->fresh()->attempt_count]);
    }

    #[Test]
    public function a_send_already_queued_when_the_hold_starts_uses_no_try(): void
    {
        Http::fake();
        $client = Client::factory()->create();
        $lead = Lead::factory()->for(LandingPage::factory()->for($client))->create(['client_id' => $client->id]);

        $client->update(['hold_sends' => true]);
        app()->call([new SendLeadToPabbly($lead->id), 'handle']);

        Http::assertNothingSent();
        $this->assertSame(0, $lead->fresh()->attempt_count);
    }

    #[Test]
    public function a_held_client_still_gets_its_leads_confirmed_by_engageflow(): void
    {
        Queue::fake([SendLeadToPabbly::class]);
        $client = Client::factory()->create(['hold_sends' => true, 'engageflow_webhook_secret' => 's']);
        $lead = Lead::factory()->for(LandingPage::factory()->for($client))->create(['client_id' => $client->id, 'email' => 'a@x.com']);

        $this->withHeaders(['X-Webhook-Secret' => 's'])
            ->postJson('/api/webhooks/engageflow/'.$client->client_key, ['id' => 'ef_1', 'email' => 'a@x.com'])->assertOk();

        $this->assertSame(LeadStatus::Synced, $lead->fresh()->status);
    }

    #[Test]
    public function hold_can_be_set_when_creating_a_client(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(CreateClient::class)
            ->fillForm(['name' => 'New Coach', 'hold_sends' => true])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertTrue(Client::where('name', 'New Coach')->sole()->hold_sends);
    }

    // --- leadsync:check -----------------------------------------------------------

    #[Test]
    public function the_setup_check_fails_on_a_fresh_install(): void
    {
        $this->artisan('leadsync:check')
            ->expectsOutputToContain('Admin user exists')
            ->expectsOutputToContain('problem(s) must be fixed')
            ->assertFailed();
    }

    #[Test]
    public function the_setup_check_passes_once_set_up(): void
    {
        config(['leadsync.alerts.mail_to' => ['ops@example.com'], 'app.debug' => false]);
        User::factory()->create();
        app(SystemHealth::class)->recordSchedulerRun();
        app(SystemHealth::class)->recordReconcileSuccess();
        $client = Client::factory()->create(['name' => 'Coach Ravi', 'hold_sends' => true]);
        LandingPage::factory()->for($client)->create();

        $this->artisan('leadsync:check')
            ->expectsOutputToContain('Coach Ravi: sends on hold')
            ->expectsOutputToContain('No blockers')
            ->assertSuccessful();
    }

    #[Test]
    public function the_setup_check_flags_a_client_without_a_pabbly_url(): void
    {
        config(['leadsync.alerts.mail_to' => ['ops@example.com']]);
        User::factory()->create();
        app(SystemHealth::class)->recordSchedulerRun();
        app(SystemHealth::class)->recordReconcileSuccess();
        Client::factory()->create(['name' => 'No Url Coach', 'pabbly_webhook_url' => null]);

        $this->artisan('leadsync:check')->expectsOutputToContain('No Url Coach: Pabbly URL')->assertFailed();
    }

    #[Test]
    public function the_setup_check_fails_without_proc_open_even_with_a_worker_cron_line(): void
    {
        config(['leadsync.queue_from_scheduler' => false, 'leadsync.worker_cron' => true]);
        // PHP attributes are not inherited, so the stand-in needs its own signature.
        $this->app->bind(CheckSetup::class, fn () => new #[Signature('leadsync:check {--network}')] class extends CheckSetup
        {
            protected function canStartProcesses(): bool
            {
                return false;
            }
        });

        $this->artisan('leadsync:check')
            ->expectsOutputToContain('the every-minute jobs cannot run')
            ->assertFailed();
    }

    #[Test]
    public function in_production_debug_mode_and_http_are_blockers(): void
    {
        $this->app['env'] = 'production';
        config(['app.debug' => true, 'app.url' => 'http://leads.example.com', 'leadsync.alerts.mail_to' => ['ops@example.com']]);
        User::factory()->create();
        app(SystemHealth::class)->recordSchedulerRun();
        app(SystemHealth::class)->recordReconcileSuccess();

        $this->artisan('leadsync:check')->expectsOutputToContain('Set APP_DEBUG=false')->assertFailed();
    }
}
