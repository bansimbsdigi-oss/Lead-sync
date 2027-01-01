<?php

namespace App\Services;

use App\Enums\LeadEventType;
use App\Enums\LeadStatus;
use App\Models\Lead;
use App\Models\LeadEvent;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;

/** Manual "Retry" from the admin panel: gives a lead a fresh set of tries. */
class LeadRetrier
{
    public function canRetry(Lead $lead): bool
    {
        return in_array($lead->status, [LeadStatus::Failed, LeadStatus::Sent, LeadStatus::Pending], true);
    }

    public function retry(Lead $lead): bool
    {
        if (! $this->canRetry($lead)) {
            return false;
        }

        // Same lock as the send job: a send in progress finishes first, so it can't
        // write its try count over the reset. False if the lead stays busy.
        try {
            return (bool) Cache::lock("lead:{$lead->id}", 10)->block(5, function () use ($lead) {
                $lead->refresh();

                if (! $this->canRetry($lead)) {
                    return false; // confirmed meanwhile
                }

                $lead->update([
                    'status' => LeadStatus::Pending,
                    'attempt_count' => 0,
                    'next_check_at' => now(), // picked up by the next leads:reconcile run
                    'wait_restarted_at' => now(), // the wait for EngageFlow starts over
                    'notified_at' => null,
                ]);

                $by = auth()->user();
                LeadEvent::record($lead, LeadEventType::Retried, $by ? "Retried by {$by->name}" : 'Retried', $by);

                return true;
            });
        } catch (LockTimeoutException) {
            return false; // a send is still running: try again in a moment
        } catch (ModelNotFoundException) {
            return false; // confirmed and deleted meanwhile
        }
    }
}
