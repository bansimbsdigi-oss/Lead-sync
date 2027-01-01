<?php

namespace App\Services;

use Illuminate\Support\Arr;

/**
 * Turns a raw form submission into our fields (name, email, phone).
 *
 * 1. The landing page's own mapping wins, e.g. {"your_mobile": "phone"}.
 *    Source keys may use dot notation for nested data ("contact.mobile").
 * 2. Common field names fill what the mapping didn't. Of several candidates,
 *    mapped ones first, the first usable one is taken ("na" doesn't hide a
 *    real number, even when "na" came from a mapped field).
 *
 * For form posts, mapping keys are compared ignoring case and treating spaces
 * and underscores alike, and Elementor's "Advanced Data" fields are read too.
 * Only when the common names give nothing usable, form posts are searched more
 * loosely: punctuation ignored, and inside a {"data": {...}} wrapper or a one
 * item list.
 */
class FieldMapper
{
    /** Common field names per target, compared case-insensitively. */
    private const COMMON_KEYS = [
        'email' => ['email', 'email_address', 'emailaddress', 'e-mail', 'your-email', 'your_email', 'mail'],
        'phone' => ['phone', 'phone_number', 'phonenumber', 'mobile', 'mobile_number', 'mobileno', 'mobile_no',
            'whatsapp', 'whatsapp_number', 'contact', 'contact_number', 'your-phone', 'your_phone', 'tel'],
        'name' => ['name', 'full_name', 'fullname', 'your-name', 'your_name', 'customer_name'],
        'first_name' => ['first_name', 'firstname', 'fname'],
        'last_name' => ['last_name', 'lastname', 'lname', 'surname'],
    ];

    /**
     * More names for form posts only. In the loose search these and COMMON_KEYS
     * are compared by letters and digits alone, so "Mobile No." is "mobileno".
     */
    private const FORM_KEYS = [
        'email' => ['emailid', 'youremailaddress', 'youremailid'],
        'phone' => ['phoneno', 'yourphonenumber', 'yourmobile', 'yourmobilenumber', 'yourmobileno', 'whatsappno', 'contactno'],
    ];

    /** Elementor field types that say what a field holds, whatever it is called. */
    private const FIELD_TYPES = ['email' => 'email', 'phone' => 'tel'];

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>|null  $mapping  source key => target field
     * @param  bool  $formPost  false (EngageFlow): mapping keys are exact, no Elementor fields
     * @return array{name: ?string, email: ?string, phone: ?string}
     */
    public function map(array $payload, ?array $mapping = null, bool $formPost = true): array
    {
        return $this->read($payload, $mapping, $formPost)[0];
    }

    /**
     * Where the name, email and phone of a form post came from: the path of
     * each submitted value, e.g. ["your_email"] or ["fields", "abc"]. A value
     * that is thrown away as invalid is not listed, so it isn't lost.
     *
     * @return list<list<string>>
     */
    public function usedPaths(array $payload, ?array $mapping = null): array
    {
        [$values, $paths] = $this->read($payload, $mapping, true);
        $normalizer = new LeadNormalizer;
        $used = [];

        foreach ($paths as $target => $path) {
            if (isset($values[$target]) && $normalizer->{$target}($values[$target]) !== null) {
                $used[] = array_map('strval', $path);
            }
        }

        return $used;
    }

    /** @return array{array{name: ?string, email: ?string, phone: ?string}, array<string, list<int|string>>} values, and their paths */
    private function read(array $payload, ?array $mapping, bool $formPost): array
    {
        $advanced = $formPost ? self::advancedFields($payload) : [];
        $result = [];
        $paths = [];
        $mapped = [];

        // Every candidate is a pair: [value, path].
        foreach ($mapping ?? [] as $sourceKey => $target) {
            $found = $formPost
                ? $this->mappedValue($payload, $advanced, (string) $sourceKey)
                : [Arr::get($payload, $sourceKey), explode('.', (string) $sourceKey)];

            // Earlier keys win when several keys map to the same field.
            if ($found && $this->filled($found[0])) {
                $mapped[$target][] = $found;
            }
        }

        $named = $this->named($payload, $advanced);
        $loose = $formPost ? $this->commonNamed($payload, $advanced) : [];
        $exact = []; // targets that have a value without the loose search

        foreach (self::COMMON_KEYS as $target => $keys) {
            $candidates = $mapped[$target] ?? [];

            foreach ($keys as $key) {
                array_push($candidates, ...($named[$key] ?? []));
            }

            foreach ($advanced as $field) {
                if ($field['type'] !== null && $field['type'] === (self::FIELD_TYPES[$target] ?? null)) {
                    $candidates[] = [$field['value'], ['fields', $field['key']]];
                }
            }

            $exact[$target] = $this->firstUsable($target, $candidates) !== null;

            // Added at the end: a loose name never beats a usable value found above.
            if ($formPost) {
                foreach (array_unique(array_map(self::compactKey(...), [...$keys, ...(self::FORM_KEYS[$target] ?? [])])) as $key) {
                    array_push($candidates, ...($loose[$key] ?? []));
                }
            }

            [$result[$target], $path] = $this->firstUsable($target, $candidates) ?? [null, null];

            if ($path !== null && in_array($target, ['name', 'email', 'phone'], true)) {
                $paths[$target] = $path;
            }
        }

        // An exact first or last name beats a loosely matched full name.
        if (! $exact['name'] && ($exact['first_name'] || $exact['last_name'])) {
            $result['name'] = null;
            unset($paths['name']);
        }

        if (! $this->filled($result['name'] ?? null)) {
            $full = trim(($result['first_name'] ?? '').' '.($result['last_name'] ?? ''));
            $result['name'] = $full !== '' ? $full : null;
        }

        return [[
            'name' => $this->scalarOrNull($result['name'] ?? null),
            'email' => $this->scalarOrNull($result['email'] ?? null),
            'phone' => $this->scalarOrNull($result['phone'] ?? null),
        ], $paths];
    }

    /**
     * Elementor's "Advanced Data" posts fields[<id>][id|type|title|value|raw_value].
     * UNVERIFIED: this shape is from memory, not from a captured submission.
     * Any "fields" list whose entries carry a "value" is read this way.
     *
     * @return list<array{key: int|string, names: list<string>, type: ?string, value: mixed}>
     */
    public static function advancedFields(array $payload): array
    {
        $fields = $payload['fields'] ?? null;
        $out = [];

        foreach (is_array($fields) ? $fields : [] as $key => $entry) {
            if (! is_array($entry) || ! array_key_exists('value', $entry)) {
                continue;
            }

            $value = $entry['value'];
            $names = array_filter([$key, $entry['id'] ?? null, $entry['title'] ?? null], fn ($n) => is_string($n) && $n !== '');

            $out[] = [
                'key' => $key,
                'names' => array_values(array_unique($names)),
                'type' => is_string($entry['type'] ?? null) ? strtolower($entry['type']) : null,
                'value' => $value === null || $value === '' ? ($entry['raw_value'] ?? null) : $value,
            ];
        }

        return $out;
    }

    /** A field name in comparable form: lowercase, spaces turned into underscores. */
    public static function normalizeKey(string $key): string
    {
        return str_replace(' ', '_', strtolower(trim($key)));
    }

    /**
     * Every value by its comparable name: the top-level fields, then Elementor's.
     *
     * @return array<string, list<array{mixed, list<int|string>}>>
     */
    private function named(array $payload, array $advanced): array
    {
        $out = [];

        foreach ($payload as $key => $value) {
            $out[self::normalizeKey((string) $key)][] = [$value, [$key]];
        }

        foreach ($advanced as $field) {
            foreach (array_unique(array_map(self::normalizeKey(...), $field['names'])) as $name) {
                $out[$name][] = [$field['value'], ['fields', $field['key']]];
            }
        }

        return $out;
    }

    /**
     * Form post values by compact name: the top-level and Elementor fields,
     * then those inside a {"data": {...}} wrapper or a one item list.
     *
     * @return array<string, list<array{mixed, list<int|string>}>>
     */
    private function commonNamed(array $payload, array $advanced): array
    {
        $out = [];

        foreach ($payload as $key => $value) {
            $out[self::compactKey((string) $key)][] = [$value, [$key]];
        }

        foreach ($advanced as $field) {
            foreach (array_unique(array_map(self::compactKey(...), $field['names'])) as $name) {
                $out[$name][] = [$field['value'], ['fields', $field['key']]];
            }
        }

        $wrapper = match (true) {
            count($payload) === 1 && array_is_list($payload) => 0,
            is_array($payload['data'] ?? null) && ! array_is_list($payload['data']) => 'data',
            default => null,
        };

        if ($wrapper !== null && is_array($payload[$wrapper])) {
            foreach ($payload[$wrapper] as $key => $value) {
                $out[self::compactKey((string) $key)][] = [$value, [$wrapper, $key]];
            }
        }

        return $out;
    }

    /** Letters and digits only, lowercase: "E-mail " and "email" are the same name. */
    private static function compactKey(string $key): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($key)) ?? $key;
    }

    /**
     * The value a page mapping key points at: the field literally called that
     * (even with a dot in it), else the dot-notation path, else the name PHP
     * gives a dotted field in a form post ("contact.mobile" => "contact_mobile").
     */
    private function mappedValue(array $payload, array $advanced, string $sourceKey): ?array
    {
        $named = $this->named($payload, $advanced);
        $key = self::normalizeKey($sourceKey);

        $candidates = [[$payload[$sourceKey] ?? null, [$sourceKey]], ...($named[$key] ?? []), $this->path($payload, $sourceKey),
            ...($named[str_replace('.', '_', $key)] ?? [])];

        foreach ($candidates as $found) {
            if ($this->filled($found[0])) {
                return $found;
            }
        }

        return null;
    }

    /** Dot notation, each step compared like a field name. */
    private function path(array $data, string $path): array
    {
        $value = $data;
        $segments = [];

        foreach (explode('.', $path) as $segment) {
            if (! is_array($value)) {
                return [null, []];
            }

            if (! array_key_exists($segment, $value)) {
                $wanted = self::normalizeKey($segment);

                foreach (array_keys($value) as $key) {
                    if (self::normalizeKey((string) $key) === $wanted) {
                        $segment = $key;
                        break;
                    }
                }
            }

            $segments[] = $segment;
            $value = $value[$segment] ?? null;
        }

        return [$value, $segments];
    }

    /** The first candidate that survives cleaning; if none does, the first filled one. */
    private function firstUsable(string $target, array $candidates): ?array
    {
        $filled = array_values(array_filter($candidates, fn (array $found) => $this->filled($found[0])));

        if (count($filled) > 1 && ($target === 'email' || $target === 'phone')) {
            $normalizer = new LeadNormalizer;

            foreach ($filled as $found) {
                if ($normalizer->{$target}($found[0]) !== null) {
                    return $found;
                }
            }
        }

        return $filled[0] ?? null;
    }

    private function filled(mixed $value): bool
    {
        return is_scalar($value) && trim((string) $value) !== '';
    }

    private function scalarOrNull(mixed $value): ?string
    {
        return $this->filled($value) ? (string) $value : null;
    }
}
