<?php

namespace App\Notifications;

use App\Models\WebhookLog;
use Illuminate\Support\Collection;

/**
 * Webhooks that were received but still could not be processed after every
 * retry. For a landing page that means a lead is missing; for EngageFlow, a
 * confirmation is missing (the lead may be sent to Pabbly again).
 * Shows log ids, never the person's details.
 */
class WebhooksNotProcessedNotification extends AlertNotification
{
    /** @param  Collection<int, WebhookLog>  $logs */
    public function __construct(public Collection $logs) {}

    public function subject(): string
    {
        return $this->logs->count().' webhook(s) could not be processed';
    }

    public function lines(): array
    {
        $lines = [
            'These webhooks were received but could not be processed after '
                .config('leadsync.webhook_retries').' retries, so their leads are not in Lead Sync yet:',
        ];

        foreach ($this->logs->take(20) as $log) {
            $lines[] = sprintf(
                '- Webhook log #%d: %s from %s, received %s. Error: %s',
                $log->id,
                $log->source === WebhookLog::SOURCE_LP ? 'landing page lead' : 'EngageFlow confirmation',
                $log->client?->name ?? 'a deleted client',
                $this->time($log->created_at),
                $log->error ? self::safeError($log->error) : 'never processed (is the queue running?)',
            );
        }

        if ($this->logs->count() > 20) {
            $lines[] = '...and '.($this->logs->count() - 20).' more.';
        }

        $lines[] = 'Open Webhook logs in the admin panel to see each payload. After fixing the cause, '
            .'run: php artisan webhooks:retry --given-up';

        return $lines;
    }
}
