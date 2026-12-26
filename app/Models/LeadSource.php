<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One row per landing page a lead submitted on. */
class LeadSource extends Model
{
    protected $fillable = [
        'lead_id',
        'landing_page_id',
        'email',
        'phone',
        'submitted_at',
        'fields',
    ];

    protected function casts(): array
    {
        return [
            'submitted_at' => 'datetime',
            'fields' => 'array',
        ];
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function landingPage(): BelongsTo
    {
        return $this->belongsTo(LandingPage::class);
    }
}
