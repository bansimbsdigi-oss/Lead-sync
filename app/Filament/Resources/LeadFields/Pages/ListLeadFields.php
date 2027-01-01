<?php

namespace App\Filament\Resources\LeadFields\Pages;

use App\Filament\Resources\LeadFields\LeadFieldResource;
use App\Filament\Support\IgnoresBadTableInput;
use App\Models\LeadField;
use Filament\Resources\Pages\ListRecords;

class ListLeadFields extends ListRecords
{
    use IgnoresBadTableInput;

    protected static string $resource = LeadFieldResource::class;

    /** A warning when the list is full or nearly so. */
    public function getSubheading(): ?string
    {
        $max = (int) config('leadsync.max_lead_fields');
        $listed = LeadField::unmerged()->count();

        return match (true) {
            $listed >= $max => "Warning: the list is full ({$listed} of {$max}). New form fields are still stored and sent, "
                .'but get no column. Delete or merge fields you do not need.',
            $listed >= $max * 0.9 => "Warning: the list is nearly full ({$listed} of {$max}). Delete or merge fields you do not need.",
            default => null,
        };
    }
}
