<?php

namespace App\Models;

use Database\Factories\EngageflowLeadFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Local copy of a lead that EngageFlow reported through its webhook. */
class EngageflowLead extends Model
{
    /** @use HasFactory<EngageflowLeadFactory> */
    use HasFactory;

    protected $fillable = [
        'client_id',
        'engageflow_id',
        'lead_ref',
        'name',
        'email',
        'phone',
        'raw_payload',
        'received_at',
        'engageflow_at',
    ];

    protected function casts(): array
    {
        return [
            'lead_ref' => 'integer',
            'raw_payload' => 'array',
            'received_at' => 'datetime',
            'engageflow_at' => 'datetime',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }
}
