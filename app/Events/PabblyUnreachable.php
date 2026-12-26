<?php

namespace App\Events;

use App\Models\Lead;
use App\Notifications\AlertNotification;
use App\Services\PabblyResult;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A send never reached Pabbly (connection, DNS or SSL error). Usually the
 * server's problem, not one client's: every send fails and uses a try while
 * it lasts. SendPabblyUnreachableAlert warns the team right away.
 *
 * Only plain, redacted data is queued: the lead may be deleted before the
 * listener runs, and the Pabbly URL must not sit in the jobs table.
 * $lead and $result are there only in the process that dispatched the event.
 */
class PabblyUnreachable
{
    use Dispatchable;

    public ?Lead $lead = null;

    public ?PabblyResult $result = null;

    public int $clientId;

    public string $clientName;

    public string $error;

    public function __construct(Lead $lead, PabblyResult $result)
    {
        $this->lead = $lead;
        $this->result = $result;
        $this->clientId = (int) $lead->client_id;
        $this->clientName = $lead->loadMissing('client')->client?->name ?? 'a deleted client';
        $this->error = AlertNotification::safeError((string) $result->error, 300);
    }

    public function __serialize(): array
    {
        return ['clientId' => $this->clientId, 'clientName' => $this->clientName, 'error' => $this->error];
    }
}
