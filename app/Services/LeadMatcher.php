<?php

namespace App\Services;

use App\Enums\LeadStatus;
use App\Models\EngageflowLead;
use App\Models\Lead;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Matches our leads with EngageFlow's leads, always inside one client.
 *
 * Order of rules:
 *   1. our lead id (if Pabbly saved it into EngageFlow as "lead_ref")
 *   2. email
 *   3. phone
 *
 * A contact EngageFlow already had for other reasons must not swallow a sign-up
 * that was never sent. So the contact's date (EngageFlow's own, else when we
 * got its webhook) must be from about the sign-up on:
 *   - at most "early_webhook_seconds" before it (the form may also post to
 *     EngageFlow, which can be quicker than our copy), or, for a sign-up we
 *     have already sent to Pabbly, after that send
 *   - for one not sent yet, at most the grace period (plus that allowance)
 *     after it
 *   - for one sent late (client on hold), only from that allowance before the
 *     first send: see dateWindow()
 *
 * A contact that has already confirmed a lead also has to be reported again
 * after that lead's latest sign-up (see usedContactSince()).
 *
 * A lead_ref only counts when the contact's email doesn't contradict the lead's.
 */
class LeadMatcher
{
    /** Table of EngageFlow contacts that have already confirmed a lead. */
    public const USED_CONTACTS = 'used_engageflow_contacts';

    /** Is this lead already in EngageFlow? */
    public function findInEngageflow(Lead $lead): ?EngageflowLead
    {
        $date = 'COALESCE(engageflow_at, received_at)';
        $base = function (bool $byRef) use ($lead, $date): Builder {
            // Only contacts dated around this sign-up count: an older one is the
            // same person from an earlier campaign (for a reopened lead, even
            // one carrying this lead's own id).
            [$since, $until] = $this->dateWindow($lead, $byRef);
            $usedSince = $this->usedContactSince($lead, $byRef);

            return EngageflowLead::query()
                ->where('client_id', $lead->client_id)
                ->whereRaw("{$date} >= ?", [$since])
                ->when($until, fn (Builder $q) => $q->whereRaw("{$date} <= ?", [$until]))
                ->where(fn (Builder $q) => $q
                    ->whereNotExists(fn ($used) => $used->from(self::USED_CONTACTS)
                        ->where(self::USED_CONTACTS.'.client_id', $lead->client_id)
                        ->whereColumn(self::USED_CONTACTS.'.engageflow_id', 'engageflow_leads.engageflow_id'))
                    ->when($usedSince, fn ($q) => $q->orWhere('received_at', '>=', $usedSince)))
                // One report never confirms one lead and later a second,
                // unsent one. (With matched leads deleted, so is the report.)
                ->when($this->firstSendAt($lead, $byRef) === null, fn (Builder $q) => $q
                    ->whereNotExists(fn ($other) => $other->from('leads')
                        ->where('leads.client_id', $lead->client_id)
                        ->where('leads.id', '!=', $lead->id)
                        ->where('leads.status', LeadStatus::Synced->value)
                        ->whereColumn('leads.engageflow_id', 'engageflow_leads.engageflow_id')
                        ->whereColumn('leads.synced_at', '>=', 'engageflow_leads.received_at')))
                ->oldest('received_at');
        };

        // The lead's own details plus any new ones from repeat sign-ups.
        $emails = $this->detailsOf($lead, 'email');
        $phones = $this->detailsOf($lead, 'phone');
        $sameEmail = fn (Builder $q) => $q->where(fn (Builder $q) => $q->whereNull('email')->orWhereIn('email', $emails));

        // Most waiting leads have no contact at all: one query says so, before
        // the date rules below (several queries for each). All three rules need
        // one of these, so nothing is missed.
        if (! EngageflowLead::query()
            ->where('client_id', $lead->client_id)
            ->where(fn (Builder $q) => $q->where('lead_ref', $lead->id)->orWhereIn('email', $emails)->orWhereIn('phone', $phones))
            ->exists()) {
            return null;
        }

        // By lead_ref or phone only if EngageFlow's contact has no email, or one
        // of ours: a different email is a different person.
        return $base(byRef: true)->where('lead_ref', $lead->id)->when($emails, $sameEmail)->first()
            ?? ($emails ? $base(byRef: false)->whereIn('email', $emails)->first() : null)
            ?? ($phones ? $base(byRef: false)->whereIn('phone', $phones)->when($emails, $sameEmail)->first() : null);
    }

    /**
     * Should a new report of a contact that has already confirmed a lead be
     * kept for a while? Only with a grace period: the sign-up it is about may
     * not have reached us yet.
     */
    public function keepsUsedContacts(): bool
    {
        return (int) config('leadsync.grace_minutes') > 0;
    }

    /**
     * Deletes reports of already used contacts that are too old to confirm a
     * sign-up still on its way. Returns how many were deleted.
     */
    public function forgetOldUsedContacts(): int
    {
        if (! config('leadsync.delete_matched_leads') || ! $this->keepsUsedContacts()) {
            return 0;
        }

        return EngageflowLead::query()
            ->where('received_at', '<', now()->subMinutes((int) config('leadsync.grace_minutes') + 1))
            ->whereExists(fn ($used) => $used->from(self::USED_CONTACTS)
                ->whereColumn(self::USED_CONTACTS.'.client_id', 'engageflow_leads.client_id')
                ->whereColumn(self::USED_CONTACTS.'.engageflow_id', 'engageflow_leads.engageflow_id'))
            ->delete();
    }

    /**
     * Forgets contacts that last confirmed a lead long ago. Safe: an old record
     * of such a contact can't confirm a new sign-up, as its date is too old.
     * One we still hold a record of is kept. Returns how many were forgotten.
     */
    public function forgetExpiredUsedContacts(): int
    {
        $days = max(8, (int) config('leadsync.keep_used_contacts_days'));

        return DB::table(self::USED_CONTACTS)
            ->where('created_at', '<', now()->subDays($days))
            ->whereNotExists(fn ($held) => $held->from('engageflow_leads')
                ->whereColumn('engageflow_leads.client_id', self::USED_CONTACTS.'.client_id')
                ->whereColumn('engageflow_leads.engageflow_id', self::USED_CONTACTS.'.engageflow_id'))
            ->delete();
    }

    /** May this EngageFlow contact, as last reported, confirm this lead? */
    public function canConfirm(EngageflowLead $efLead, Lead $lead): bool
    {
        // A webhook processed late says nothing about a much newer sign-up.
        return $this->datedFor($efLead, $lead) && $this->mayBeUsedFor($efLead, $lead);
    }

    /** A contact that has confirmed a lead before only counts if reported anew. */
    private function mayBeUsedFor(EngageflowLead $efLead, Lead $lead): bool
    {
        if (! $this->hasConfirmed($efLead)) {
            return true;
        }

        $usedSince = $this->usedContactSince($lead, $efLead->lead_ref === $lead->id);

        return $usedSince !== null && $efLead->received_at->gte($usedSince);
    }

    /** Has this contact already confirmed a lead? */
    public function hasConfirmed(EngageflowLead $efLead): bool
    {
        return DB::table(self::USED_CONTACTS)
            ->where('client_id', $efLead->client_id)
            ->where('engageflow_id', $efLead->engageflow_id)
            ->exists();
    }

    /** Which of our unconfirmed leads does this EngageFlow lead confirm? The first of findOpenLeads(). */
    public function findOpenLead(EngageflowLead $efLead): ?Lead
    {
        return $this->findOpenLeads($efLead)->first();
    }

    /**
     * Every unconfirmed lead this contact confirms. One person can have several
     * open ones (one with only an email, one with only a phone): the first by
     * the order of rules, plus the others only if they were already sent. One
     * never sent still has to get its page's list and tag.
     *
     * @return Collection<int, Lead>
     */
    public function findOpenLeads(EngageflowLead $efLead): Collection
    {
        return $this->openLeads($efLead, fn (Lead $lead) => $this->canConfirm($efLead, $lead))
            ->filter(fn (Lead $lead, int $i) => $i === 0 || $this->firstSendAt($lead, byRef: false) !== null)
            ->values();
    }

    /** An open lead this contact would confirm if only its date were in the window. */
    public function findMisdatedLead(EngageflowLead $efLead): ?Lead
    {
        return $this->openLeads($efLead, fn (Lead $lead) => ! $this->datedFor($efLead, $lead)
            && $this->mayBeUsedFor($efLead, $lead))->first();
    }

    /** The open lead named by the contact's lead_ref, if its email says it is someone else. */
    public function findContradictedLead(EngageflowLead $efLead): ?Lead
    {
        if (! $efLead->lead_ref || ! $efLead->email) {
            return null;
        }

        $lead = Lead::query()
            ->where('client_id', $efLead->client_id)
            ->whereIn('status', LeadStatus::matchable())
            ->find($efLead->lead_ref);

        return $lead && ! $this->emailAgrees($efLead, $lead) ? $lead : null;
    }

    private function emailAgrees(EngageflowLead $efLead, Lead $lead): bool
    {
        $emails = $this->detailsOf($lead, 'email');

        return ! $efLead->email || ! $emails || in_array($efLead->email, $emails, true);
    }

    /**
     * The open leads matching the contact's details that also pass $fits: by
     * lead_ref first, then email, then phone, oldest first.
     *
     * @return Collection<int, Lead>
     */
    private function openLeads(EngageflowLead $efLead, Closure $fits): Collection
    {
        $base = fn (): Builder => Lead::query()
            ->where('client_id', $efLead->client_id)
            ->whereIn('status', LeadStatus::matchable())
            ->oldest();

        // Filtered one by one: an older lead outside the date window must not
        // hide a newer one inside it.
        $fitting = fn (Builder $q): Collection => $q->get()->filter($fits)->values();

        $byRef = $efLead->lead_ref
            ? $fitting($base()->whereKey($efLead->lead_ref))->filter(fn (Lead $lead) => $this->emailAgrees($efLead, $lead))
            : collect();

        $byEmail = $efLead->email ? $fitting($base()->where(self::hasDetail('email', $efLead->email))) : collect();

        $byPhone = $efLead->phone ? $fitting($base()
            ->where(self::hasDetail('phone', $efLead->phone))
            ->when($efLead->email, fn ($q) => $q->whereNull('email'))) // same email was tried above
            : collect();

        // A contact without an email can't tell family members on one phone
        // apart: only the first one's email (or none) is taken to be this person.
        if (! $efLead->email && $byPhone->isNotEmpty()) {
            $person = ($byRef->first() ?? $byPhone->first(fn (Lead $lead) => $lead->email !== null))?->email;
            $byPhone = $byPhone->filter(fn (Lead $lead) => $lead->email === null || $lead->email === $person);
        }

        return collect([...$byRef, ...$byEmail, ...$byPhone])->unique('id')->values();
    }

    /**
     * Leads whose own email/phone, or one given in a later sign-up, is $value.
     * Also used to find the existing lead for a repeat sign-up.
     */
    public static function hasDetail(string $field, string $value): Closure
    {
        return fn (Builder $q) => $q->where($field, $value)
            ->orWhereHas('sources', fn (Builder $s) => $s->where($field, $value));
    }

    /**
     * The dates a contact may have to confirm this lead.
     *
     * From: "early_webhook_seconds" before the latest sign-up, or before the
     * first send of this round of tries if that was earlier (a repeat sign-up
     * on a lead already sent), but never more than
     * "confirmation_lookback_minutes" before the latest sign-up. If that first
     * send was late (more than the grace period plus the allowance after the
     * sign-up: client on hold), from the allowance before the send: whatever
     * EngageFlow reported earlier didn't confirm it then, and proves nothing now.
     *
     * To: "date_match_hours" after the latest sign-up or our latest send,
     * whichever is later (a send may be late: client on hold, manual Retry). A
     * lead not sent yet only takes a contact dated about when the form came in.
     *
     * @param  bool  $byRef  the contact carries our lead id, so it did reach EngageFlow through Pabbly
     * @return array{Carbon, ?Carbon} the end is null when there is no upper limit
     */
    private function dateWindow(Lead $lead, bool $byRef): array
    {
        $signedUp = $lead->latestSignUpAt();
        $early = max(0, (int) config('leadsync.early_webhook_seconds'));
        $firstSent = $this->firstSendAt($lead, $byRef);

        // The latest a send that wasn't held back goes out.
        $onTime = $signedUp->copy()->addMinutes(max(0, (int) config('leadsync.grace_minutes')))->addSeconds($early);

        $since = $firstSent?->gt($onTime)
            ? $firstSent->copy()->subSeconds($early)
            : ($firstSent ? $signedUp->min($firstSent) : $signedUp)->copy()->subSeconds($early)
                ->max($signedUp->copy()->subMinutes((int) config('leadsync.confirmation_lookback_minutes')));

        $hours = $this->matchHours();
        // Not first_sent_at: a manual Retry leaves it at the old time.
        $sent = $lead->syncAttempts()->max('sent_at');
        $from = $sent ? $signedUp->max(Carbon::parse($sent)) : $signedUp;
        $until = $hours > 0 ? $from->copy()->addHours($hours) : null;

        if (! $firstSent) {
            $until = $until?->min($onTime) ?? $onTime;
        }

        return [$since, $until];
    }

    /**
     * "date_match_hours", but never less than a lead can be left waiting after
     * an accepted send (the wait after the try, then the wait for EngageFlow
     * data): a confirmation arriving then must not be refused. 0 = no limit.
     */
    private function matchHours(): int
    {
        $hours = (int) config('leadsync.date_match_hours');

        if ($hours <= 0 || ! config('leadsync.wait_for_engageflow')) {
            return $hours;
        }

        $maxWait = (int) config('leadsync.engageflow_max_wait_hours');

        return max($hours, (int) ceil(max((array) config('leadsync.wait_minutes')) / 60) + ($maxWait > 0 ? $maxWait : 24));
    }

    /**
     * When this round's first send went out. A send Pabbly turned down (3xx,
     * 4xx, 5xx) never reached EngageFlow, unless the contact carries our lead id.
     * A gateway error (502, 504) is like a timeout: it may have been delivered.
     */
    private function firstSendAt(Lead $lead, bool $byRef): ?Carbon
    {
        $first = $lead->roundFirstSentAt();

        if (! $first || $byRef) {
            return $first;
        }

        $tries = $lead->syncAttempts()->where('sent_at', '>=', $first);
        $accepted = (clone $tries)
            ->where(fn (Builder $q) => $q->whereNull('status_code')
                ->orWhere('status_code', '<', 300)
                ->orWhereIn('status_code', [502, 504]))
            ->min('sent_at');

        if ($accepted) {
            return Carbon::parse($accepted);
        }

        return $tries->exists() ? null : $first; // no history: trust the stored time
    }

    /** Is the contact's date inside this lead's window? */
    private function datedFor(EngageflowLead $efLead, Lead $lead): bool
    {
        [$since, $until] = $this->dateWindow($lead, $efLead->lead_ref === $lead->id);
        $date = $efLead->engageflow_at ?? $efLead->received_at;

        return $date->gte($since) && ($until === null || $date->lte($until));
    }

    /**
     * From when on a report of an already used contact counts for this lead,
     * or null if none does yet.
     */
    private function usedContactSince(Lead $lead, bool $byRef): ?Carbon
    {
        $signedUp = $lead->latestSignUpAt();

        if ((int) config('leadsync.grace_minutes') > 0) {
            // EngageFlow gets the form too, and may tell us a moment before
            // our own copy of the sign-up arrives.
            return $signedUp->copy()->subSeconds(max(0, (int) config('leadsync.early_webhook_seconds')));
        }

        // The send time is written after Pabbly answered; EngageFlow may be quicker.
        $sent = $this->firstSendAt($lead, $byRef)?->copy()->subSeconds((int) config('leadsync.pabbly_timeout'));

        return $sent?->max($signedUp);
    }

    /** @return list<string> */
    private function detailsOf(Lead $lead, string $field): array
    {
        return collect([$lead->{$field}])
            ->merge($lead->sources()->whereNotNull($field)->pluck($field))
            ->filter()->unique()->values()->all();
    }
}
