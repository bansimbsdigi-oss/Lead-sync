<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Raw incoming webhook (from a landing page or EngageFlow). */
class WebhookLog extends Model
{
    use Prunable;

    public const SOURCE_LP = 'lp';

    public const SOURCE_ENGAGEFLOW = 'engageflow';

    protected $fillable = [
        'source',
        'client_id',
        'landing_page_id',
        'headers',
        'payload',
        'ip',
        'processed_at',
        'error',
        'retries',
        'gave_up_at',
    ];

    protected function casts(): array
    {
        return [
            'headers' => 'array',
            'payload' => 'array',
            'processed_at' => 'datetime',
            'gave_up_at' => 'datetime',
        ];
    }

    /** Deleted daily by model:prune once older than leadsync.keep_webhook_logs_days. */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(max(8, (int) config('leadsync.keep_webhook_logs_days'))));
    }

    /**
     * Received but never processed, and untouched for a while: its job failed
     * (failed() writes the error) or never ran. Every retry touches updated_at,
     * so a log that was just queued again is left alone until it is stale again.
     */
    public function scopeStuck(Builder $query): Builder
    {
        return $query
            ->whereIn('source', [self::SOURCE_LP, self::SOURCE_ENGAGEFLOW])
            ->whereNull('processed_at')
            ->whereNull('gave_up_at')
            ->where('updated_at', '<=', now()->subMinutes((int) config('leadsync.webhook_stale_minutes')));
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function landingPage(): BelongsTo
    {
        return $this->belongsTo(LandingPage::class);
    }
}
