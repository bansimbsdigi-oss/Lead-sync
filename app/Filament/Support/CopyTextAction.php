<?php

namespace App\Filament\Support;

use Closure;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Js;

/** A "Copy" button that puts a piece of text on the clipboard, in the browser only. */
class CopyTextAction
{
    /** @param  Closure  $text  returns the text to copy; may ask for $record */
    public static function make(string $name, Closure $text): Action
    {
        return Action::make($name)
            ->label('Copy')
            ->icon(Heroicon::OutlinedClipboard)
            ->color('gray')
            ->link()
            ->alpineClickHandler(function (Action $action) use ($text): string {
                // Js::from() escapes it, so text from outside can't become script.
                $value = Js::from((string) $action->evaluate($text));

                return "window.navigator.clipboard.writeText({$value}); \$tooltip('Copied', { theme: \$store.theme })";
            });
    }
}
