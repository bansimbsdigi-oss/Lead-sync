<?php

namespace App\Models;

use App\Jobs\MergeLeadField;
use App\Services\LeadFieldNamer;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * One row per distinct form field ever received. Its "key" is the name used in
 * leads.fields and lead_sources.fields.
 */
class LeadField extends Model
{
    protected $fillable = [
        'key',
        'match_key',
        'label',
        'merged_into_id',
        'client_id',
        'merging',
    ];

    protected function casts(): array
    {
        return [
            'merged_into_id' => 'integer',
            'client_id' => 'integer',
            'merging' => 'boolean',
        ];
    }

    /** Fields that exist from the start, so they get the tidy name. */
    public static function defaults(): array
    {
        return ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id', 'gclid', 'fbclid'];
    }

    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(self::class, 'merged_into_id');
    }

    /** The fields merged into this one. */
    public function mergedFrom(): HasMany
    {
        return $this->hasMany(self::class, 'merged_into_id');
    }

    /**
     * May it be taken off the list? Not the ones there from the start, and not
     * one that takes part in a merge: without its row, the merge would be lost.
     */
    public function isDeletable(): bool
    {
        return ! in_array($this->key, self::defaults(), true)
            && $this->merged_into_id === null
            && ! $this->merging
            // The fields list has already looked this up.
            && ! ($this->getAttributes()['merged_from_exists'] ?? $this->mergedFrom()->exists());
    }

    /** Fields in use: not merged into another one. */
    public function scopeUnmerged(Builder $query): Builder
    {
        return $query->whereNull('merged_into_id');
    }

    /** The field this one ends up in after all merges (itself if not merged). */
    public function finalField(): self
    {
        $field = $this;
        $seen = [];

        while ($field->merged_into_id !== null && ! isset($seen[$field->id])) {
            $seen[$field->id] = true;
            $next = self::find($field->merged_into_id);

            if (! $next) {
                break;
            }

            $field = $next;
        }

        return $field;
    }

    /**
     * The key to store a submitted field under, adding it to the registry if
     * it is new. It isn't added when the registry is full, or when its client
     * added too many today: the value is kept under the same key all the same,
     * it just gets no column. Merged rows don't count.
     *
     * @param  Collection<string, self>|null  $known  rows already read, by match_key
     * @param  int|null  $clientId  whose form sent it
     */
    public static function keyFor(string $raw, ?Collection $known = null, ?int $clientId = null): string
    {
        $key = LeadFieldNamer::key($raw);
        $matchKey = LeadFieldNamer::matchKey($raw);

        if ($matchKey === '') {
            return $key;
        }

        $field = $known?->get($matchKey) ?? ($known ? null : self::where('match_key', $matchKey)->first());

        if (! $field) {
            $listed = $known ? $known->whereNull('merged_into_id')->count() : self::unmerged()->count();

            if ($listed >= (int) config('leadsync.max_lead_fields') || self::dailyLimitReached($clientId)) {
                return $key;
            }

            try {
                $field = self::create([
                    'key' => $key, 'match_key' => $matchKey, 'label' => Str::title(str_replace('_', ' ', $key)),
                    'client_id' => $clientId,
                ]);
            } catch (UniqueConstraintViolationException $e) {
                // Another job added it at the same moment.
                $field = self::where('match_key', $matchKey)->first() ?? throw $e;
            }

            $known?->put($matchKey, $field);
        }

        return $field->finalField()->key;
    }

    /** The list is shared, and anyone can post to a webhook: one client can't fill it in a day. */
    private static function dailyLimitReached(?int $clientId): bool
    {
        return $clientId !== null
            && self::where('client_id', $clientId)->where('created_at', '>=', now()->startOfDay())->count()
                >= (int) config('leadsync.new_lead_fields_per_day');
    }

    /**
     * "These two are the same field": later submissions of this one land on the
     * target at once, and a queued job (MergeLeadField) moves the values already
     * stored there. Where a lead has a different value in both, the target's is
     * the field's value and the other one stays under its old name. Safe to run
     * again. Only one merge runs at a time, so A into B and B into A can't form
     * a loop, and values can't be left behind in a field that was just merged.
     *
     * @throws InvalidArgumentException
     */
    public function mergeInto(self $target): void
    {
        try {
            Cache::lock('lead-fields:merge', 30)->block(5, fn () => $this->markMerging($target));
        } catch (LockTimeoutException) {
            throw new InvalidArgumentException('Another merge is still running. Please try again in a few minutes.');
        }

        MergeLeadField::dispatch($this->id);
    }

    private function markMerging(self $target): void
    {
        DB::transaction(function () use ($target) {
            $current = self::whereKey($this->id)->lockForUpdate()->firstOrFail();
            $final = self::findOrFail($target->id)->finalField();

            if (self::where('merging', true)->whereKeyNot($current->id)->exists()) {
                throw new InvalidArgumentException('Another merge is still running. Please try again when it has finished.');
            }

            if ($final->id === $current->id) {
                throw new InvalidArgumentException('A field can\'t be merged into itself, or into one that is merged into it.');
            }

            if ($current->merged_into_id !== null && $current->finalField()->id !== $final->id) {
                throw new InvalidArgumentException('This field is already merged into another one.');
            }

            $this->update(['merged_into_id' => $final->id, 'merging' => true]);
        });
    }
}
