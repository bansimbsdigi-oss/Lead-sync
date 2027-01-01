<?php

namespace App\Models;

use App\Enums\LeadEventType;
use App\Enums\LeadStatus;
use App\Services\LeadMatcher;
use App\Services\LeadSender;
use Database\Factories\LeadFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class Lead extends Model
{
    /** @use HasFactory<LeadFactory> */
    use HasFactory;

    protected $fillable = [
        'client_id',
        'landing_page_id',
        'name',
        'email',
        'phone',
        'raw_payload',
        'fields',
        'status',
        'attempt_count',
        'first_sent_at',
        'next_check_at',
        'wait_restarted_at',
        'engageflow_id',
        'synced_at',
        'notified_at',
    ];

    protected function casts(): array
    {
        return [
            'raw_payload' => 'array',
            'fields' => 'array',
            'status' => LeadStatus::class,
            'attempt_count' => 'integer',
            'first_sent_at' => 'datetime',
            'next_check_at' => 'datetime',
            'wait_restarted_at' => 'datetime',
            'synced_at' => 'datetime',
            'notified_at' => 'datetime',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function landingPage(): BelongsTo
    {
        return $this->belongsTo(LandingPage::class);
    }

    public function sources(): HasMany
    {
        return $this->hasMany(LeadSource::class);
    }

    public function syncAttempts(): HasMany
    {
        return $this->hasMany(SyncAttempt::class);
    }

    /** One of the other form fields, by its LeadField key ("utm_source"). */
    public function fieldValue(string $key): ?string
    {
        $value = $this->fields[$key] ?? null;

        return is_scalar($value) ? (string) $value : null;
    }

    /** Leads the reconcile job should look at now. */
    public function scopeDueForCheck(Builder $query): Builder
    {
        return $query->whereIn('status', LeadStatus::open())
            ->where(fn (Builder $q) => $q
                ->where('next_check_at', '<=', now())
                // Safety net: an open lead that somehow lost its check time
                // (left alone long enough not to be mid-processing).
                ->orWhere(fn (Builder $q) => $q
                    ->whereNull('next_check_at')
                    ->where('updated_at', '<=', now()->subMinutes(max(5, (int) config('leadsync.grace_minutes'))))))
            // Turned-off clients and clients on hold (rollout) wait until switched back.
            ->whereHas('client', fn (Builder $q) => $q->where('is_active', true)->where('hold_sends', false));
    }

    /**
     * May a try be made, or counted, now? Normally only once EngageFlow data has
     * reached us for the client: any data before the first send, and new data
     * since the latest send after that (see "wait_for_engageflow").
     *
     * The wait has a limit ("engageflow_max_wait_hours"), counted from the
     * sign-up or retry before the first send, and from when the next try is due
     * after that. After a send Pabbly did not accept there is no wait at all:
     * EngageFlow has nothing to report.
     */
    public function engageflowHasSpoken(): bool
    {
        if (! config('leadsync.wait_for_engageflow')) {
            return true;
        }

        $last = $this->attempt_count > 0
            ? $this->syncAttempts()->latest('sent_at')->latest('id')->first(['sent_at', 'error'])
            : null;

        // Every send that Pabbly did not accept has its error recorded.
        if ($last?->error !== null) {
            return true;
        }

        if ($this->client?->heardFromEngageflow($last?->sent_at)) {
            return true;
        }

        $waitingSince = $last
            ? $last->sent_at->copy()->addMinutes(LeadSender::waitMinutes($this->attempt_count))
            : ($this->wait_restarted_at ?? $this->created_at ?? now())->copy();

        $hours = (int) config('leadsync.engageflow_max_wait_hours');

        return $waitingSince->addHours($hours > 0 ? $hours : 24)->lte(now());
    }

    public function isClosed(): bool
    {
        return $this->status->isClosed();
    }

    /**
     * EngageFlow has this lead: it's done. Counted for the dashboard, then
     * either deleted with the matching EngageFlow record (the default), or
     * kept and marked Synced (LEADSYNC_DELETE_MATCHED_LEADS=false).
     */
    public function markSynced(EngageflowLead $efLead): void
    {
        DB::transaction(function () use ($efLead) {
            // The lead row first, as a repeat sign-up does (ProcessLpLead): taking
            // its sources first could deadlock with it on MySQL.
            if (! self::whereKey($this->id)->lockForUpdate()->first()) {
                return; // already confirmed and deleted
            }

            SyncedTally::record($this->client_id);
            LeadEvent::record($this, LeadEventType::Synced, 'Confirmed by EngageFlow');

            // From now on this contact only confirms leads that were sent (see LeadMatcher).
            DB::table(LeadMatcher::USED_CONTACTS)->upsert(
                [['client_id' => $this->client_id, 'engageflow_id' => $efLead->engageflow_id, 'created_at' => now()]],
                ['client_id', 'engageflow_id'],
                ['created_at'], // kept from the latest confirmation
            );

            if (! config('leadsync.delete_matched_leads')) {
                $this->update([
                    'status' => LeadStatus::Synced,
                    'engageflow_id' => $efLead->engageflow_id,
                    'synced_at' => now(),
                    'next_check_at' => null,
                ]);

                return;
            }

            LeadEvent::record($this, LeadEventType::Deleted, 'Deleted automatically after sync');
            $this->rememberSignUps();
            $this->syncAttempts()->delete();
            $this->sources()->delete();
            $this->delete();
            $efLead->delete();
        });
    }

    /** When the person last signed up. */
    public function latestSignUpAt(): Carbon
    {
        return Carbon::parse($this->sources()->max('submitted_at') ?? $this->created_at);
    }

    /**
     * When the first try since the latest sign-up was sent, or null if there
     * was none. A manual Retry doesn't change it; a new sign-up clears it.
     */
    public function roundFirstSentAt(): ?Carbon
    {
        if ($this->first_sent_at) {
            return $this->first_sent_at;
        }

        // Not stored (a lead from before the column existed): the send history.
        $sentAt = $this->syncAttempts()->where('sent_at', '>=', $this->latestSignUpAt())->min('sent_at');

        return $sentAt ? Carbon::parse($sentAt) : null;
    }

    /**
     * Is this the same form post (same page and details, moments apart) as a
     * sign-up whose lead was just confirmed and deleted?
     */
    public static function wasJustConfirmed(int $clientId, int $pageId, ?string $email, ?string $phone, Carbon $submittedAt): bool
    {
        $confirmed = Cache::get(self::signUpKey($clientId, $pageId, $email, $phone));

        return $confirmed !== null
            && abs($submittedAt->getTimestamp() - $confirmed) <= (int) config('leadsync.duplicate_window_minutes') * 60;
    }

    /** Deleted leads leave a short-lived, hashed trace of their sign-ups, for wasJustConfirmed(). */
    private function rememberSignUps(): void
    {
        $keep = now()->addMinutes((int) config('leadsync.duplicate_window_minutes') + 60);

        foreach ($this->sources()->oldest('submitted_at')->get() as $source) {
            if ($source->landing_page_id) {
                Cache::put(self::signUpKey($this->client_id, $source->landing_page_id, $source->email, $source->phone), $source->submitted_at->getTimestamp(), $keep);
            }
        }
    }

    private static function signUpKey(int $clientId, int $pageId, ?string $email, ?string $phone): string
    {
        return 'confirmed-sign-up:'.sha1("{$clientId}|{$pageId}|{$email}|{$phone}");
    }

    public function markFailed(): void
    {
        DB::transaction(function () {
            $this->update([
                'status' => LeadStatus::Failed,
                'next_check_at' => null,
            ]);

            LeadEvent::record($this, LeadEventType::Failed, "Gave up after {$this->attempt_count} tries: EngageFlow did not confirm it");
        });
    }

    /**
     * Is there an address to send this lead to: its landing page's own, or its
     * client's? Reads no secret (one that can't be decrypted still counts:
     * that is a different problem).
     */
    public function hasPabblyAddress(): bool
    {
        return filled($this->landingPage?->getAttributes()['pabbly_webhook_url'] ?? null)
            || filled($this->client?->getAttributes()['pabbly_webhook_url'] ?? null);
    }

    /** The Pabbly URL to send this lead to: its LP's, otherwise its client's. */
    public function pabblyUrl(): ?string
    {
        return $this->landingPage?->pabblyUrl() ?? $this->client?->pabbly_webhook_url;
    }
}
