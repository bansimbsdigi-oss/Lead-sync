<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Models\Client;
use App\Models\EngageflowLead;
use App\Models\LandingPage;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ModelsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function clients_and_landing_pages_get_unique_keys(): void
    {
        $client = Client::factory()->create();
        $page = LandingPage::factory()->for($client)->create();

        $this->assertSame(40, strlen($client->client_key));
        $this->assertSame(40, strlen($page->lp_key));
        $this->assertNotSame($client->client_key, $page->lp_key);
    }

    #[Test]
    public function secrets_are_encrypted_in_the_database(): void
    {
        $client = Client::factory()->create(['pabbly_webhook_url' => 'https://connect.pabbly.com/secret-url']);

        $raw = DB::table('clients')->where('id', $client->id)->value('pabbly_webhook_url');

        $this->assertNotSame('https://connect.pabbly.com/secret-url', $raw);
        $this->assertSame('https://connect.pabbly.com/secret-url', $client->fresh()->pabbly_webhook_url);
    }

    #[Test]
    public function the_pabbly_url_comes_from_the_page_then_the_client(): void
    {
        $client = Client::factory()->create(['pabbly_webhook_url' => 'https://pabbly/client']);
        $pageWithOwn = LandingPage::factory()->for($client)->create(['pabbly_webhook_url' => 'https://pabbly/page']);
        $pageWithout = LandingPage::factory()->for($client)->create();

        $this->assertSame('https://pabbly/page', Lead::factory()->for($pageWithOwn)->create()->pabblyUrl());
        $this->assertSame('https://pabbly/client', Lead::factory()->for($pageWithout)->create()->pabblyUrl());
    }

    #[Test]
    public function marking_a_lead_synced_or_failed_closes_it(): void
    {
        $lead = Lead::factory()->sent()->create();
        $this->assertFalse($lead->isClosed());

        $lead->markSynced(EngageflowLead::create(['client_id' => $lead->client_id, 'engageflow_id' => 'ef_123', 'received_at' => now()]));
        $this->assertSame(LeadStatus::Synced, $lead->fresh()->status);
        $this->assertSame('ef_123', $lead->fresh()->engageflow_id);
        $this->assertNotNull($lead->fresh()->synced_at);
        $this->assertTrue($lead->fresh()->isClosed());

        $other = Lead::factory()->sent(3)->create();
        $other->markFailed();
        $this->assertSame(LeadStatus::Failed, $other->fresh()->status);
        $this->assertNull($other->fresh()->next_check_at);
    }

    #[Test]
    public function due_for_check_picks_only_open_leads_whose_time_has_come(): void
    {
        $due = Lead::factory()->create(['next_check_at' => now()->subMinute()]);
        $dueSent = Lead::factory()->sent()->create(['next_check_at' => now()->subMinute()]);
        Lead::factory()->create(['next_check_at' => now()->addMinutes(5)]);           // not yet
        Lead::factory()->create(['status' => LeadStatus::Synced, 'next_check_at' => now()->subMinute()]);

        $this->assertEqualsCanonicalizing([$due->id, $dueSent->id], Lead::dueForCheck()->pluck('id')->all());
    }
}
