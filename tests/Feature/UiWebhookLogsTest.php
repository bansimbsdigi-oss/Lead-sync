<?php

namespace Tests\Feature;

use App\Filament\Resources\WebhookLogs\Pages\ListWebhookLogs;
use App\Filament\Resources\WebhookLogs\Pages\ViewWebhookLog;
use App\Filament\Resources\WebhookLogs\WebhookLogResource;
use App\Models\Client;
use App\Models\User;
use App\Models\WebhookLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class UiWebhookLogsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    private function log(array $attributes = []): WebhookLog
    {
        $log = WebhookLog::create(['source' => WebhookLog::SOURCE_LP, 'payload' => [], 'headers' => []]);
        // Past the fillable list and the automatic timestamps.
        WebhookLog::query()->toBase()->where('id', $log->id)->update($attributes ?: ['source' => WebhookLog::SOURCE_LP]);

        return $log->refresh();
    }

    #[Test]
    public function the_list_loads_with_no_logs_and_has_no_badge(): void
    {
        $this->get('/admin/webhook-logs')->assertOk()->assertSee('No webhooks to show');
        $this->assertNull(WebhookLogResource::getNavigationBadge());
    }

    #[Test]
    public function the_list_and_view_load_with_data(): void
    {
        $client = Client::factory()->create();
        $logs = [
            $this->log(['client_id' => $client->id, 'processed_at' => now()]),
            $this->log(['source' => WebhookLog::SOURCE_ENGAGEFLOW, 'error' => 'Boom', 'ip' => '203.0.113.7']),
            $this->log(['source' => 'other', 'payload' => null, 'headers' => null]),
        ];
        $client->delete();

        $this->get('/admin/webhook-logs')->assertOk()->assertSee('Landing page')->assertSee('EngageFlow');

        foreach ($logs as $log) {
            $this->get("/admin/webhook-logs/{$log->id}")->assertOk();
        }
    }

    #[Test]
    public function the_badge_counts_recent_unprocessed_logs_that_failed_or_are_stuck(): void
    {
        config(['leadsync.webhook_stale_minutes' => 15]);
        $old = now()->subMinutes(20);

        $this->log(['error' => 'Failed just now']);                     // counted
        $this->log(['updated_at' => $old, 'created_at' => $old]);        // counted: stale
        $this->log(['gave_up_at' => now()]);                             // counted: given up
        $this->log();                                                    // fresh, still being processed
        $this->log(['processed_at' => now(), 'error' => 'No email']);    // processed
        $this->log(['processed_at' => now(), 'updated_at' => $old]);     // processed
        $this->log(['error' => 'Old', 'created_at' => now()->subHours(25), 'updated_at' => now()->subHours(25)]);

        $this->assertSame('3', WebhookLogResource::getNavigationBadge());
        $this->assertSame('danger', WebhookLogResource::getNavigationBadgeColor());
    }

    #[Test]
    public function error_text_and_ip_can_be_searched(): void
    {
        $broken = $this->log(['error' => 'lock timeout', 'ip' => '198.51.100.1']);
        $other = $this->log(['ip' => '203.0.113.7']);

        Livewire::test(ListWebhookLogs::class)
            ->searchTable('lock timeout')
            ->assertCanSeeTableRecords([$broken])
            ->assertCanNotSeeTableRecords([$other])
            ->searchTable('203.0.113')
            ->assertCanSeeTableRecords([$other])
            ->assertCanNotSeeTableRecords([$broken]);
    }

    #[Test]
    public function logs_can_be_filtered_by_the_day_received(): void
    {
        config(['leadsync.alerts.timezone' => 'America/New_York']); // UTC-5 in December

        $inside = $this->log(['created_at' => '2026-12-02 04:59:59']);
        $outside = $this->log(['created_at' => '2026-12-02 05:00:00']);

        Livewire::test(ListWebhookLogs::class)
            ->filterTable('received', ['from' => '2026-12-01', 'until' => '2026-12-01'])
            ->assertCanSeeTableRecords([$inside])
            ->assertCanNotSeeTableRecords([$outside]);
    }

    #[Test]
    public function the_body_and_headers_have_a_copy_button_that_cannot_run_script(): void
    {
        $log = $this->log();
        $log->update(['payload' => ['name' => "'); alert(1); //\"><script>alert(2)</script>"], 'headers' => ['a' => 'b']]);

        $html = Livewire::test(ViewWebhookLog::class, ['record' => $log->id])
            ->assertSee('Copy')
            ->html();

        $this->assertSame(2, substr_count($html, 'navigator.clipboard.writeText('));
        $this->assertStringNotContainsString('<script>alert(2)', $html);
        $this->assertStringNotContainsString("writeText(''); alert(1)", $html);
    }
}
