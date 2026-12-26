<?php

namespace Database\Factories;

use App\Enums\LeadStatus;
use App\Models\LandingPage;
use App\Models\Lead;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Lead>
 */
class LeadFactory extends Factory
{
    public function definition(): array
    {
        return [
            'landing_page_id' => LandingPage::factory(),
            'client_id' => fn (array $attributes) => LandingPage::find($attributes['landing_page_id'])->client_id,
            'name' => fake()->name(),
            'email' => strtolower(fake()->unique()->safeEmail()),
            'phone' => '91'.fake()->unique()->numerify('9#########'),
            'raw_payload' => [],
            'status' => LeadStatus::Pending,
            'attempt_count' => 0,
            'next_check_at' => now(),
        ];
    }

    public function sent(int $attempts = 1): static
    {
        return $this->state(['status' => LeadStatus::Sent, 'attempt_count' => $attempts]);
    }
}
