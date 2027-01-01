<?php

namespace App\Jobs;

use App\Console\Commands\ReconcileLeads;
use App\Enums\LeadEventType;
use App\Enums\LeadStatus;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\LeadEvent;
use App\Models\LeadField;
use App\Models\WebhookLog;
use App\Notifications\AlertNotification;
use App\Services\FieldMapper;
use App\Services\LeadFieldExtractor;
use App\Services\LeadFieldNamer;
use App\Services\LeadMatcher;
use App\Services\LeadNormalizer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Turns a saved landing page webhook into a lead:
 *   map fields → clean → keep the other fields → find or create the lead → check EngageFlow → PENDING or SYNCED.
 */
class ProcessLpLead implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> seconds between retries */
    public array $backoff = [10, 60];

    public function __construct(public int $webhookLogId) {}

    public function handle(FieldMapper $mapper, LeadNormalizer $normalizer, LeadMatcher $matcher, LeadFieldExtractor $extractor): void
    {
        $log = WebhookLog::with('landingPage.client')->find($this->webhookLogId);

        if (! $log || $log->processed_at) {
            return; // already handled (e.g. the job ran twice)
        }

        $page = $log->landingPage;

        if (! $page) {
            $log->update(['processed_at' => now(), 'error' => 'Landing page was deleted before processing.']);

            return;
        }

        $data = $normalizer->normalize($mapper->map($log->payload ?? [], $page->field_mapping));

        // Outside the lock and its transaction: it may add new field names.
        $fields = $extractor->extract($log->payload ?? [], $page->field_mapping, $page->client_id);

        if (! $data['email'] && ! $data['phone']) {
            $this->createLead($page, $data, $fields, $log, LeadStatus::Invalid);
            $log->update(['processed_at' => now(), 'error' => 'No valid email or phone found in the submission.']);

            return;
        }

        // One lead per person per client: lock the client so two submissions
        // from the same person at the same moment can't create two leads.
        $leadId = Cache::lock("lead-upsert:client:{$page->client_id}", 15)->block(10, function () use ($page, $data, $fields, $log, $matcher) {
            $lead = $this->findExisting($page->client_id, $data);

            // Row lock: the lead can't be confirmed and deleted halfway through the merge.
            $lead = $lead ? DB::transaction(function () use ($lead, $page, $data, $fields, $log) {
                $current = Lead::whereKey($lead->id)->lockForUpdate()->first(); // null: just deleted

                if ($current) {
                    $this->mergeIntoExisting($current, $page, $data, $fields, $log);
                }

                return $current;
            }) : null;

            if (! $lead) {
                // The same post again, after EngageFlow confirmed it: nothing to send.
                if (Lead::wasJustConfirmed($page->client_id, $page->id, $data['email'], $data['phone'], $log->created_at)) {
                    return null;
                }

                $lead = $this->createLead($page, $data, $fields, $log, LeadStatus::Pending);
            }

            if (! $lead->isClosed()) {
                $this->checkEngageflowOrWait($lead, $matcher);
            }

            return $lead->id;
        });

        $log->update(['processed_at' => now(), 'error' => null]);

        // Not in EngageFlow: with no waiting time set, send it to Pabbly now
        // (after the client lock is released) instead of on the next minute.
        if ($leadId !== null && (int) config('leadsync.grace_minutes') === 0) {
            $this->sendNow($leadId);
        }
    }

    public function failed(Throwable $e): void
    {
        try {
            WebhookLog::whereKey($this->webhookLogId)->update(['error' => AlertNotification::safeError($e->getMessage(), 1000)]);
        } catch (Throwable $inner) {
            report($inner);
        }
    }

    /**
     * Same person for the same client: matched by email first, then phone.
     * A phone only links them when the emails don't disagree: family members
     * and offices share phones, but not email addresses.
     */
    private function findExisting(int $clientId, array $data): ?Lead
    {
        $base = fn () => Lead::where('client_id', $clientId)->oldest();

        return ($data['email'] ? $base()->where(LeadMatcher::hasDetail('email', $data['email']))->first() : null)
            ?? ($data['phone'] ? $base()
                ->where(LeadMatcher::hasDetail('phone', $data['phone']))
                ->when($data['email'], fn ($q) => $q->whereNull('email'))
                ->first() : null);
    }

    private function createLead(LandingPage $page, array $data, array $fields, WebhookLog $log, LeadStatus $status): Lead
    {
        $leadFields = array_slice($fields, 0, (int) config('leadsync.max_lead_fields'), true);

        $lead = Lead::create([
            ...$data,
            'client_id' => $page->client_id,
            'landing_page_id' => $page->id,
            'raw_payload' => $log->payload,
            'fields' => $leadFields ?: null,
            'status' => $status,
        ]);

        $lead->sources()->create(['landing_page_id' => $page->id, 'email' => $data['email'], 'phone' => $data['phone'], 'fields' => $fields ?: null, 'submitted_at' => $log->created_at]);

        $status === LeadStatus::Invalid
            ? LeadEvent::record($lead, LeadEventType::Invalid, 'No usable email or phone, so it is never sent')
            : LeadEvent::record($lead, LeadEventType::Received, "Received from {$page->name}");

        return $lead;
    }

    /** A repeat submission: record the page it came from and take over its newer details. */
    private function mergeIntoExisting(Lead $lead, LandingPage $page, array $data, array $fields, WebhookLog $log): void
    {
        // The same form post delivered twice: same page, same details, moments apart.
        $isDuplicateDelivery = $lead->sources()
            ->where('landing_page_id', $page->id)
            ->where('email', $data['email'])
            ->where('phone', $data['phone'])
            ->where('submitted_at', '>=', $log->created_at->copy()->subMinutes((int) config('leadsync.duplicate_window_minutes')))
            ->exists();

        // False for an older submission that is only processed now.
        $isNewest = ! $lead->sources()->where('submitted_at', '>', $log->created_at)->exists();

        if (! $isDuplicateDelivery) {
            // Keeps this sign-up's own email and phone, even when they differ from the lead's.
            $lead->sources()->create(['landing_page_id' => $page->id, 'email' => $data['email'], 'phone' => $data['phone'], 'fields' => $fields ?: null, 'submitted_at' => $log->created_at]);
        }

        // The newest sign-up's details are sent; older ones stay in the sources
        // for matching. Otherwise only fill in what is missing.
        $overwrite = $isNewest && ! $isDuplicateDelivery;

        // A phone-only sign-up on a lead that has an email may be someone else
        // sharing the phone: it doesn't rename the lead.
        $rename = $overwrite && ($data['email'] !== null || ! $lead->email);

        $changes = array_filter([
            'name' => $rename || ! $lead->name ? $data['name'] : null,
            'email' => $overwrite || ! $lead->email ? $data['email'] : null,
            'phone' => $overwrite || ! $lead->phone ? $data['phone'] : null,
        ]);

        // Reopened with a fresh set of tries, sent for this page (its Pabbly URL,
        // list and tag):
        //   - Failed: the person signed up again, so try again.
        //   - Synced, on a different page: a new campaign. They are in EngageFlow
        //     already, but not with this page's list or tag.
        // A Synced lead signing up again on the same page stays done.
        $reopen = ! $isDuplicateDelivery && match ($lead->status) {
            LeadStatus::Failed => true,
            LeadStatus::Synced => $lead->landing_page_id !== $page->id,
            default => false,
        };

        if ($reopen) {
            $changes += [
                'status' => LeadStatus::Pending, 'attempt_count' => 0, 'next_check_at' => null,
                'notified_at' => null, 'landing_page_id' => $page->id,
                'wait_restarted_at' => now(), // the wait for EngageFlow starts over
            ];
        }

        // A new round of tries: what was sent before says nothing about it. A
        // repeat sign-up on a lead that is still open is not sent again, so
        // the proof of its earlier send has to stay.
        if ($reopen) {
            $changes['first_sent_at'] = null;
        }

        // The other fields: the newest sign-up's values win. An older one, a
        // repeated delivery or maybe someone else on the same phone (see
        // $rename) only adds what is missing, up to the limit per lead.
        // array_replace, not array_merge: a key like "1" must not be renumbered.
        $current = $this->underIncomingKeys($lead->fields ?? [], $fields);
        $room = max(0, (int) config('leadsync.max_lead_fields') - count($current));
        $merged = array_replace(
            $current,
            $rename ? array_intersect_key($fields, $current) : [],
            array_slice(array_diff_key($fields, $current), 0, $room, true),
        );

        if ($rename) {
            $merged = $this->withoutMergingKeys($merged, $fields);
        }

        if ($merged !== ($lead->fields ?? [])) {
            $changes['fields'] = $merged;
        }

        if ($changes) {
            $lead->update($changes);
        }

        if (! $isDuplicateDelivery) {
            LeadEvent::record($lead, LeadEventType::Received, "Signed up again on {$page->name}".($reopen ? ', so it is sent again' : ''));
        }
    }

    /**
     * While "city" is being merged into "town", a new "town" value replaces the
     * old "city" one. Left there, the merge job would keep both for good.
     */
    private function withoutMergingKeys(array $merged, array $incoming): array
    {
        foreach (LeadField::where('merging', true)->get() as $field) {
            if (array_key_exists($field->finalField()->key, $incoming) && ! array_key_exists($field->key, $incoming)) {
                unset($merged[$field->key]);
            }
        }

        return $merged;
    }

    /**
     * One field, one key: a value the lead holds under another spelling of an
     * incoming name (an unlisted field, or one saved as "budgetrange" before)
     * moves to the incoming key.
     */
    private function underIncomingKeys(array $current, array $incoming): array
    {
        $keys = [];

        foreach (array_keys($incoming) as $key) {
            $keys[LeadFieldNamer::matchKey((string) $key)] = $key;
        }

        foreach (array_keys(array_diff_key($current, $incoming)) as $old) {
            $key = $keys[LeadFieldNamer::matchKey((string) $old)] ?? null;

            if ($key !== null && ! array_key_exists($key, $current)) {
                $current[$key] = $current[$old];
                unset($current[$old]);
            }
        }

        return $current;
    }

    /**
     * The first try, straight away. Same rules as the every-minute check: an
     * open lead whose check time has come, of a client that isn't on hold or
     * turned off, claimed under its lock so it can't be sent twice. Anything
     * else is left to the every-minute check.
     */
    private function sendNow(int $leadId): void
    {
        $attempts = Cache::lock("lead:{$leadId}", 10)->get(function () use ($leadId) {
            $lead = Lead::with('client', 'landingPage')->find($leadId); // gone if it was matched

            if (! $lead || $lead->isClosed() || $lead->next_check_at?->isFuture()
                || ! $lead->client?->is_active || $lead->client->hold_sends
                || $lead->attempt_count >= (int) config('leadsync.max_attempts')
                || ! $lead->hasPabblyAddress() // waits for one (see ReconcileLeads)
                || ! $lead->engageflowHasSpoken()) {
                return null;
            }

            $lead->update(['next_check_at' => now()->addMinutes(ReconcileLeads::CLAIM_MINUTES)]);

            return $lead->attempt_count;
        });

        if ($attempts !== null && $attempts !== false) {
            SendLeadToPabbly::dispatch($leadId, $attempts);
        }
    }

    /** Already in EngageFlow? Then it's done. Otherwise wait for the grace period. */
    private function checkEngageflowOrWait(Lead $lead, LeadMatcher $matcher): void
    {
        if ($efLead = $matcher->findInEngageflow($lead)) {
            // Under the lead's lock, like every other status change, so a send in
            // progress can't write "Sent" over it. If it stays busy, the next
            // reconcile run confirms it instead.
            $confirmed = Cache::lock("lead:{$lead->id}", 10)->get(function () use ($lead, $efLead) {
                $current = $lead->fresh(); // null if it was confirmed and deleted meanwhile

                if ($current && in_array($current->status, LeadStatus::matchable(), true)) {
                    $current->markSynced($efLead);
                }

                return true;
            });

            if ($confirmed) {
                return;
            }
            // Busy: fall through, so the lead still gets a check time and
            // reconcile confirms it (it re-checks EngageFlow before any send).
        }

        if ($lead->status === LeadStatus::Pending && ! $lead->next_check_at) {
            $lead->update(['next_check_at' => now()->addMinutes((int) config('leadsync.grace_minutes'))]);
        }
    }
}
