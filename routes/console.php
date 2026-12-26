<?php

use App\Notifications\AlertNotification;
use App\Services\LeadMatcher;
use App\Services\SystemHealth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Scheduled tasks
|--------------------------------------------------------------------------
|
| Needs one cron entry on the server, every minute:
|   * * * * * cd /path/to/lead-sync && php artisan schedule:run >> /dev/null 2>&1
|
*/

// Proof that cron is running (shown on /health and the dashboard).
Schedule::call(fn () => app(SystemHealth::class)->recordSchedulerRun())
    ->everyMinute()
    ->name('scheduler-heartbeat');

// Confirm, resend to Pabbly, or fail the leads whose check time has come.
Schedule::command('leads:reconcile')
    ->everyMinute()
    ->withoutOverlapping(5);

// Shared hosting has no Supervisor: start a worker each minute that works
// through the queue and stops when it is empty (or after ~50 seconds).
if (config('leadsync.queue_from_scheduler')) {
    Schedule::command('queue:work', [
        '--stop-when-empty',
        '--max-time='.(int) config('leadsync.scheduled_worker_seconds'),
        '--sleep=3',
    ])
        ->everyMinute()
        ->withoutOverlapping(5)
        ->runInBackground();
}

// Circuit breaker: hold a client's sends when Pabbly accepts leads but
// EngageFlow confirms none (instead of sending every lead 3 times).
Schedule::command('leads:check-confirmations')
    ->everyFiveMinutes()
    ->withoutOverlapping(10);

// Webhooks we answered "received" but could not process: queue them again,
// and alert the team about any that still fail.
Schedule::command('webhooks:retry')
    ->everyFiveMinutes()
    ->withoutOverlapping(10);

// One alert per client about newly failed or unusable leads.
Schedule::command('leads:notify-failures')
    ->cron('*/'.max(1, (int) config('leadsync.notify_every_minutes')).' * * * *')
    ->withoutOverlapping(10);

// Optional: a daily "alerts are working" message, so a broken mailbox is noticed.
if (config('leadsync.alerts.daily_check')) {
    // A mistyped setting must not stop the whole scheduler.
    $at = (string) config('leadsync.alerts.daily_check_at');
    $timezone = AlertNotification::timezone();

    if (! preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $at)) {
        Log::warning("Lead Sync: LEADSYNC_DAILY_ALERT_CHECK_AT \"{$at}\" is not a time (HH:MM); using 09:00.");
        $at = '09:00';
    }

    if ($timezone !== (string) config('leadsync.alerts.timezone')) {
        Log::warning('Lead Sync: LEADSYNC_ALERT_TIMEZONE "'.config('leadsync.alerts.timezone')."\" is not a timezone; using {$timezone}.");
    }

    Schedule::command('leadsync:test-alert')
        ->dailyAt($at)
        ->timezone($timezone);
}

// Warn about EngageFlow webhooks or landing pages that went quiet.
Schedule::command('leads:health-check')
    ->hourly()
    ->withoutOverlapping(30);

// The list of EngageFlow contacts that already confirmed a lead, too.
Schedule::call(fn () => app(LeadMatcher::class)->forgetExpiredUsedContacts())
    ->daily()
    ->name('forget-used-contacts');

// Keep the webhook log and finished queue records from growing forever.
Schedule::command('model:prune')->daily();
Schedule::command('queue:prune-failed', ['--hours=720'])->daily();
