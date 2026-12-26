<?php

namespace App\Notifications;

use App\Models\Client;

/** A health check found something that looks switched off or broken. */
class ClientHealthNotification extends AlertNotification
{
    /** @param list<string> $problems */
    public function __construct(public Client $client, public array $problems) {}

    public function subject(): string
    {
        return "{$this->client->name}: health check warning";
    }

    public function lines(): array
    {
        return array_map(fn (string $problem) => '• '.$problem, $this->problems);
    }
}
