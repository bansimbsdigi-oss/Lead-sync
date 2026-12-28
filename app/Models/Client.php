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
    public const NO_PABBLY_HOLD = 'No Pabbly webhook address is set yet. Add it and the waiting leads are sent.';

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
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Client $client) {
            $client->client_key ??= Str::random(40);
            $client->lp_webhook_key ??= Str::random(40);
        });

        // The automatic hold's reason goes once someone turns the hold off,
        // and the time of that release is kept.
        static::saving(function (Client $client) {
            if ($client->getOriginal('hold_sends') && ! $client->hold_sends) {
                $client->hold_released_at = now();
            }

            if (! $client->hold_sends) {
                $client->hold_reason = null;
            }
        });
    }

    /** Has an EngageFlow webhook for this client reached us (since then, if given)? */
    public function heardFromEngageflow(?Carbon $since = null): bool
    {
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
