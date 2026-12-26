<?php

namespace App\Notifications\Channels;

use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Http;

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

        Http::timeout(10)->post($url, ['text' => $notification->toSlackWebhook($notifiable)])->throw();
    }
}
