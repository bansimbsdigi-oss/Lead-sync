<?php

namespace App\Filament\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * An edit form opened a while ago still holds the old values. Saving them all
 * would undo what happened meanwhile (another admin, an automatic hold), so
 * only what was changed in the form itself is saved.
 */
class ChangedFields
{
    /**
     * What the form is being filled with. Kept as hashes, so no secret is
     * added to the page.
     *
     * @return array<string, string>
     */
    public static function snapshot(Model $record): array
    {
        $loaded = [];

        foreach ($record->getFillable() as $attribute) {
            $loaded[$attribute] = self::hash(HiddenAttribute::read($record, $attribute));
        }

        return $loaded;
    }

    /**
     * @param  array<string, mixed>  $data  the form's values
     * @param  array<string, string>  $loaded  from snapshot()
     * @return array<string, mixed> without the values left as they were
     */
    public static function only(array $data, array $loaded): array
    {
        return array_filter(
            $data,
            fn (mixed $value, string $attribute) => ($loaded[$attribute] ?? null) !== self::hash($value),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    private static function hash(mixed $value): string
    {
        // A form says "" or [] where the database says nothing.
        $value = match (true) {
            $value === '', $value === [] => null,
            is_bool($value) => $value ? '1' : '0',
            is_int($value) => (string) $value,
            default => $value,
        };

        return sha1((string) json_encode($value));
    }
}
