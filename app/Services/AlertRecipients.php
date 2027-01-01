<?php

namespace App\Services;

use App\Models\Client;
use App\Notifications\Channels\SlackWebhookChannel;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Symfony\Component\Mime\Address;
use Throwable;

/** Who receives alerts: our team (always), and a client (optional). */
class AlertRecipients
{
    /** Our team, or null if no email or Slack is configured. */
    public function team(): ?AnonymousNotifiable
    {
        $emails = $this->validEmails((array) config('leadsync.alerts.mail_to'));
        $slack = config('leadsync.alerts.slack_webhook_url');

        if (! $emails && ! $slack) {
            return null;
        }

        $notifiable = new AnonymousNotifiable;

        if ($emails) {
            $notifiable->route('mail', $emails);
        }

        if ($slack) {
            $notifiable->route(SlackWebhookChannel::ROUTE, $slack);
        }

        return $notifiable;
    }

    /** Has anyone been set to receive alerts, even if the setting turns out to be unusable? */
    public function configured(): bool
    {
        return array_filter((array) config('leadsync.alerts.mail_to')) !== []
            || filled(config('leadsync.alerts.slack_webhook_url'));
    }

    /** One mistyped address would otherwise stop the email to all of them. */
    private function validEmails(array $emails): array
    {
        return array_values(array_filter($emails, function ($email) {
            try {
                new Address((string) $email);

                return true;
            } catch (Throwable) {
                Log::warning("Lead Sync: skipping the invalid alert address \"{$email}\" (LEADSYNC_ALERT_EMAILS).");

                return false;
            }
        }));
    }

    /** The client's own contact, if client alerts are on, its channel is email and it has an address. */
    public function client(Client $client): ?AnonymousNotifiable
    {
        if (! config('leadsync.alerts.notify_clients') || $client->notify_channel !== 'mail'
            || ! filter_var($client->notify_to, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return Notification::route('mail', $client->notify_to);
    }

    /**
     * Sends to each route (email, Slack) on its own, so one broken channel
     * neither blocks nor repeats the others. Errors are reported, never thrown.
     * True if at least one route got it.
     */
    public function deliver(?AnonymousNotifiable $notifiable, BaseNotification $notification): bool
    {
        $delivered = false;

        foreach ($notifiable?->routes ?? [] as $channel => $route) {
            try {
                Notification::route($channel, $route)->notifyNow($notification);
                $delivered = true;
            } catch (Throwable $e) {
                // Never the exception itself for Slack: its URL is a secret.
                report($channel === SlackWebhookChannel::ROUTE
                    ? new RuntimeException('Slack alert failed: '.PabblyResult::redact($e->getMessage(), (string) $route))
                    : $e);
            }
        }

        return $delivered;
    }

    /** Channels for an on-demand notifiable, from the routes it has. */
    public static function channelsFor(object $notifiable): array
    {
        $routes = $notifiable instanceof AnonymousNotifiable ? $notifiable->routes : [];

        return array_values(array_filter([
            isset($routes['mail']) ? 'mail' : null,
            isset($routes[SlackWebhookChannel::ROUTE]) ? SlackWebhookChannel::class : null,
        ]));
    }
}
