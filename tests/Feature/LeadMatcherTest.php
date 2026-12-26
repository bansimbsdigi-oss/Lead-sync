<?php

namespace Tests\Feature;

use App\Enums\LeadStatus;
use App\Models\Client;
use App\Models\EngageflowLead;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Services\LeadMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LeadMatcherTest extends TestCase
{
    use RefreshDatabase;

    private LeadMatcher $matcher;

    private Client $client;

    private LandingPage $page;

    protected function setUp(): void
    {
        parent::setUp();
        $this->matcher = new LeadMatcher;
        $this->client = Client::factory()->create();
        $this->page = LandingPage::factory()->for($this->client)->create();
    }

    private function lead(array $attributes = []): Lead
    {
        return Lead::factory()->for($this->page)->create(['client_id' => $this->client->id, ...$attributes]);
    }

    private function efLead(array $attributes = []): EngageflowLead
    {
        return EngageflowLead::factory()->for($this->client)->create($attributes);
    }

    #[Test]
    public function it_matches_by_lead_ref_first(): void
    {
        $lead = $this->lead(['email' => 'a@x.com', 'phone' => '919000000001']);
        $byEmail = $this->efLead(['email' => 'a@x.com']);
        $byRef = $this->efLead(['lead_ref' => $lead->id, 'email' => null, 'received_at' => now()->addMinute()]);

        $this->assertTrue($this->matcher->findInEngageflow($lead)->is($byRef));
        $this->assertNotNull($byEmail);
    }

    #[Test]
    public function it_matches_by_email_then_phone(): void
    {
        $lead = $this->lead(['email' => 'a@x.com', 'phone' => '919000000001']);
        $this->assertNull($this->matcher->findInEngageflow($lead));

        $byPhone = $this->efLead(['email' => null, 'phone' => '919000000001']);
        $this->assertTrue($this->matcher->findInEngageflow($lead)->is($byPhone));

        $byEmail = $this->efLead(['email' => 'a@x.com', 'phone' => null]);
        $this->assertTrue($this->matcher->findInEngageflow($lead)->is($byEmail));
    }

    #[Test]
    public function it_never_matches_on_empty_fields(): void
    {
        $lead = $this->lead(['email' => null, 'phone' => '919000000001']);
        $this->efLead(['email' => null, 'phone' => '919000000002']);

        $this->assertNull($this->matcher->findInEngageflow($lead));
    }

    #[Test]
    public function it_never_matches_across_clients(): void
    {
        $lead = $this->lead(['email' => 'a@x.com']);
        EngageflowLead::factory()->create(['email' => 'a@x.com']); // another client

        $this->assertNull($this->matcher->findInEngageflow($lead));

        $otherClientEf = EngageflowLead::factory()->create(['lead_ref' => $lead->id]);
        $this->assertNull($this->matcher->findInEngageflow($lead));
        $this->assertNull($this->matcher->findOpenLead($otherClientEf));
    }

    #[Test]
    public function it_finds_the_open_lead_an_engageflow_lead_confirms(): void
    {
        $lead = $this->lead(['email' => 'a@x.com', 'status' => LeadStatus::Sent]);

        $this->assertTrue($this->matcher->findOpenLead($this->efLead(['email' => 'a@x.com']))->is($lead));
        $this->assertTrue($this->matcher->findOpenLead($this->efLead(['lead_ref' => $lead->id, 'email' => null]))->is($lead));
    }

    #[Test]
    public function a_late_engageflow_lead_still_confirms_a_failed_lead(): void
    {
        $lead = $this->lead(['email' => 'a@x.com', 'status' => LeadStatus::Failed]);

        $this->assertTrue($this->matcher->findOpenLead($this->efLead(['email' => 'a@x.com']))->is($lead));
    }

    #[Test]
    public function it_ignores_leads_that_are_already_synced_or_invalid(): void
    {
        $this->lead(['email' => 'a@x.com', 'status' => LeadStatus::Synced]);
        $this->lead(['email' => 'b@x.com', 'status' => LeadStatus::Invalid]);

        $this->assertNull($this->matcher->findOpenLead($this->efLead(['email' => 'a@x.com'])));
        $this->assertNull($this->matcher->findOpenLead($this->efLead(['email' => 'b@x.com'])));
    }
}
