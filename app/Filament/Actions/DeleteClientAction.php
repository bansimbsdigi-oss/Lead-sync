<?php

namespace App\Filament\Actions;

use App\Enums\LeadStatus;
use App\Models\Client;
use Closure;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;

/**
 * Delete a client: on its row in the list, and on its view and edit pages.
 *
 * Deleting a client deletes all its leads and history for good. Not while it
 * is active with leads still waiting. Its name always has to be typed.
 */
class DeleteClientAction
{
    public static function make(): DeleteAction
    {
        return DeleteAction::make()
            ->disabled(fn (Client $record) => self::stillSending($record))
            ->tooltip(fn (Client $record) => self::stillSending($record)
                ? 'This client has leads still being sent: turn it off first (then it can be deleted), or wait until they finish.' : null)
            ->modalHeading(fn (Client $record) => "Delete {$record->name}?")
            ->modalDescription(fn (Client $record) => sprintf(
                'This permanently deletes %s, its %d landing page(s), %d lead(s) (%d still waiting to be sent or confirmed), '
                    .'their send history, synced counts and EngageFlow records. Its webhook addresses stop working. '
                    .'Webhook logs and Sync history lines (with names, emails and phones) are kept until they are cleaned up. It cannot be undone. '
                    .'To stop it without losing anything, turn it off instead.',
                $record->name,
                $record->landingPages()->count(),
                $record->leads()->count(),
                self::waitingLeads($record),
            ))
            ->schema(fn (Client $record) => [
                TextInput::make('confirm_name')
                    ->label("Type the client's name to confirm: {$record->name}")
                    ->required()
                    ->rule(fn () => function (string $attribute, $value, Closure $fail) use ($record) {
                        if (trim((string) $value) !== trim($record->name)) {
                            $fail('That is not the client\'s name.');
                        }
                    }),
            ])
            ->before(function (DeleteAction $action, Client $record) {
                if (self::stillSending($record)) {
                    Notification::make()->title('This client has leads still being sent.')->warning()->send();
                    $action->cancel();
                }
            });
    }

    private static function stillSending(Client $client): bool
    {
        return $client->is_active && self::waitingLeads($client) > 0;
    }

    private static function waitingLeads(Client $client): int
    {
        // The clients list has already counted them.
        return $client->getAttributes()['waiting_count'] ?? $client->leads()->whereIn('status', LeadStatus::open())->count();
    }
}
