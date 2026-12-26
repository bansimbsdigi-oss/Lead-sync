<?php

namespace Tests\Feature;

use App\Enums\LeadEventType;
use App\Enums\LeadStatus;
use App\Events\PabblyUnreachable;
use App\Events\PabblyWebhookBroken;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\LeadEvent;
use App\Models\SyncAttempt;
use App\Models\User;
use App\Services\LeadSender;
use App\Services\PabblyClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class ManualSendTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private LandingPage $page;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        config(['leadsync.wait_minutes' => [5, 15, 30], 'leadsync.max_attempts' => 3]);
        Event::fake([PabblyWebhookBroken::class, PabblyUnreachable::class]);

        $this->client = Client::factory()->create(['pabbly_webhook_url' => 'https://connect.pabbly.com/workflow/SECRETPATH']);
        $this->page = LandingPage::factory()->for($this->client)->create();
        $this->actingAs($this->admin = User::factory()->create(['name' => 'Admin']));
    }

    private function failedLead(array $attributes = []): Lead
    {
        return Lead::factory()->for($this->page)->create([
            'client_id' => $this->client->id, 'status' => LeadStatus::Failed, 'attempt_count' => 3,
            'next_check_at' => null, 'notified_at' => now()->subDay(), 'first_sent_at' => now()->subDays(2),
            ...$attributes,
        ]);
    }

    #[Test]
    public function it_sends_a_failed_lead_at_once_and_records_it(): void
    {
        Http::fake(['*' => Http::response('ok', 200)]);
        $lead = $this->failedLead();
        $firstSent = $lead->first_sent_at;

        Livewire::test(ListLeads::class)
            ->callTableAction('sendNow', $lead)
            ->assertNotified('Pabbly accepted the lead (HTTP 200)');

        $lead->refresh();
        $this->assertSame(LeadStatus::Sent, $lead->status);
        $this->assertSame(1, $lead->attempt_count);
        $this->assertNull($lead->notified_at);
        $this->assertTrue($lead->first_sent_at->equalTo($firstSent));
        $this->assertTrue($lead->next_check_at->equalTo(now()->addMinutes(5)));
        $this->assertSame(200, SyncAttempt::sole()->status_code);
        $event = LeadEvent::sole();
        $this->assertSame(LeadEventType::Sent, $event->event);
        $this->assertSame($this->admin->id, $event->by_user_id);
        $this->assertStringStartsWith('Sent by hand by Admin. Try 1:', $event->detail);
        Http::assertSentCount(1);
    }

    #[Test]
    public function a_pabbly_error_is_shown_and_recorded(): void
    {
        Http::fake(['*' => Http::response('no', 500)]);
        $lead = $this->failedLead();

        Livewire::test(ViewLead::class, ['record' => $lead->id])
            ->callAction('sendNow')
            ->assertNotified('Pabbly did not accept the lead');

        $this->assertSame(LeadStatus::Sent, $lead->fresh()->status);
        $event = LeadEvent::sole();
        $this->assertSame(LeadEventType::SendFailed, $event->event);
        $this->assertStringContainsString('HTTP 500', $event->detail);
    }

    #[Test]
    public function an_unreachable_pabbly_never_leaks_the_address(): void
    {
        Http::fake(fn () => throw new ConnectionException('Timed out for https://connect.pabbly.com/workflow/SECRETPATH'));

        $outcome = app(LeadSender::class)->sendByHand($this->failedLead(), $this->admin);

        $this->assertFalse($outcome['ok']);
        $this->assertStringNotContainsString('SECRETPATH', $outcome['body'].LeadEvent::sole()->detail);
    }

    #[Test]
    public function a_crash_while_sending_counts_as_a_try(): void
    {
        $this->mock(PabblyClient::class)->shouldReceive('send')->andThrow(new RuntimeException('boom'));
        $lead = $this->failedLead();

        $outcome = app(LeadSender::class)->sendByHand($lead, $this->admin);

        $this->assertFalse($outcome['ok']);
        $this->assertSame([LeadStatus::Sent, 1], [$lead->fresh()->status, $lead->fresh()->attempt_count]);
        $this->assertStringContainsString('boom', SyncAttempt::sole()->error);
        $this->assertSame(LeadEventType::SendFailed, LeadEvent::sole()->event);
    }

    #[Test]
    public function it_refuses_without_sending(): void
    {
        Http::fake();
        $lead = $this->failedLead();

        $this->client->update(['is_active' => false]);
        $this->assertRefused($lead, 'turned off');

        $this->client->update(['is_active' => true, 'hold_sends' => true]);
        $this->assertRefused($lead, 'on hold');

        $this->client->update(['hold_sends' => false, 'pabbly_webhook_url' => null]);
        $this->assertRefused($lead, 'No usable Pabbly');
        $this->client->update(['pabbly_webhook_url' => 'https://connect.pabbly.com/workflow/x']);

        Lead::whereKey($lead->id)->update(['status' => LeadStatus::Synced]);
        $this->assertRefused($lead, 'not Failed');

        Http::assertNothingSent();
        $this->assertSame(0, SyncAttempt::count());
        $this->assertSame(0, LeadEvent::count());
        $this->assertSame(3, $lead->fresh()->attempt_count);
    }

    #[Test]
    public function it_refuses_a_busy_lead(): void
    {
        Http::fake();
        $lead = $this->failedLead();
        Cache::lock("lead:{$lead->id}", 60)->get();
        Sleep::fake(syncWithCarbon: true); // the wait for the lock needs a moving clock

        $this->assertRefused($lead, 'busy');

        Http::assertNothingSent();
    }

    private function assertRefused(Lead $lead, string $why): void
    {
        $outcome = app(LeadSender::class)->sendByHand($lead, $this->admin);

        $this->assertFalse($outcome['ok']);
        $this->assertStringContainsString($why, $outcome['title'].' '.$outcome['body']);
    }

    #[Test]
    public function the_button_is_only_on_failed_leads(): void
    {
        $failed = $this->failedLead();
        $sent = $this->failedLead(['status' => LeadStatus::Sent]);

        Livewire::test(ListLeads::class)
            ->assertTableActionVisible('sendNow', $failed)
            ->assertTableActionHidden('sendNow', $sent);
        Livewire::test(ViewLead::class, ['record' => $sent->id])->assertActionHidden('sendNow');
    }

    #[Test]
    public function the_bulk_action_sends_only_the_failed_leads(): void
    {
        Http::fake(['*' => Http::response('ok', 200)]);
        $failed = [$this->failedLead(), $this->failedLead()];
        $invalid = $this->failedLead(['status' => LeadStatus::Invalid]);

        Livewire::test(ListLeads::class)
            ->callTableBulkAction('sendNow', [...$failed, $invalid])
            ->assertNotified('Pabbly accepted 2 lead(s)');

        Http::assertSentCount(2);
        $this->assertSame(LeadStatus::Invalid, $invalid->fresh()->status);
        $this->assertSame(2, LeadEvent::where('event', LeadEventType::Sent)->count());
    }
}
