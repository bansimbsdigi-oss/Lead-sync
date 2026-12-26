<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One send of a lead to Pabbly. */
class SyncAttempt extends Model
{
    protected $fillable = [
        'lead_id',
        'attempt_no',
        'pabbly_url_used',
        'request_payload',
        'status_code',
        'response_body',
        'error',
        'sent_at',
    ];

    protected $hidden = [
        'pabbly_url_used',
    ];

    protected function casts(): array
    {
        return [
            'pabbly_url_used' => 'encrypted',
            'request_payload' => 'array',
            'status_code' => 'integer',
            'sent_at' => 'datetime',
        ];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}
