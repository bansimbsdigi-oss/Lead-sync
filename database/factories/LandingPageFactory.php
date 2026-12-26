<?php

namespace Database\Factories;

use App\Models\Client;
use App\Models\LandingPage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LandingPage>
 */
class LandingPageFactory extends Factory
{
    public function definition(): array
    {
        return [
            'client_id' => Client::factory(),
            'name' => fake()->words(2, true),
            'url' => fake()->url(),
            'field_mapping' => null,
            'pabbly_webhook_url' => null,
            'list' => null,
            'tag' => null,
            'campaign' => null,
            'is_active' => true,
        ];
    }
}
