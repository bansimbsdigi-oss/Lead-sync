<?php

namespace App\Jobs;

use App\Models\Lead;
use App\Models\LeadField;
use App\Models\LeadSource;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Moves the stored values of a merged field to its target, a few chunks per
 * run (the cron worker only lives about a minute), then queues itself for the
 * rest. Leads first, then their sign-ups. Running it again, or from the start,
 * does no harm.
 */
class MergeLeadField implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60];

    public int $timeout = 45;

    public function __construct(
        public int $fieldId,
        public bool $signUps = false,
        public int $afterId = 0,
        public int $chunk = 200,
        public int $chunksPerRun = 5,
    ) {}

    public function handle(): void
    {
        $field = LeadField::find($this->fieldId);

        if (! $field?->merging) {
            return; // done already
        }

        $to = $field->finalField()->key;
        $model = $this->signUps ? LeadSource::class : Lead::class;
        $afterId = $this->afterId;

        for ($i = 0; $i < $this->chunksPerRun; $i++) {
            $ids = $model::whereNotNull('fields')->where('id', '>', $afterId)->orderBy('id')->limit($this->chunk)->pluck('id');

            if ($ids->isEmpty()) {
                if ($this->signUps) {
                    $field->update(['merging' => false]);
                } else {
                    self::dispatch($this->fieldId, true, 0, $this->chunk, $this->chunksPerRun);
                }

                return;
            }

            DB::transaction(function () use ($model, $ids, $field, $to) {
                foreach ($model::whereKey($ids)->lockForUpdate()->get() as $row) {
                    $this->moveValue($row, $field->key, $to);
                }
            });

            $afterId = $ids->last();
        }

        self::dispatch($this->fieldId, $this->signUps, $afterId, $this->chunk, $this->chunksPerRun);
    }

    private function moveValue(Lead|LeadSource $row, string $from, string $to): void
    {
        $fields = $row->fields ?? [];

        if (! array_key_exists($from, $fields)) {
            return;
        }

        if (($fields[$to] ?? '') === '') {
            $fields[$to] = $fields[$from];
        } elseif ($fields[$from] !== '' && $fields[$from] !== $fields[$to]) {
            return; // both have a value: nothing is thrown away, it stays under the old name
        }

        unset($fields[$from]);

        // Not a change to the lead itself: updated_at stays.
        $row->timestamps = false;
        $row->update(['fields' => $fields]);
    }
}
