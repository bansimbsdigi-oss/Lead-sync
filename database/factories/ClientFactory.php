<?php

namespace Database\Factories;

use App\Models\Client;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Client>
 */
class ClientFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'engageflow_webhook_secret' => fake()->sha256(),
            'pabbly_webhook_url' => 'https://connect.pabbly.com/workflow/sendwebhookdata/'.fake()->uuid(),
            'notify_channel' => 'mail',
            'notify_to' => fake()->safeEmail(),
            'is_active' => true,
            // Set, so a test's client without an address isn't put on hold by itself.
            'hold_sends' => false,
        ];
    }
}
