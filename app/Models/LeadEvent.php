<?php

namespace App\Models;

use App\Enums\LeadEventType;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** One line of a lead's history. It stays after the lead is deleted. */
class LeadEvent extends Model
{
    use Prunable;

    public const UPDATED_AT = null;

    protected $fillable = [
        'client_id',
        'landing_page_id',
        'lead_id',
        'name',
        'email',
        'phone',
        'event',
        'detail',
        'by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'event' => LeadEventType::class,
            'created_at' => 'datetime',
        ];
    }

    /**
     * Writes one history line, with the lead's details as they are now. Never
     * put a Pabbly address or a payload in $detail. A problem here is logged and
     * does not stop the lead: the savepoint keeps the caller's transaction usable.
     */
    public static function record(Lead $lead, LeadEventType $event, ?string $detail = null, ?User $by = null): void
    {
        try {
            DB::transaction(fn () => self::create([
                'client_id' => $lead->client_id,
                'landing_page_id' => $lead->landing_page_id,
                'lead_id' => $lead->id,
                'name' => $lead->name,
                'email' => $lead->email,
                'phone' => $lead->phone,
                'event' => $event,
                'detail' => $detail,
                'by_user_id' => $by?->id,
            ]));
        } catch (DeadlockException $e) {
            throw $e; // the database dropped the caller's whole transaction
        } catch (Throwable $e) {
            // Only the database's own message: the full one holds the person's details.
            Log::error("Lead {$lead->id}: could not write its history: ".($e->getPrevious()?->getMessage() ?? $e::class));
        }
    }

    /** Deleted daily by model:prune once older than leadsync.keep_lead_history_days. */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(max(1, (int) config('leadsync.keep_lead_history_days'))));
    }

    /** Null once the lead has been deleted. */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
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
