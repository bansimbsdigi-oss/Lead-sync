<?php

namespace App\Console\Commands;

use App\Notifications\AlertCheckNotification;
use App\Notifications\Channels\SlackWebhookChannel;
use App\Services\AlertRecipients;
use App\Services\PabblyResult;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Throwable;

/** Sends a test alert to every team channel and says which ones worked. */
#[Signature('leadsync:test-alert')]
#[Description('Send a test alert to the team by every configured channel')]
class SendTestAlert extends Command
{
    public function handle(AlertRecipients $recipients): int
    {
        $team = $recipients->team();

        if (! $team) {
            $this->error('No team alert recipients are set: set LEADSYNC_ALERT_EMAILS and/or LEADSYNC_SLACK_WEBHOOK_URL.');

            return self::FAILURE;
        }

        $failed = 0;

        foreach ($team->routes as $channel => $route) {
            $name = $channel === SlackWebhookChannel::ROUTE ? 'Slack' : 'email';

            try {
                Notification::route($channel, $route)->notifyNow(new AlertCheckNotification($name));
                $this->info("Sent by {$name}.");
            } catch (Throwable $e) {
                // The Slack webhook URL is a secret: never in the log or on screen.
                $message = PabblyResult::redact($e->getMessage(), $channel === SlackWebhookChannel::ROUTE ? (string) $route : null);
                report($channel === SlackWebhookChannel::ROUTE ? new RuntimeException($message) : $e);
                Log::error("Lead Sync: the test alert by {$name} failed: {$message}");
                $this->error("Could not send by {$name}: {$message}");
                $failed++;
            }
        }

        if (count($team->routes) < 2) {
            $this->warn('Only one alert channel is set. If it breaks, nobody hears about failed leads: add the other one too.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
