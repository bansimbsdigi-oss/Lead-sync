<?php

namespace App\Services;

use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Reads an EngageFlow webhook body into lead records.
 *
 * The format is GUESSED (see config leadsync.engageflow): the lead may be the
 * body itself or sit under "data", "lead", "contact"...; a list is read as a
 * batch. A container may sit inside another ("data" > "contact"). Fields are found by the key lists in the config.
 */
class EngageflowPayloadParser
{
    public function __construct(private FieldMapper $mapper) {}

    /**
     * @return list<array{engageflow_id: ?string, lead_ref: ?int, name: ?string, email: ?string, phone: ?string, engageflow_at: ?Carbon, event: ?string, ignored: bool, raw: array}>
     */
    public function parse(array $body): array
    {
        [$records, $wrapperEvent] = $this->records($body);
        $bodyEvent = $wrapperEvent ?? $this->event($body);

        return array_map(function (array $record) use ($bodyEvent) {
            $event = $this->event($record) ?? $bodyEvent;

            return [
                ...$this->mapper->map($record, $this->fieldMapping(), formPost: false),
                'engageflow_id' => $this->firstScalar($record, config('leadsync.engageflow.id_keys')),
                'lead_ref' => $this->leadRef($record),
                'engageflow_at' => $this->contactDate($record),
                'event' => $event,
                'ignored' => $event !== null && $this->isIgnored($event),
                'raw' => $record,
            ];
        }, $records);
    }

    /** @return array{list<array>, ?string} the records, and the event of an inner wrapper */
    private function records(array $body): array
    {
        if (array_is_list($body)) {
            return [$this->onlyArrays($body), null];
        }

        // The body itself is the lead when it carries an email or phone at the top
        // ({"id":..,"email":..,"contact":{..}}): a nested "contact" or "data" is
        // then part of the lead, not the lead. (An "id" alone isn't enough: event
        // wrappers have their own id.)
        if ($this->hasContactFields($body)) {
            return [[$body], null];
        }

        $value = $this->container($body);

        if ($value === null) {
            return [[$body], null];
        }

        if (array_is_list($value)) {
            return [$this->onlyArrays($value), null];
        }

        // One more level: {"data": {"contact": {..}}} or {"data": {"contacts": [..]}}.
        $inner = $this->hasContactFields($value) ? null : $this->container($value);

        if ($inner !== null && array_is_list($inner) && $this->onlyArrays($inner) !== []) {
            return [$this->onlyArrays($inner), $this->event($value)];
        }

        // A level with its own id or lead ref is the lead itself, not a wrapper.
        if ($inner !== null && ! array_is_list($inner) && ! $this->hasIdentity($value)
            && ($this->hasContactFields($inner) || $this->hasIdentity($inner))) {
            return [[$inner], $this->event($value)];
        }

        return [[$value], null];
    }

    private function container(array $data): ?array
    {
        foreach (config('leadsync.engageflow.container_keys') as $key) {
            $value = $data[$key] ?? null;

            if (is_array($value) && $value !== []) {
                return $value;
            }
        }

        return null;
    }

    private function hasIdentity(array $data): bool
    {
        return $this->firstScalar($data, config('leadsync.engageflow.id_keys')) !== null
            || $this->leadRef($data) !== null;
    }

    private function hasContactFields(array $body): bool
    {
        $keys = [...config('leadsync.engageflow.fields.email', []), ...config('leadsync.engageflow.fields.phone', [])];

        foreach ($keys as $key) {
            if (! str_contains($key, '.') && is_scalar($body[$key] ?? null) && trim((string) $body[$key]) !== '') {
                return true;
            }
        }

        return false;
    }

    private function onlyArrays(array $items): array
    {
        return array_values(array_filter($items, 'is_array'));
    }

    /** Config "fields" turned into FieldMapper's source key => our field format. */
    private function fieldMapping(): array
    {
        $mapping = [];

        foreach (config('leadsync.engageflow.fields') as $target => $keys) {
            foreach ($keys as $key) {
                $mapping[$key] ??= $target;
            }
        }

        return $mapping;
    }

    /** "contact_deleted", "Contact Deleted" and "contact.deleted" are the same event. */
    private function isIgnored(string $event): bool
    {
        $plain = fn (string $name) => preg_replace('/[\s_\-.:]+/', '.', strtolower(trim($name)));

        return in_array($plain($event), array_map($plain, config('leadsync.engageflow.ignored_events')), true);
    }

    private function event(array $data): ?string
    {
        return $this->firstScalar($data, config('leadsync.engageflow.event_keys'));
    }

    private function leadRef(array $record): ?int
    {
        $value = $this->firstScalar($record, config('leadsync.engageflow.lead_ref_keys'));

        return $value !== null && ctype_digit($value) ? (int) $value : null;
    }

    /** EngageFlow's own date for the contact: the first date key that can be read. */
    private function contactDate(array $record): ?Carbon
    {
        foreach (config('leadsync.engageflow.date_keys') as $key) {
            $value = $this->firstScalar($record, [$key]);

            if ($value !== null && ($date = $this->parseDate($value))) {
                return $date;
            }
        }

        return null;
    }

    /**
     * ISO 8601 with a time (no zone = UTC) or a Unix timestamp in seconds, in
     * the app's timezone. Anything else is null: the webhook is still used.
     */
    private function parseDate(string $value): ?Carbon
    {
        // Words like "tomorrow" or a date without a time would be guesses.
        $iso = '/^(\d{4})-(\d{2})-(\d{2})[T ]([01]\d|2[0-3]):[0-5]\d(:[0-5]\d(\.\d+)?)?\s?(Z|[+-]\d{2}(:?\d{2})?)?$/i';

        try {
            if (preg_match('/^\d+(\.\d+)?$/', $value)) {
                $date = Carbon::createFromTimestampUTC((int) $value);
            } elseif (preg_match($iso, $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                $date = Carbon::parse($value, 'UTC');
            } else {
                return null;
            }
        } catch (Throwable) {
            return null;
        }

        // Rules out placeholders and timestamps in milliseconds.
        if ($date->year < 2000 || $date->year > 2100) {
            return null;
        }

        return $date->setTimezone(config('app.timezone'))->startOfSecond();
    }

    private function firstScalar(array $data, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = Arr::get($data, $key);

            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return null;
    }
}
