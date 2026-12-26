<?php

namespace Tests\Unit;

use App\Services\FieldMapper;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class FieldMapperTest extends TestCase
{
    private FieldMapper $mapper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mapper = new FieldMapper;
    }

    #[Test]
    public function it_uses_the_landing_page_mapping_first(): void
    {
        $payload = ['your_mobile' => '9876543210', 'mail_id' => 'a@b.com', 'phone' => '1111111111'];

        $result = $this->mapper->map($payload, ['your_mobile' => 'phone', 'mail_id' => 'email']);

        $this->assertSame('9876543210', $result['phone']);
        $this->assertSame('a@b.com', $result['email']);
    }

    #[Test]
    public function it_supports_nested_keys_in_the_mapping(): void
    {
        $payload = ['contact' => ['mobile' => '9876543210']];

        $this->assertSame('9876543210', $this->mapper->map($payload, ['contact.mobile' => 'phone'])['phone']);
    }

    #[Test]
    public function it_falls_back_to_common_field_names_case_insensitively(): void
    {
        $payload = ['Full Name' => 'Ravi Kumar', 'Email' => 'ravi@example.com', 'Mobile_Number' => '9876543210'];

        $this->assertSame(
            ['name' => 'Ravi Kumar', 'email' => 'ravi@example.com', 'phone' => '9876543210'],
            $this->mapper->map($payload),
        );
    }

    #[Test]
    public function it_builds_the_name_from_first_and_last_name(): void
    {
        $result = $this->mapper->map(['first_name' => 'Ravi', 'last_name' => 'Kumar']);

        $this->assertSame('Ravi Kumar', $result['name']);
    }

    #[Test]
    public function it_falls_back_when_the_mapped_field_is_empty(): void
    {
        $result = $this->mapper->map(['your_mobile' => '', 'phone' => '9876543210'], ['your_mobile' => 'phone']);

        $this->assertSame('9876543210', $result['phone']);
    }

    #[Test]
    public function it_returns_nulls_when_nothing_is_found(): void
    {
        $this->assertSame(
            ['name' => null, 'email' => null, 'phone' => null],
            $this->mapper->map(['message' => 'hello', 'phone' => ['not', 'scalar']]),
        );
    }
}
