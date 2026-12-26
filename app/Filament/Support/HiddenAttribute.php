<?php

namespace App\Filament\Support;

use Filament\Forms\Components\TextInput;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;

/**
 * Secrets such as the Pabbly URL are in the model's $hidden list, so they never
 * end up in JSON or logs. Filament fills edit forms from attributesToArray(),
 * which skips hidden attributes: the field opened empty and Save wrote the
 * empty value back. This loads the saved value into the field instead.
 *
 * A value that can't be decrypted (APP_KEY was changed) leaves the field empty,
 * with a note, so a new one can be entered.
 */
class HiddenAttribute
{
    public const UNREADABLE = 'Cannot be read. Enter it again.';

    public static function load(TextInput $field): TextInput
    {
        return $field
            ->afterStateHydrated(function (TextInput $component, ?Model $record): void {
                if ($record?->exists && blank($component->getState())) {
                    $component->state(self::read($record, $component->getName()));
                }
            })
            ->hint(fn (TextInput $component, ?Model $record) => self::unreadable($record, $component->getName()) ? self::UNREADABLE : null)
            ->hintColor('danger');
    }

    /** The saved value, or null if there is none or it can't be decrypted. */
    public static function read(?Model $record, string $attribute): mixed
    {
        try {
            return $record?->getAttribute($attribute);
        } catch (DecryptException) {
            return null;
        }
    }

    public static function unreadable(?Model $record, string $attribute): bool
    {
        try {
            $record?->getAttribute($attribute);

            return false;
        } catch (DecryptException) {
            return true;
        }
    }

    /**
     * Call before saving new values: to see what changed, Eloquent decrypts the
     * old value, which fails for an unreadable one. So it is forgotten first.
     *
     * @param  array<string, mixed>  $data  the values about to be saved
     */
    public static function forgetUnreadable(Model $record, array $data): void
    {
        foreach (array_keys($data) as $attribute) {
            if (self::unreadable($record, $attribute)) {
                $record->setRawAttributes([...$record->getAttributes(), $attribute => null], true);
            }
        }
    }
}
