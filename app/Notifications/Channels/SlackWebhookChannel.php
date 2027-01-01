<?php

namespace App\Notifications\Channels;

use App\Services\PabblyResult;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Posts a notification to a Slack "Incoming Webhook" URL.
 * The notification must have toSlackWebhook(): string (Slack mrkdwn text).
 */
class SlackWebhookChannel
{
    public const ROUTE = 'slack_webhook';

    public function send(object $notifiable, Notification $notification): void
    {
        $url = $notifiable->routeNotificationFor(self::ROUTE, $notification);

        if (! $url || ! method_exists($notification, 'toSlackWebhook')) {
            return;
        }

        try {
            Http::timeout(10)->post($url, ['text' => $notification->toSlackWebhook($notifiable)])->throw();
        } catch (Throwable $e) {
            // The webhook URL is a secret and the error repeats it: a new
            // exception without it (and without the original one attached).
            throw new RuntimeException(PabblyResult::redact($e->getMessage(), $url));
        }
    }
}
