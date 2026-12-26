<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;

/** How many of a client's leads were confirmed by EngageFlow on a day (UTC). */
class SyncedTally extends Model
{
    protected $fillable = ['client_id', 'day', 'count'];

    protected function casts(): array
    {
        return ['day' => 'date', 'count' => 'integer'];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public static function record(int $clientId): void
    {
        $day = now()->toDateString();
        $bump = fn () => static::where('client_id', $clientId)->whereDate('day', $day)->increment('count');

        if ($bump()) {
            return;
        }

        try {
            static::create(['client_id' => $clientId, 'day' => $day, 'count' => 1]);
        } catch (UniqueConstraintViolationException) {
            $bump(); // created by another process a moment ago
        }
    }

    /** Synced since a time (whole days), for one client or all. */
    public static function since(Carbon $from, ?int $clientId = null): int
    {
        return (int) static::query()
            ->whereDate('day', '>=', $from->toDateString())
            ->when($clientId, fn ($q) => $q->where('client_id', $clientId))
            ->sum('count');
    }
}
