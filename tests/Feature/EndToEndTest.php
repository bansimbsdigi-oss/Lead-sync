<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Models\EngageflowLead;
use App\Models\Lead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\LeadSyncScenario;
use Tests\TestCase;

/**
 * Whole journeys, from a form on a landing page to a confirmed lead, with
 * a working Pabbly workflow (fake) and EngageFlow's webhook coming back.
 */
class EndToEndTest extends TestCase
{
    use LeadSyncScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->startScenario();
    }

    #[Test]
    public function a_lead_goes_from_the_landing_page_through_pabbly_into_engageflow(): void
    {
        [$client, $page] = $this->client('Coach Ravi', [
            'name' => 'Free Webinar',
            'field_mapping' => ['your_mobile' => 'phone', 'full_name' => 'name'],
            'list' => 'Webinar Dec', 'tag' => 'lp-webinar',
        ]);

        $this->submit($page, ['full_name' => '  Priya Shah ', 'Email' => 'Priya@Example.COM', 'your_mobile' => '098765 43210']);
        $lead = Lead::sole();
        $this->assertSame(LeadStatus::Pending, $lead->status);

        $this->wait(4);
        $this->assertSame([], $this->pabbly->received, 'nothing is sent during the 5-minute grace period');

        $this->wait(1); // 10:05, try 1
        $this->assertSame(LeadStatus::Sent, $lead->fresh()->status);
        $sent = $this->pabbly->receivedAt($client->pabbly_webhook_url);
        $this->assertCount(1, $sent);
        $this->assertSame([
            'lead_id' => $lead->id, 'name' => 'Priya Shah', 'email' => 'priya@example.com', 'phone' => '919876543210',
            'list' => 'Webinar Dec', 'tag' => 'lp-webinar', 'attempt' => 1,
        ], array_intersect_key($sent[0], array_flip(['lead_id', 'name', 'email', 'phone', 'list', 'tag', 'attempt'])));

        $this->wait(1); // 10:06, EngageFlow's webhook arrives
        $lead->refresh();
        $this->assertSame(LeadStatus::Synced, $lead->status);
        $this->assertSame('ef_1', $lead->engageflow_id);
        $this->assertTrue($lead->synced_at->equalTo(now()));

        $this->wait(60);
        $this->assertCount(1, $this->pabbly->received, 'a synced lead is never sent again');
        Notification::assertNothingSent();
    }

    #[Test]
    public function a_lead_that_reaches_engageflow_on_its_own_is_never_sent_to_pabbly(): void
    {
        [$client, $page] = $this->client('Coach Ravi');

        $this->submit($page, ['name' => 'Amit', 'email' => 'amit@example.com']);
        $this->wait(2);
        // The landing page also pushes to EngageFlow directly: no lead_ref, different case.
        $this->engageflowSends($client, ['id' => 'ef_direct', 'email' => 'AMIT@example.com'])->assertOk();

        $this->assertSame(LeadStatus::Synced, Lead::sole()->status);
        $this->wait(60);
        $this->assertSame([], $this->pabbly->received);
    }

    #[Test]
    public function engageflow_can_know_the_lead_before_the_landing_page_webhook_arrives(): void
    {
        [$client, $page] = $this->client('Coach Ravi');

        $this->engageflowSends($client, ['id' => 'ef_9', 'phone' => '+91 98765-43210'])->assertOk();
        $this->submit($page, ['name' => 'Neha', 'phone' => '9876543210']);

        $lead = Lead::sole();
        $this->assertSame([LeadStatus::Synced, 'ef_9'], [$lead->status, $lead->engageflow_id]);
        $this->wait(30);
        $this->assertSame([], $this->pabbly->received);
    }

    #[Test]
    public function matching_works_by_email_when_pabbly_does_not_save_our_lead_id(): void
    {
        [, $page] = $this->client('Coach Ravi');
        $this->pabbly->savesLeadRef = false;

        $this->submit($page, ['email' => 'ravi@example.com']);
        $this->wait(6);

        $this->assertSame(LeadStatus::Synced, Lead::sole()->status);
    }

    #[Test]
    public function clients_never_confirm_each_others_leads(): void
    {
        [$clientA, $pageA] = $this->client('Coach A');
        [$clientB, $pageB] = $this->client('Coach B');

        $this->submit($pageA, ['email' => 'same@example.com']);
        $this->submit($pageB, ['email' => 'same@example.com']);
        $leadA = Lead::where('client_id', $clientA->id)->sole();
        $leadB = Lead::where('client_id', $clientB->id)->sole();

        // Only client A's EngageFlow knows this person.
        $this->engageflowSends($clientA, ['id' => 'ef_a', 'email' => 'same@example.com'])->assertOk();
        $this->assertSame(LeadStatus::Synced, $leadA->fresh()->status);
        $this->assertSame(LeadStatus::Pending, $leadB->fresh()->status);

        $this->wait(6);

        $this->assertSame([], $this->pabbly->receivedAt($clientA->pabbly_webhook_url));
        $this->assertCount(1, $this->pabbly->receivedAt($clientB->pabbly_webhook_url));
        $this->assertSame(LeadStatus::Synced, $leadB->fresh()->status);
        $this->assertSame($clientB->id, EngageflowLead::where('engageflow_id', 'ef_1')->sole()->client_id);
    }

    #[Test]
    public function a_landing_page_can_use_its_own_pabbly_workflow(): void
    {
        [$client] = $this->client('Coach Ravi');
        $special = $this->page($client, ['pabbly_webhook_url' => $this->pabbly->urlFor($client, '/special')]);

        $this->submit($special, ['email' => 'vip@example.com']);
        $this->wait(6);

        $this->assertCount(1, $this->pabbly->receivedAt($special->pabbly_webhook_url));
        $this->assertSame([], $this->pabbly->receivedAt($client->pabbly_webhook_url));
        $this->assertSame(LeadStatus::Synced, Lead::sole()->status);
    }

    #[Test]
    public function one_person_on_two_landing_pages_is_one_lead_sent_once(): void
    {
        [$client, $webinar] = $this->client('Coach Ravi');
        $ebook = $this->page($client);

        $this->submit($webinar, ['email' => 'kiran@example.com']);
        $this->wait(1);
        $this->submit($ebook, ['email' => 'kiran@example.com', 'phone' => '9876500000']);

        $lead = Lead::sole();
        $this->assertCount(2, $lead->sources);
        $this->assertSame('919876500000', $lead->phone, 'details from the 2nd form fill in the gaps');

        $this->wait(10);
        $this->assertCount(1, $this->pabbly->received);
        $this->assertSame(LeadStatus::Synced, $lead->fresh()->status);
    }

    #[Test]
    public function a_busy_hour_with_many_clients_syncs_every_lead_once(): void
    {
        $pages = [];
        foreach (['Coach A', 'Coach B', 'Coach C'] as $name) {
            [, $pages[]] = $this->client($name);
        }

        for ($i = 1; $i <= 30; $i++) {
            $this->submit($pages[$i % 3], ['name' => "Person {$i}", 'email' => "person{$i}@example.com"]);
            if ($i % 5 === 0) {
                $this->wait(1); // leads keep coming in over a few minutes
            }
        }

        $this->wait(15);

        $this->assertSame(30, Lead::where('status', LeadStatus::Synced)->count());
        $this->assertCount(30, $this->pabbly->received);
        $this->assertSame(30, collect($this->pabbly->received)->pluck('payload.lead_id')->unique()->count());
        Notification::assertNothingSent();
    }
}
