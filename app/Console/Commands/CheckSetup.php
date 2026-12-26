<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Models\User;
use App\Notifications\AlertNotification;
use App\Services\AlertRecipients;
use App\Services\SystemHealth;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Run on the server after every deploy: lists what is missing or risky
 * before real leads flow through. Exit code 1 if anything must be fixed.
 */
#[Signature('leadsync:check {--network : Also check that this server can reach Pabbly over HTTPS}')]
#[Description('Check that Lead Sync is set up correctly on this server')]
class CheckSetup extends Command
{
    /** @var array<int, array{0: string, 1: string, 2: string}> */
    private array $rows = [];

    public function handle(AlertRecipients $recipients, SystemHealth $health): int
    {
        $production = app()->isProduction();

        // --- App -------------------------------------------------------------
        $this->check('App key', filled(config('app.key')), 'Run: php artisan key:generate');
        $this->check('Debug mode off', ! config('app.debug'),
            'Set APP_DEBUG=false: error pages would show secrets to anyone', $production ? 'fail' : 'warn');
        $this->check('APP_ENV is production', $production, 'Set APP_ENV=production on the live server', 'warn');
        $this->check('APP_URL uses https', str_starts_with((string) config('app.url'), 'https://'),
            'Set APP_URL=https://your-domain: webhook links in the panel are built from it', $production ? 'fail' : 'warn');

        // --- Database --------------------------------------------------------
        $dbOk = $this->databaseWorks();
        $this->check('Database connects', $dbOk, 'Check DB_HOST, DB_DATABASE, DB_USERNAME, DB_PASSWORD');

        $tablesOk = false;

        if ($dbOk) {
            $pending = $this->pendingMigrations();
            $this->check('Migrations up to date', $pending === 0, "{$pending} pending: run php artisan migrate --force");
            $tablesOk = $this->tablesExist();
        }

        if ($dbOk && ! $tablesOk) {
            $this->check('Database tables exist', false, 'Run migrations: php artisan migrate --force');
        }

        if ($tablesOk) {
            $this->check('Admin user exists', User::count() > 0,
                'Run: php artisan make:filament-user (or db:seed --class=AdminUserSeeder)');
            $unreadable = $health->unreadableSecrets();
            $this->check('Saved secrets can be read (APP_KEY unchanged)', $unreadable === [],
                'APP_KEY no longer opens the saved Pabbly URLs and EngageFlow secrets. Put the old key back in APP_KEY '
                .'(or list it in APP_PREVIOUS_KEYS), then php artisan optimize. Unreadable: '.implode(', ', $unreadable));
        }

        $placeholders = $this->placeholders();
        $this->check('No placeholder values', $placeholders === [],
            'Still the <...> text from the example file: '.implode(', ', $placeholders));

        // --- Background work -------------------------------------------------
        $queue = (string) config('queue.default');
        $this->check('Queue is not "sync"', $queue !== 'sync',
            'QUEUE_CONNECTION=sync makes webhooks wait for Pabbly. Use database', 'warn');
        $workerCron = (bool) config('leadsync.worker_cron');
        $this->check('Something runs the queue', config('leadsync.queue_from_scheduler') || $workerCron || $queue === 'sync', $queue === 'database'
            ? 'Shared hosting: add the worker cron line (DEPLOY.md 1.8) and set LEADSYNC_WORKER_CRON=true. VPS: make sure Supervisor runs queue:work'
            : 'Make sure a queue worker runs', 'warn');

        // The scheduler runs every timed command as its own process, whatever runs the queue.
        $this->check('Scheduled jobs can run (proc_open)', $this->canStartProcesses(),
            'proc_open is disabled, so the every-minute jobs cannot run. Ask your host to enable it for command-line PHP');

        if (config('leadsync.queue_from_scheduler')) {
            $this->check('Background worker can start (proc_open)', $this->canStartProcesses(),
                'proc_open is disabled, so the scheduler can\'t start the worker. Use the worker cron line instead (DEPLOY.md 1.8)');
        }

        $this->check('Job time limits work (pcntl)', extension_loaded('pcntl') || $queue === 'sync',
            'Without pcntl a stuck job can hold the only worker until its lock expires. Ask the host to enable pcntl for PHP CLI', 'warn');

        $report = $health->report();
        $this->check('Cron runs every minute', $report['scheduler']['ok'], $report['scheduler']['last_run']
            ? 'Last ran '.$report['scheduler']['last_run']->diffForHumans().': check the cron job'
            : 'Never ran: add the cron job (* * * * * php artisan schedule:run)');
        $queueState = $report['queue'];
        $unreadableQueue = ! $queueState['ok'] && ! $queueState['stuck'] && ! $queueState['crashing'];
        $this->check('Queue is moving', ! $queueState['stuck'] && ! $unreadableQueue, $queueState['stuck']
            ? "Oldest job has waited {$queueState['oldest_minutes']} minutes"
            : 'The queue cannot be read: check the database');
        $this->check('Jobs are not crashing', ! $queueState['crashing'],
            "{$queueState['failed_last_hour']} job(s) crashed in the last hour: see the newest log in storage/logs");
        $this->check('Lead check finishes', $report['reconcile']['ok'] && $report['leads']['ok'], $report['leads']['overdue']
            ? "{$report['leads']['overdue']} lead(s) are overdue for their check: see the newest log in storage/logs"
            : 'leads:reconcile has not finished in the last few minutes: see the newest log in storage/logs');
        $this->check('No crashed jobs', ! $report['queue']['failed'],
            "{$report['queue']['failed']} in failed_jobs: see the newest log in storage/logs, then php artisan queue:retry all", 'warn');

        // --- Alerts ----------------------------------------------------------
        $this->check('Alert recipients set', $recipients->team() !== null,
            'Set LEADSYNC_ALERT_EMAILS (and/or LEADSYNC_SLACK_WEBHOOK_URL): nobody hears about failed leads');
        $badAddresses = array_filter((array) config('leadsync.alerts.mail_to'), fn ($email) => ! $this->looksLikeAddress((string) $email));
        $this->check('Alert email addresses are valid', $badAddresses === [],
            'Fix LEADSYNC_ALERT_EMAILS: '.implode(', ', $badAddresses));
        $slack = (string) config('leadsync.alerts.slack_webhook_url');
        $this->check('Slack webhook URL is valid', $slack === '' || (str_starts_with($slack, 'https://') && filter_var($slack, FILTER_VALIDATE_URL)),
            'Set LEADSYNC_SLACK_WEBHOOK_URL to the https:// URL Slack gave you, or leave it empty');
        $this->check('Two alert channels', filled(config('leadsync.alerts.mail_to')) && filled(config('leadsync.alerts.slack_webhook_url')),
            'Set both LEADSYNC_ALERT_EMAILS and LEADSYNC_SLACK_WEBHOOK_URL: if the only channel breaks, nobody hears about failed leads. '
            .'Then try them: php artisan leadsync:test-alert', 'warn');
        $timezone = (string) config('leadsync.alerts.timezone');
        $this->check('Alert timezone is valid', $timezone === '' || AlertNotification::timezone() === $timezone,
            "LEADSYNC_ALERT_TIMEZONE \"{$timezone}\" is not a timezone (e.g. Asia/Kolkata)");
        $dailyAt = (string) config('leadsync.alerts.daily_check_at');
        $this->check('Daily alert time is valid', preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $dailyAt) === 1,
            "LEADSYNC_DAILY_ALERT_CHECK_AT \"{$dailyAt}\" is not a 24-hour HH:MM time (e.g. 09:00)");
        $mailer = (string) config('mail.default');
        $this->check('Mail really sends', ! in_array($mailer, ['log', 'array'], true),
            "MAIL_MAILER={$mailer} only writes emails to a file. Set your SMTP details", 'warn');
        $sender = (string) config('mail.from.address');
        $senderValid = filter_var($sender, FILTER_VALIDATE_EMAIL) !== false;
        $this->check('Mail sender set', $senderValid && ! str_ends_with($sender, '@example.com'),
            'Set MAIL_FROM_ADDRESS to an address on your domain', $senderValid ? 'warn' : 'fail');

        // --- Numbers ---------------------------------------------------------
        $this->checkNumbers();

        // --- Security --------------------------------------------------------
        $this->check('EngageFlow secret required', (bool) config('leadsync.engageflow.require_secret'),
            'Set LEADSYNC_ENGAGEFLOW_REQUIRE_SECRET=true so nobody can fake EngageFlow confirmations', $production ? 'fail' : 'warn');
        $this->check('Trusted proxies are limited', ! $production || config('app.trusted_proxies') !== '*',
            'TRUSTED_PROXIES is "*": callers can fake their IP address. Set your proxy\'s addresses if you know them', 'warn');

        // --- Clients ---------------------------------------------------------
        if ($tablesOk) {
            foreach (Client::where('is_active', true)->with('landingPages')->get() as $client) {
                // A switched-off page receives nothing, so it needs no URL.
                $activePages = $client->landingPages->where('is_active', true);
                $hasUrl = $this->isSet($client, 'pabbly_webhook_url')
                    || ($activePages->isNotEmpty() && $activePages->every(fn ($p) => $this->isSet($p, 'pabbly_webhook_url')));
                $this->check("{$client->name}: Pabbly URL", $hasUrl, 'Add the Pabbly webhook URL in the admin panel');
                $this->check("{$client->name}: EngageFlow secret", $this->isSet($client, 'engageflow_webhook_secret'),
                    'Set a webhook secret and add it in EngageFlow', 'warn');
                $this->check("{$client->name}: landing pages", $client->landingPages->isNotEmpty(), 'Add its landing pages', 'warn');

                if ($client->hold_sends) {
                    $this->rows[] = ['<fg=yellow>NOTE</>', "{$client->name}: sends on hold", $client->hold_reason ?: 'Leads are collected but not sent to Pabbly'];
                }
            }
        }

        // --- Files and network -----------------------------------------------
        foreach (['storage/logs', 'storage/framework/cache', 'bootstrap/cache'] as $dir) {
            $this->check("{$dir} writable", is_writable(base_path($dir)), "Make {$dir} writable by the web server");
        }

        if ($this->option('network')) {
            $this->check('Can reach Pabbly over HTTPS', $this->reachesPabbly(),
                'Outgoing HTTPS fails: check the firewall, or PHP\'s CA certificates (curl.cainfo in php.ini)');
        }

        $this->table(['', 'Check', 'Fix'], $this->rows);

        $failed = collect($this->rows)->filter(fn ($row) => str_contains($row[0], 'FAIL'))->count();
        $warned = collect($this->rows)->filter(fn ($row) => str_contains($row[0], 'WARN'))->count();

        if ($failed) {
            $this->error("{$failed} problem(s) must be fixed, {$warned} warning(s).");

            return self::FAILURE;
        }

        $warned ? $this->warn("No blockers. {$warned} warning(s) worth a look.") : $this->info('All good.');

        return self::SUCCESS;
    }

    private function check(string $name, bool $ok, string $fix, string $level = 'fail'): void
    {
        $this->rows[] = match (true) {
            $ok => ['<fg=green>OK</>', $name, ''],
            $level === 'warn' => ['<fg=yellow>WARN</>', $name, $fix],
            default => ['<fg=red>FAIL</>', $name, $fix],
        };
    }

    /** A mistyped or blank number is read as 0, which quietly breaks things. */
    private function checkNumbers(): void
    {
        $attempts = config('leadsync.max_attempts_set');
        $this->check('LEADSYNC_MAX_ATTEMPTS is at least 1', filter_var($attempts, FILTER_VALIDATE_INT) !== false && (int) $attempts >= 1,
            'Set LEADSYNC_MAX_ATTEMPTS to 1 or more (normally 3)');

        $minimums = [
            0 => ['grace_minutes', 'early_webhook_seconds', 'confirmation_lookback_minutes', 'date_match_hours', 'duplicate_window_minutes'],
            1 => [
                'pabbly_timeout', 'notify_every_minutes', 'scheduled_worker_seconds', 'webhook_rate_limit',
                'client_webhook_rate_limit', 'engageflow_rate_limit', 'local_phone_length', 'breaker.min_leads',
                'breaker.expect_confirmation_minutes', 'alerts.engageflow_silent_hours', 'alerts.lp_silent_days',
                'alerts.held_leads_hours', 'alerts.misdated_contacts_threshold',
            ],
        ];
        $bad = [];

        foreach ($minimums as $minimum => $keys) {
            foreach ($keys as $key) {
                if ((int) config("leadsync.{$key}") < $minimum) {
                    $bad[] = "leadsync.{$key} (at least {$minimum})";
                }
            }
        }

        if ((int) config('leadsync.breaker.window_minutes') <= (int) config('leadsync.breaker.expect_confirmation_minutes')) {
            $bad[] = 'leadsync.breaker.window_minutes (more than breaker.expect_confirmation_minutes)';
        }

        $this->check('Number settings are in range', $bad === [],
            'Fix the LEADSYNC_ values behind: '.implode(', ', $bad).', then php artisan optimize');
    }

    /** An unreadable value counts as set: the secrets check reports it. */
    private function isSet(Model $model, string $attribute): bool
    {
        try {
            return filled($model->getAttribute($attribute));
        } catch (DecryptException) {
            return true;
        }
    }

    private function tablesExist(): bool
    {
        return collect(['users', 'clients', 'landing_pages', 'leads'])->every(fn (string $table) => Schema::hasTable($table));
    }

    /** @return list<string> names (never values) of settings still holding "<...>" */
    private function placeholders(): array
    {
        $database = 'database.connections.'.config('database.default');
        $settings = [
            'APP_URL' => config('app.url'),
            'DB_DATABASE' => config("{$database}.database"),
            'DB_USERNAME' => config("{$database}.username"),
            'DB_PASSWORD' => config("{$database}.password"),
            'MAIL_USERNAME' => config('mail.mailers.smtp.username'),
            'MAIL_PASSWORD' => config('mail.mailers.smtp.password'),
            'MAIL_FROM_ADDRESS' => config('mail.from.address'),
            'LEADSYNC_ALERT_EMAILS' => implode(',', (array) config('leadsync.alerts.mail_to')),
            'LEADSYNC_SLACK_WEBHOOK_URL' => config('leadsync.alerts.slack_webhook_url'),
        ];

        // A password may well contain < or >: only one wrapped in them is a placeholder.
        return array_keys(array_filter($settings, fn ($value, string $name) => preg_match(
            str_ends_with($name, 'PASSWORD') ? '/^<.*>$/' : '/[<>]/', (string) $value) === 1, ARRAY_FILTER_USE_BOTH));
    }

    private function looksLikeAddress(string $email): bool
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false && ! str_ends_with(strtolower($email), 'your-domain.com');
    }

    /** Protected so a test can act like a host that blocks it. */
    protected function canStartProcesses(): bool
    {
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return function_exists('proc_open') && ! in_array('proc_open', $disabled, true);
    }

    private function databaseWorks(): bool
    {
        try {
            DB::connection()->getPdo();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function pendingMigrations(): int
    {
        /** @var Migrator $migrator */
        $migrator = app('migrator');

        if (! $migrator->repositoryExists()) {
            return count($migrator->getMigrationFiles(database_path('migrations')));
        }

        $ran = $migrator->getRepository()->getRan();

        return collect($migrator->getMigrationFiles(database_path('migrations')))
            ->keys()
            ->reject(fn ($name) => in_array($name, $ran, true))
            ->count();
    }

    /** A plain GET to Pabbly's site: proves DNS, firewall and certificates work. Sends no lead data. */
    private function reachesPabbly(): bool
    {
        try {
            Http::timeout(10)->get('https://connect.pabbly.com/');

            return true; // any answer at all means the HTTPS connection worked
        } catch (Throwable) {
            return false;
        }
    }
}
