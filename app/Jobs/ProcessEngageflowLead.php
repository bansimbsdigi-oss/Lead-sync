<?php

namespace App\Jobs;

use App\Enums\LeadStatus;
use App\Models\EngageflowLead;
use App\Models\Lead;
use App\Models\WebhookLog;
use App\Notifications\AlertNotification;
use App\Services\EngageflowPayloadParser;
use App\Services\LeadMatcher;
use App\Services\LeadNormalizer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Saves the lead(s) EngageFlow reported into our local copy, then marks any
 * of our waiting leads they confirm as SYNCED.
 */
class ProcessEngageflowLead implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Most per-contact notes kept on the webhook log, and their most bytes. */
    private const MAX_NOTES = 20;

    private const MAX_NOTE_BYTES = 8000;

    /** @var array<int, int> */
    public array $backoff = [10, 60];

    public function __construct(public int $webhookLogId) {}

    public function handle(EngageflowPayloadParser $parser, LeadNormalizer $normalizer, LeadMatcher $matcher): void
    {
        $log = WebhookLog::find($this->webhookLogId);

        if (! $log || $log->processed_at) {
            return;
        }

        if (! $log->client_id) {
            $log->update(['processed_at' => now(), 'error' => 'Client was deleted before processing.']);

            return;
        }

        $notes = [];

        foreach ($parser->parse($log->payload ?? []) as $i => $record) {
            if ($record['ignored']) {
                $notes[] = "Record {$i}: ignored event \"{$record['event']}\".";

                if (str_contains(strtolower((string) $record['event']), 'delete')) {
                    $this->forgetContact($log, $record, $normalizer->normalize($record));
                }

                continue;
            }

            $clean = $normalizer->normalize($record);

            if (! $clean['email'] && ! $clean['phone'] && ! $record['lead_ref']) {
                $notes[] = "Record {$i}: no email, phone or lead reference; saved but can't be matched.";
            }

            $efLead = $this->saveEngageflowLead($log, $record, $clean);

            foreach ($this->confirmWaitingLeads($efLead, $matcher) as $note) {
                $notes[] = "Record {$i}: {$note}";
            }

            // A later event for a contact whose lead is already gone: don't keep
            // the person's details around. With a grace period it may be about a
            // sign-up that has not reached us yet, so it is kept for a few
            // minutes (leads:reconcile deletes it).
            if ($efLead->exists && config('leadsync.delete_matched_leads') && ! $matcher->keepsUsedContacts() && $matcher->hasConfirmed($efLead)) {
                $efLead->delete();
            }
        }

        $log->update(['processed_at' => now(), 'error' => $this->summary($notes)]);
    }

    public function failed(Throwable $e): void
    {
        try {
            WebhookLog::whereKey($this->webhookLogId)->update(['error' => AlertNotification::safeError($e->getMessage(), 1000)]);
        } catch (Throwable $inner) {
            report($inner);
        }
    }

    /** The column holds 65,535 bytes, and a batch has a note per contact. */
    private function summary(array $notes): ?string
    {
        if (! $notes) {
            return null;
        }

        $more = count($notes) - self::MAX_NOTES;
        $text = implode(' ', array_slice($notes, 0, self::MAX_NOTES)).($more > 0 ? " and {$more} more" : '');

        return mb_strcut($text, 0, self::MAX_NOTE_BYTES, 'UTF-8');
    }

    /** Deleted in EngageFlow: our copy must not confirm anything any more. */
    private function forgetContact(WebhookLog $log, array $record, array $clean): void
    {
        EngageflowLead::where('client_id', $log->client_id)
            ->where('engageflow_id', $this->contactId($record, $clean))
            ->where('received_at', '<=', $log->created_at) // not a newer report, if this one is late
            ->delete();
    }

    /**
     * EngageFlow's id, or without one a stable stand-in so repeats update the
     * same row. Built from the email, else the phone: lead_ref only counts when
     * there is neither, as the same contact may be reported with and without it.
     */
    private function contactId(array $record, array $clean): string
    {
        $phone = $clean['email'] ? '' : ($clean['phone'] ?? '');
        $leadRef = $clean['email'] || $clean['phone'] ? '' : ($record['lead_ref'] ?? '');
        $engageflowId = $record['engageflow_id']
            ?? 'noid:'.sha1(($clean['email'] ?? '').'|'.$phone.'|'.$leadRef);

        // The column holds 191; stays stable for repeats.
        return strlen($engageflowId) > 191 ? 'long:'.sha1($engageflowId) : $engageflowId;
    }

    private function saveEngageflowLead(WebhookLog $log, array $record, array $clean): EngageflowLead
    {
        $engageflowId = $this->contactId($record, $clean);

        $efLead = EngageflowLead::firstOrNew(['client_id' => $log->client_id, 'engageflow_id' => $engageflowId]);

        // An update may leave out fields; keep what we already know.
        $known = array_filter([
            'name' => $clean['name'],
            'email' => $clean['email'],
            'phone' => $clean['phone'],
            'lead_ref' => $record['lead_ref'],
        ], fn ($value) => $value !== null);

        // An older webhook processed late only fills gaps: newer data stays.
        if ($efLead->exists && $efLead->received_at->gt($log->created_at)) {
            $efLead->fill(array_filter($known, fn ($field) => $efLead->{$field} === null, ARRAY_FILTER_USE_KEY));
        } else {
            $efLead->fill($known);
            $efLead->raw_payload = $record['raw'];
            $efLead->received_at = $log->created_at;
            $efLead->engageflow_at = $record['engageflow_at']; // null if this report has none
        }

        $efLead->save();

        return $efLead;
    }

    /** Cache key of a day's count of a client's contacts dated outside the allowed time. */
    public static function misdatedKey(int $clientId, Carbon $day): string
    {
        return "ef-misdated:{$clientId}:{$day->toDateString()}";
    }

    private function countMisdated(int $clientId): void
    {
        $key = self::misdatedKey($clientId, now());
        Cache::add($key, 0, now()->addDays(2));
        Cache::increment($key);
    }

    /**
     * @return list<string> notes about matching leads left unconfirmed
     */
    private function confirmWaitingLeads(EngageflowLead $efLead, LeadMatcher $matcher): array
    {
        $notes = [];

        if ($contradicted = $matcher->findContradictedLead($efLead)) {
            $notes[] = "lead {$contradicted->id} not confirmed: lead_ref matches but the email is different.";
        }

        $leads = $matcher->findOpenLeads($efLead);

        if ($leads->isEmpty()) {
            $misdated = $matcher->findMisdatedLead($efLead);
            $date = ($efLead->engageflow_at ?? $efLead->received_at)->toIso8601String();

            if (! $misdated) {
                return $notes;
            }

            $this->countMisdated($efLead->client_id); // for leads:health-check

            return [...$notes, "lead {$misdated->id} not confirmed: contact date {$date} is outside the allowed time."];
        }

        foreach ($leads as $lead) {
            // Same lock the reconcile job uses, so we never confirm and resend at once.
            Cache::lock("lead:{$lead->id}", 10)->block(5, function () use ($lead, $efLead, $matcher) {
                $lead = $lead->fresh(); // null if it was confirmed and deleted meanwhile

                if ($lead && in_array($lead->status, LeadStatus::matchable(), true) && $matcher->canConfirm($efLead, $lead)) {
                    $lead->markSynced($efLead);
                }
            });
        }

        return $notes;
    }
}
