<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Events\PabblyWebhookBroken;
use App\Jobs\ProcessEngageflowLead;
use App\Jobs\ProcessLpLead;
use App\Jobs\SendLeadToPabbly;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\SyncAttempt;
use App\Models\WebhookLog;
use App\Notifications\ClientHealthNotification;
use App\Notifications\PabblyWebhookBrokenNotification;
use App\Services\LeadMatcher;
use App\Services\LeadNormalizer;
use App\Services\PabblyResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/** Audit findings L2, L4, L5, L6, L7, L9, L13 and the smaller ones. */
class AuditLogicOpsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfSecond());
        config(['leadsync.alerts.mail_to' => ['ops@example.com']]);
        Notification::fake();
    }

    private function lead(array $attributes = [], array $client = []): Lead
    {
        $client = Client::factory()->create($client);
        $page = LandingPage::factory()->for($client)->create();

        return Lead::factory()->for($page)->create(['client_id' => $client->id, ...$attributes]);
    }

    #[Test]
    public function waiting_leads_of_a_held_or_off_client_are_reported_once_a_day(): void
    {
        $held = $this->lead(['created_at' => now()->subHours(30)], ['hold_sends' => true])->client;
        $off = $this->lead(['created_at' => now()->subHours(30)], ['is_active' => false])->client;
        $this->lead(['created_at' => now()->subHour()], ['hold_sends' => true]);

        $this->artisan('leads:health-check');
        $this->artisan('leads:health-check');

        Notification::assertSentTimes(ClientHealthNotification::class, 2);
        foreach ([$held, $off] as $client) {
            Notification::assertSentOnDemand(ClientHealthNotification::class,
                fn ($n) => $n->client->is($client) && str_contains($n->problems[0], '1 lead(s) are waiting'));
        }
    }

    #[Test]
    public function a_big_batch_keeps_a_short_note(): void
    {
        $client = Client::factory()->create();
        $log = WebhookLog::create([
            'source' => WebhookLog::SOURCE_ENGAGEFLOW, 'client_id' => $client->id,
            'payload' => ['event' => 'contact.deleted', 'data' => array_map(fn (int $i) => ['id' => "ef-{$i}", 'email' => "a{$i}@x.com"], range(1, 2000))],
        ]);

        dispatch_sync(new ProcessEngageflowLead($log->id));

        $error = $log->fresh()->error;
        $this->assertStringEndsWith('and 1980 more', $error);
        $this->assertLessThanOrEqual(8000, strlen($error));
    }

    #[Test]
    public function a_crashed_job_saves_no_personal_data(): void
    {
        $error = new RuntimeException("SQLSTATE[HY000]: boom (Connection: mysql, SQL: insert 'asha@example.com') ".str_repeat('x', 70000));

        foreach ([ProcessLpLead::class, ProcessEngageflowLead::class] as $job) {
            $log = WebhookLog::create(['source' => WebhookLog::SOURCE_LP]);

            (new $job($log->id))->failed($error);

            $this->assertStringNotContainsString('asha@', $log->fresh()->error);
            $this->assertLessThan(1100, strlen($log->fresh()->error));
        }
    }

    #[Test]
    public function a_crashed_send_leaves_a_lead_alone_while_someone_else_holds_it(): void
    {
        $this->travelBack(); // the lock's wait only ends if the clock moves
        $lead = $this->lead();
        $lock = Cache::lock("lead:{$lead->id}", 60);
        $lock->get();

        (new SendLeadToPabbly($lead->id, 0))->failed(new RuntimeException('boom'));
        $lock->release();

        $this->assertSame(0, $lead->fresh()->attempt_count);
        $this->assertSame(0, SyncAttempt::count());
    }

    #[Test]
    public function the_required_times_are_datetime_columns(): void
    {
        foreach (['lead_sources' => 'submitted_at', 'engageflow_leads' => 'received_at', 'sync_attempts' => 'sent_at'] as $table => $column) {
            $this->assertSame('datetime', DB::getSchemaBuilder()->getColumnType($table, $column));
            $this->assertFalse(collect(DB::getSchemaBuilder()->getColumns($table))->firstWhere('name', $column)['nullable']);
        }
    }

    #[Test]
    public function long_addresses_that_share_a_start_get_different_keys(): void
    {
        $start = 'https://coach.com/'.str_repeat('a', 250);

        $this->assertNotSame(LandingPage::urlKey($start.'/one'), LandingPage::urlKey($start.'/two'));
        $this->assertSame(191, strlen(LandingPage::urlKey($start.'/one')));
        $this->assertSame('coach.com/'.str_repeat('a', 181), LandingPage::urlKey('https://coach.com/'.str_repeat('a', 181)));
    }

    #[Test]
    public function an_old_cut_key_is_updated_by_the_migration(): void
    {
        $url = 'https://coach.com/'.str_repeat('a', 250);
        $page = LandingPage::factory()->create(['url' => $url]);
        DB::table('landing_pages')->where('id', $page->id)->update(['url_key' => substr('coach.com/'.str_repeat('a', 250), 0, 191)]);

        (require database_path('migrations/2026_12_26_200002_compare_keys_exactly.php'))->up();

        $this->assertSame(LandingPage::urlKey($url), $page->fresh()->url_key);
    }

    #[Test]
    public function each_broken_landing_page_is_reported(): void
    {
        $client = Client::factory()->create();

        foreach (['One', 'Two', 'One'] as $name) {
            $page = LandingPage::where('name', $name)->first() ?? LandingPage::factory()->for($client)->create(['name' => $name]);
            $lead = Lead::factory()->for($page)->create(['client_id' => $client->id]);
            PabblyWebhookBroken::dispatch($lead, new PabblyResult(url: 'https://pabbly.test/'.$name, payload: [], statusCode: 404));
        }

        Notification::assertSentTimes(PabblyWebhookBrokenNotification::class, 2);
    }

    #[Test]
    public function max_attempts_is_at_least_one_and_bad_numbers_fail_the_setup_check(): void
    {
        foreach (['0' => 1, '' => 3] as $typed => $used) {
            putenv("LEADSYNC_MAX_ATTEMPTS={$typed}");
            $_ENV['LEADSYNC_MAX_ATTEMPTS'] = $_SERVER['LEADSYNC_MAX_ATTEMPTS'] = (string) $typed;

            try {
                $this->assertSame($used, (require config_path('leadsync.php'))['max_attempts']);
            } finally {
                putenv('LEADSYNC_MAX_ATTEMPTS');
                unset($_ENV['LEADSYNC_MAX_ATTEMPTS'], $_SERVER['LEADSYNC_MAX_ATTEMPTS']);
            }
        }

        config(['leadsync.max_attempts_set' => '0', 'leadsync.grace_minutes' => -1]);
        Artisan::call('leadsync:check');
        $output = Artisan::output();

        $this->assertMatchesRegularExpression('/FAIL\W+LEADSYNC_MAX_ATTEMPTS/', $output);
        $this->assertMatchesRegularExpression('/FAIL\W+Number settings are in range/', $output);
    }

    #[Test]
    public function old_used_contacts_are_forgotten(): void
    {
        $client = Client::factory()->create();

        foreach (['old' => 400, 'new' => 10] as $id => $days) {
            DB::table(LeadMatcher::USED_CONTACTS)->insert(['client_id' => $client->id, 'engageflow_id' => $id, 'created_at' => now()->subDays($days)]);
        }

        $this->assertSame(1, app(LeadMatcher::class)->forgetExpiredUsedContacts());
        $this->assertSame(['new'], DB::table(LeadMatcher::USED_CONTACTS)->pluck('engageflow_id')->all());
    }

    #[Test]
    public function an_old_unconfirmed_lead_does_not_delay_the_automatic_hold(): void
    {
        $client = Client::factory()->create();
        $page = LandingPage::factory()->for($client)->create();
        $send = function (int $minutesAgo) use ($client, $page) {
            $lead = Lead::factory()->for($page)->create(['client_id' => $client->id, 'status' => LeadStatus::Sent]);
            $lead->syncAttempts()->create(['attempt_no' => 1, 'status_code' => 200, 'sent_at' => now()->subMinutes($minutesAgo)]);
        };

        $send(50);
        WebhookLog::create(['source' => WebhookLog::SOURCE_ENGAGEFLOW, 'client_id' => $client->id])
            ->forceFill(['created_at' => now()->subMinutes(40)])->save();
        array_map($send, [20, 20, 20, 20, 20]);

        $this->artisan('leads:check-confirmations');

        $this->assertTrue($client->fresh()->hold_sends);
        $this->assertStringContainsString('accepted 5 lead(s)', $client->fresh()->hold_reason);
    }

    #[Test]
    public function a_country_code_typed_twice_is_cleaned(): void
    {
        $this->assertSame('919876543210', app(LeadNormalizer::class)->phone('+91 +91 98765 43210'));
    }

    #[Test]
    public function a_contact_without_an_id_keeps_one_row_when_a_phone_is_added(): void
    {
        $client = Client::factory()->create();

        foreach ([['email' => 'a@x.com'], ['email' => 'a@x.com', 'phone' => '919876543210']] as $data) {
            $log = WebhookLog::create(['source' => WebhookLog::SOURCE_ENGAGEFLOW, 'client_id' => $client->id, 'payload' => $data]);
            dispatch_sync(new ProcessEngageflowLead($log->id));
        }

        $this->assertSame(1, $client->engageflowLeads()->count());
    }
}
