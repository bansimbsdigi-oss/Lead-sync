<?php

namespace App\Services;

use App\Models\LeadField;
use App\Support\PayloadRedactor;
use App\Support\Utf8;
use Closure;
use Generator;

/**
 * Every other field of a form post (UTMs, custom questions...), as
 * field key => text. Name, email and phone are read by FieldMapper.
 */
class LeadFieldExtractor
{
    private const MAX_FIELDS = 100;

    private const MAX_LENGTH = 2000;

    /** These stay even when they were used to build the name. */
    private const NAME_PARTS = ['firstname', 'lastname', 'fname', 'lname', 'surname'];

    public function __construct(private FieldMapper $mapper) {}

    /**
     * New field names are added to the registry (LeadField) on the way.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>|null  $mapping  the landing page's field mapping
     * @param  int|null  $clientId  whose form it is, for the daily limit on new names
     * @return array<string, string> field key => value (PHP turns a key like "1" into an int)
     */
    public function extract(array $payload, ?array $mapping = null, ?int $clientId = null): array
    {
        $used = [];

        foreach ($this->mapper->usedPaths($payload, $mapping) as $path) {
            $used[$this->id($path)] = true;
        }

        $isSecret = PayloadRedactor::secretNames();
        $known = LeadField::all()->keyBy('match_key');
        $fields = [];

        foreach ($payload as $key => $value) {
            foreach ($this->walk($value, [(string) $key], [(string) $key], $used) as $found) {
                [$names, $text] = $found;
                $entryId = $found[2] ?? null; // set for Elementor entries
                $name = implode('_', $names);

                if ($text === '' || LeadFieldNamer::key($name) === '' || $this->isIgnored([$name, ...$names], $isSecret)) {
                    continue;
                }

                $field = LeadField::keyFor($name, $known, $clientId);

                // Two Elementor fields can share a title: keep both values.
                if ($entryId !== null && isset($fields[$field]) && $fields[$field] !== $text) {
                    $field = LeadField::keyFor($name.' '.$entryId, $known, $clientId);
                }

                // The first non-empty value of a field wins.
                $fields += [$field => $text];

                if (count($fields) >= self::MAX_FIELDS) {
                    return $fields;
                }
            }
        }

        return $fields;
    }

    /**
     * One value as [name parts, text] pairs, going into nested data.
     *
     * @param  list<string>  $names
     * @param  list<string>  $path
     * @param  array<string, true>  $used
     * @return Generator<array{0: list<string>, 1: string, 2?: string}> the third is an Elementor entry id
     */
    private function walk(mixed $value, array $names, array $path, array $used): Generator
    {
        // Elementor "Advanced Data": fields[<id>][id|type|title|value|raw_value] is one field.
        if (count($path) === 2 && $path[0] === 'fields' && is_array($value) && array_key_exists('value', $value)) {
            yield from $this->elementor($value, $path, $used);

            return;
        }

        // Elementor metadata (meta[date][title|value]) is one field: keep the value.
        if (is_array($value) && count($value) === 2 && array_key_exists('title', $value) && array_key_exists('value', $value)) {
            yield from $this->walk($value['value'], $names, [...$path, 'value'], $used);

            return;
        }

        if (is_array($value)) {
            // A list of plain values (checkboxes) is one field.
            if (array_is_list($value) && array_filter($value, is_array(...)) === []) {
                $parts = [];

                foreach ($value as $i => $item) {
                    if (! isset($used[$this->id([...$path, (string) $i])])) {
                        $parts[] = $this->text($item);
                    }
                }

                yield [$names, $this->cut(implode(', ', array_filter($parts, fn (string $p) => $p !== '')))];

                return;
            }

            foreach ($value as $key => $child) {
                yield from $this->walk($child, [...$names, (string) $key], [...$path, (string) $key], $used);
            }

            return;
        }

        if (isset($used[$this->id($path)]) && ! in_array(LeadFieldNamer::matchKey(implode('_', $names)), self::NAME_PARTS, true)) {
            return;
        }

        yield [$names, $this->text($value)];
    }

    /** @return Generator<array{list<string>, string, string}> */
    private function elementor(array $entry, array $path, array $used): Generator
    {
        $name = $path[1];

        foreach ([$entry['title'] ?? null, $entry['id'] ?? null] as $candidate) {
            if (is_scalar($candidate) && LeadFieldNamer::key((string) $candidate) !== '') {
                $name = (string) $candidate;
                break;
            }
        }

        // Passwords and the like are recognised by any of their names, or their type.
        $labels = array_filter([$path[1], $entry['id'] ?? null, $entry['type'] ?? null], is_string(...));

        if ($this->isIgnored($labels, PayloadRedactor::secretNames())) {
            return;
        }

        foreach (array_keys($used) as $id) {
            if (str_starts_with($id."\0", $this->id($path)."\0")
                && ! in_array(LeadFieldNamer::matchKey($name), self::NAME_PARTS, true)) {
                return;
            }
        }

        $value = $entry['value'];
        $value = $value === null || $value === '' ? ($entry['raw_value'] ?? null) : $value;

        $id = is_scalar($entry['id'] ?? null) && (string) $entry['id'] !== '' ? (string) $entry['id'] : $path[1];

        // Below the entry, so it isn't read as an entry again.
        foreach ($this->walk($value, [$name], [...$path, 'value'], $used) as [$names, $text]) {
            yield [$names, $text, $id];
        }
    }

    /** @param  Closure(string): bool  $isSecret */
    private function isIgnored(array $names, Closure $isSecret): bool
    {
        foreach ($names as $name) {
            if ($isSecret((string) $name)) {
                return true;
            }
        }

        return false;
    }

    /** Plain values as clean text; anything else (nothing, an uploaded file) as ''. */
    private function text(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return is_scalar($value) ? $this->cut(trim(Utf8::string((string) $value))) : '';
    }

    private function cut(string $value): string
    {
        return rtrim(mb_substr($value, 0, self::MAX_LENGTH));
    }

    private function id(array $path): string
    {
        return implode("\0", $path);
    }
}
