<?php

namespace App\Events;

use App\Models\Lead;
use App\Notifications\AlertNotification;
use App\Services\PabblyResult;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A send to Pabbly failed in a way retries won't fix (no URL, or a 4xx).
 * SendPabblyWebhookBrokenAlert turns it into an alert right away.
 *
 * Only plain, redacted data is queued: the lead may be deleted before the
 * listener runs, and the Pabbly URL must not sit in the jobs table.
 * $lead and $result are there only in the process that dispatched the event.
 */
class PabblyWebhookBroken
{
    use Dispatchable;

    public ?Lead $lead = null;

    public ?PabblyResult $result = null;

    public int $clientId;

    public string $clientName;

    public ?string $landingPageName;

    public string $problem;

    /** Tells broken addresses apart without queuing one. */
    public ?string $urlHash = null;

    /** No address is set at all: nothing was sent. Reported less often. */
    public bool $noAddress = false;

    public function __construct(Lead $lead, PabblyResult $result)
    {
        $this->lead = $lead;
        $this->result = $result;
        $lead->loadMissing('client', 'landingPage');
        $this->clientId = (int) $lead->client_id;
        $this->clientName = $lead->client?->name ?? 'a deleted client';
        $this->landingPageName = $lead->landingPage?->name;
        $this->problem = AlertNotification::safeError($result->summary(), 300);
        $this->urlHash = sha1((string) $result->url);
        $this->noAddress = $result->url === null;
    }

    public function __serialize(): array
    {
        return [
            'clientId' => $this->clientId,
            'clientName' => $this->clientName,
            'landingPageName' => $this->landingPageName,
            'problem' => $this->problem,
            'urlHash' => $this->urlHash,
            'noAddress' => $this->noAddress,
        ];
    }
}
