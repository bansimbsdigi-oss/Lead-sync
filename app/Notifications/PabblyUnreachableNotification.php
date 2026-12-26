<?php

namespace App\Notifications;

use App\Models\Client;

/** Sent straight away when a send could not reach Pabbly at all. */
class PabblyUnreachableNotification extends AlertNotification
{
    public function __construct(
        public Client $client,
        public string $error,
    ) {}

    public function subject(): string
    {
        return 'Lead Sync cannot reach Pabbly';
    }

    public function lines(): array
    {
        return [
            'Several sends to Pabbly in the last few minutes never reached it. The latest (for '.$this->client->name.'):',
            self::safeError($this->error, 300),
            'If this is a connection, DNS or SSL problem on our server, every client\'s sends fail while it lasts, '
                .'and each one uses up a try (leads are marked Failed after '.config('leadsync.max_attempts').' tries). '
                .'Check that the server can reach connect.pabbly.com: php artisan leadsync:check --network',
            'Turning a client\'s "Hold Pabbly sends" on pauses its sends without using tries.',
        ];
    }
}
