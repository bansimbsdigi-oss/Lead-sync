<?php

namespace App\Notifications;

use App\Models\Client;

/** The circuit breaker put a client's Pabbly sends on hold. */
class ClientAutoHeldNotification extends AlertNotification
{
    /** @param  string  $since  when the first unconfirmed send was made, for display */
    public function __construct(public Client $client, public int $unconfirmed, public string $since) {}

    public function subject(): string
    {
        return "{$this->client->name}: Pabbly sends put on hold";
    }

    public function lines(): array
    {
        return [
            "Pabbly accepted {$this->unconfirmed} lead(s) for this client, but EngageFlow hasn't confirmed any of them "
                ."and has sent no webhook since the first of those sends ({$this->since}).",
            'To avoid sending every lead 3 times (duplicate contacts, wasted Pabbly tasks), sends are now on hold. '
                .'New leads are still collected.',
            'Check: is the Pabbly workflow running and creating the contact? Is EngageFlow\'s webhook switched on, '
                .'with the same secret as in Lead Sync?',
            'When it\'s fixed, turn off "Hold Pabbly sends" for the client in the admin panel. Waiting leads are then sent, '
                .'and leads that failed meanwhile can be retried from the Leads page.',
        ];
    }
}
