<?php

namespace Database\Factories;

use App\Models\Client;
use App\Models\EngageflowLead;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EngageflowLead>
 */
class EngageflowLeadFactory extends Factory
{
    public function definition(): array
    {
        return [
            'client_id' => Client::factory(),
            'engageflow_id' => 'ef_'.fake()->unique()->uuid(),
            'lead_ref' => null,
            'name' => fake()->name(),
            'email' => strtolower(fake()->unique()->safeEmail()),
            'phone' => '91'.fake()->unique()->numerify('9#########'),
            'raw_payload' => [],
            'received_at' => now(),
        ];
    }
}
