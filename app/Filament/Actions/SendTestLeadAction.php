<?php

namespace App\Filament\Actions;

use App\Models\Client;
use App\Models\LandingPage;
use App\Services\PabblyTester;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Encryption\DecryptException;

/** "Send test lead to Pabbly" for a client or a landing page record. */
class SendTestLeadAction
{
    public static function make(): Action
    {
        return Action::make('sendTestLead')
            ->label('Send test lead')
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading('Send a test lead to Pabbly?')
            ->modalDescription('Sends a lead named "Lead Sync Test" (test+leadsync@example.com, marked "test": true). '
                .'If the Pabbly workflow is on, it will show up in EngageFlow; delete it there afterwards.')
            ->modalSubmitActionLabel('Send')
            ->action(function (Client|LandingPage $record, PabblyTester $tester) {
                try {
                    $result = $record instanceof LandingPage
                        ? $tester->send($record->client, $record)
                        : $tester->send($record);
                } catch (DecryptException) {
                    Notification::make()->title('The Pabbly webhook URL cannot be read. Enter it again.')->danger()->send();

                    return;
                }

                Notification::make()
                    ->title($result->accepted() ? 'Pabbly accepted the test lead' : 'The test lead was not accepted')
                    ->body($result->summary())
                    ->status($result->accepted() ? 'success' : 'danger')
                    ->send();
            });
    }
}
