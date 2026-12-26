<?php

namespace Tests\Unit;

use App\Services\EngageflowPayloadParser;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EngageflowPayloadParserTest extends TestCase
{
    private EngageflowPayloadParser $parser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = app(EngageflowPayloadParser::class);
    }

    #[Test]
    public function it_reads_a_flat_body(): void
    {
        [$r] = $this->parser->parse(['id' => 'ef_1', 'name' => 'Ravi', 'email' => 'a@x.com', 'mobile' => '9876543210']);

        $this->assertSame('ef_1', $r['engageflow_id']);
        $this->assertSame('Ravi', $r['name']);
        $this->assertSame('a@x.com', $r['email']);
        $this->assertSame('9876543210', $r['phone']);
        $this->assertNull($r['lead_ref']);
        $this->assertFalse($r['ignored']);
    }

    #[Test]
    public function it_reads_a_lead_nested_under_data_with_the_event_on_top(): void
    {
        [$r] = $this->parser->parse([
            'event' => 'lead.created',
            'id' => 'delivery_99', // the webhook's own id, not the lead's
            'data' => ['lead_id' => 555, 'email' => 'a@x.com', 'custom_fields' => ['lead_ref' => '42']],
        ]);

        $this->assertSame('555', $r['engageflow_id']);
        $this->assertSame(42, $r['lead_ref']);
        $this->assertSame('lead.created', $r['event']);
    }

    #[Test]
    public function it_reads_batches(): void
    {
        $this->assertCount(2, $this->parser->parse([['id' => 1], ['id' => 2], 'junk']));
        $this->assertCount(2, $this->parser->parse(['leads' => [['id' => 1], ['id' => 2]]]));
    }

    #[Test]
    public function it_marks_deleted_events_as_ignored(): void
    {
        [$r] = $this->parser->parse(['event' => 'Lead.Deleted', 'data' => ['id' => 1]]);

        $this->assertTrue($r['ignored']);
    }

    #[Test]
    public function it_builds_the_name_from_first_and_last_name(): void
    {
        [$r] = $this->parser->parse(['contact' => ['id' => 'c1', 'first_name' => 'Ravi', 'last_name' => 'Kumar']]);

        $this->assertSame('Ravi Kumar', $r['name']);
    }

    #[Test]
    public function a_non_numeric_lead_ref_is_ignored(): void
    {
        [$r] = $this->parser->parse(['id' => 1, 'lead_ref' => 'abc']);

        $this->assertNull($r['lead_ref']);
    }

    #[Test]
    public function the_keys_can_be_changed_in_config(): void
    {
        config([
            'leadsync.engageflow.id_keys' => ['ContactRef'],
            'leadsync.engageflow.fields.phone' => ['Details.WhatsApp'],
        ]);

        [$r] = app(EngageflowPayloadParser::class)->parse(['ContactRef' => 'X1', 'Details' => ['WhatsApp' => '9876543210']]);

        $this->assertSame('X1', $r['engageflow_id']);
        $this->assertSame('9876543210', $r['phone']);
    }
}
