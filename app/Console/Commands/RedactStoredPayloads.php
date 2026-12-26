<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\SyncAttempt;
use App\Models\WebhookLog;
use App\Support\PayloadRedactor;
use Closure;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/** One-off clean-up of rows saved before secrets were removed on arrival. Safe to run again. */
#[Signature('leadsync:redact-stored-payloads')]
#[Description('Remove passwords and card data from already stored submissions, fields and sent bodies')]
class RedactStoredPayloads extends Command
{
    public function handle(): int
    {
        $logs = $this->redact(WebhookLog::where('source', WebhookLog::SOURCE_LP), 'payload');
        $leads = $this->redact(Lead::query(), 'raw_payload');

        $leadFields = $this->removeFields(Lead::query());
        $signUpFields = $this->removeFields(LeadSource::query());
        $sent = $this->redact(SyncAttempt::query(), 'request_payload');

        $this->info("Cleaned {$logs} webhook log(s) and {$leads} lead(s).");
        $this->info("Removed secrets from {$leadFields} lead field set(s), {$signUpFields} sign-up field set(s) and {$sent} sent body(ies).");

        return self::SUCCESS;
    }

    private function redact(Builder $query, string $column): int
    {
        return $this->clean($query, $column, PayloadRedactor::redact(...));
    }

    /** The stored form fields are sent to Pabbly, so secret ones are dropped, not masked. */
    private function removeFields(Builder $query): int
    {
        $isSecret = PayloadRedactor::secretNames();

        return $this->clean($query, 'fields', fn (array $fields) => array_filter(
            $fields, fn (int|string $key) => ! $isSecret((string) $key), ARRAY_FILTER_USE_KEY,
        ));
    }

    /** @param  Closure(array): array  $cleaner */
    private function clean(Builder $query, string $column, Closure $cleaner): int
    {
        $changed = 0;

        $query->select(['id', $column])->chunkById(200, function ($rows) use ($column, $cleaner, &$changed) {
            foreach ($rows as $row) {
                $payload = $row->{$column};

                if (! is_array($payload) || ($clean = $cleaner($payload)) === $payload) {
                    continue;
                }

                $row->timestamps = false; // updated_at drives the retry of stuck webhooks
                $row->{$column} = $column === 'fields' && $clean === [] ? null : $clean;
                $row->saveQuietly();
                $changed++;
            }
        });

        return $changed;
    }
}
