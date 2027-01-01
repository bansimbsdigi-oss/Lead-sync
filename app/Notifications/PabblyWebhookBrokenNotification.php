<?php

namespace App\Notifications;

use App\Models\Client;

/** Sent straight away when a Pabbly webhook looks broken (no URL, or a 4xx). */
class PabblyWebhookBrokenNotification extends AlertNotification
{
    public function __construct(
        public Client $client,
        public ?string $landingPageName,
        public string $problem,
    ) {}

    public function subject(): string
    {
        return "{$this->client->name}: Pabbly webhook problem";
    }

    public function lines(): array
    {
        return [
            'Client: '.$this->client->name.($this->landingPageName ? ' (landing page: '.self::neutraliseLinks($this->landingPageName).')' : ''),
            'Problem: '.self::safeError($this->problem, 300),
            str_starts_with($this->problem, 'No Pabbly webhook URL')
                ? 'These leads wait, with no try used, until a Pabbly URL is added in the client or landing page settings.'
                : 'Until it is fixed, this client\'s leads cannot reach EngageFlow. They keep being retried (up to '
                    .config('leadsync.max_attempts').' tries each), so fix the Pabbly URL in the client or landing page settings soon.',
        ];
    }
}
