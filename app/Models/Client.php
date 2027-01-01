<?php

namespace App\Models;

use Database\Factories\ClientFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class Client extends Model
{
    /** @use HasFactory<ClientFactory> */
    use HasFactory;

    /** Why a client made without a Pabbly address is on hold. Adding the address releases it. */
    public const NO_PABBLY_HOLD = 'No Pabbly webhook address is set yet. Add it and the hold is lifted, so the waiting leads can be sent.';

    protected $fillable = [
        'name',
        'client_key',
        'engageflow_webhook_secret',
        'pabbly_webhook_url',
        'notify_channel',
        'notify_to',
        'is_active',
        'hold_sends',
        'hold_reason',
        'lp_webhook_key',
    ];

    protected $hidden = [
        'engageflow_webhook_secret',
        'pabbly_webhook_url',
    ];

    protected function casts(): array
    {
        return [
            'engageflow_webhook_secret' => 'encrypted',
            'pabbly_webhook_url' => 'encrypted',
            'is_active' => 'boolean',
            'hold_sends' => 'boolean',
            'hold_released_at' => 'datetime',
            'engageflow_last_heard_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Client $client) {
            $client->client_key ??= Str::random(40);
            $client->lp_webhook_key ??= Str::random(40);

            // Nowhere to send yet (no pages either): its leads wait on hold.
            // Not if the caller chose hold_sends itself.
            if (blank($client->getAttributes()['pabbly_webhook_url'] ?? null) && ! array_key_exists('hold_sends', $client->getAttributes())) {
                $client->hold_sends = true;
                $client->hold_reason = self::NO_PABBLY_HOLD;
            }
        });

        // The automatic hold's reason goes once someone turns the hold off,
        // and the time of that release is kept.
        static::saving(function (Client $client) {
            $client->name = trim((string) $client->name);

            // Held only for want of an address, and now it gets one.
            if ($client->exists && $client->hold_reason === self::NO_PABBLY_HOLD
                && $client->isDirty('pabbly_webhook_url') && filled($client->getAttributes()['pabbly_webhook_url'] ?? null)) {
                $client->hold_sends = false;
            }

            if ($client->getOriginal('hold_sends') && ! $client->hold_sends) {
                $client->hold_released_at = now();
            }

            if (! $client->hold_sends) {
                $client->hold_reason = null;
            }
        });
    }

    /**
     * Is there anywhere to send this client's leads: its own Pabbly address,
     * or one on a landing page? Reads no secret (a saved address counts even
     * if it can't be decrypted: that is a different problem).
     */
    public function hasPabblyAddress(): bool
    {
        if (filled($this->attributes['pabbly_webhook_url'] ?? null)) {
            return true;
        }

        return array_key_exists('pabbly_pages_count', $this->attributes)
            ? $this->attributes['pabbly_pages_count'] > 0
            : $this->landingPages()->whereNotNull('pabbly_webhook_url')->exists();
    }

    /** Puts a client with no Pabbly address at all on hold, unless it is held already. */
    public function holdIfNoPabblyAddress(): void
    {
        if (! $this->hold_sends && ! $this->hasPabblyAddress()) {
            $this->update(['hold_sends' => true, 'hold_reason' => self::NO_PABBLY_HOLD]);
        }
    }

    /** "hold", "none" (not on hold, but nowhere to send) or "sending": for the Pabbly sends badge. */
    public function sendsState(): string
    {
        return match (true) {
            (bool) $this->hold_sends => 'hold',
            ! $this->hasPabblyAddress() => 'none',
            default => 'sending',
        };
    }

    /** Has an EngageFlow webhook for this client reached us (since then, if given)? */
    public function heardFromEngageflow(?Carbon $since = null): bool
    {
        // The stored time outlives the webhook logs, which are pruned.
        $last = $this->engageflow_last_heard_at;

        if ($last && (! $since || $last->gte($since))) {
            return true;
        }

        return WebhookLog::where('source', WebhookLog::SOURCE_ENGAGEFLOW)
            ->where('client_id', $this->id)
            ->when($since, fn ($q) => $q->where('created_at', '>=', $since))
            ->exists();
    }

    public function landingPages(): HasMany
    {
        return $this->hasMany(LandingPage::class);
    }

    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }

    /** Daily counts of leads EngageFlow confirmed (the leads themselves are deleted). */
    public function syncedTallies(): HasMany
    {
        return $this->hasMany(SyncedTally::class);
    }

    public function engageflowLeads(): HasMany
    {
        return $this->hasMany(EngageflowLead::class);
    }
}
