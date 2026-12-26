<?php

namespace App\Services;

use App\Enums\LeadStatus;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Is the machinery behind the tool running? Cron (the scheduler) must run
 * every minute, the lead check must finish, and the queue must keep moving,
 * or leads silently pile up. On shared hosting any of these can stop
 * without warning.
 */
class SystemHealth
{
    private const HEARTBEAT_KEY = 'leadsync:scheduler:last_run';

    private const RECONCILE_KEY = 'leadsync:reconcile:last_success';

    public function recordSchedulerRun(): void
    {
        Cache::forever(self::HEARTBEAT_KEY, now()->getTimestamp());
    }

    public function schedulerLastRun(): ?Carbon
    {
        return $this->timestamp(self::HEARTBEAT_KEY);
    }

    /** Called when a leads:reconcile run finishes. Cron starting isn't enough. */
    public function recordReconcileSuccess(): void
    {
        Cache::forever(self::RECONCILE_KEY, now()->getTimestamp());
    }

    public function reconcileLastSuccess(): ?Carbon
    {
        return $this->timestamp(self::RECONCILE_KEY);
    }

    /**
     * @return array{
     *     ok: bool,
     *     scheduler: array{ok: bool, last_run: ?Carbon, minutes_ago: ?int},
     *     reconcile: array{ok: bool, last_success: ?Carbon, minutes_ago: ?int},
     *     leads: array{ok: bool, overdue: ?int},
     *     queue: array{ok: bool, stuck: bool, crashing: bool, connection: string, waiting: ?int, oldest_minutes: ?int, failed: ?int, failed_last_hour: ?int},
     *     app: array{ok: bool, debug_in_production: bool, secrets_readable: bool},
     * }
     */
    public function report(): array
    {
        $stale = (int) config('leadsync.stale_scheduler_minutes');

        $lastRun = $this->schedulerLastRun();
        $minutesAgo = $lastRun ? (int) $lastRun->diffInMinutes(now()) : null;
        $scheduler = ['ok' => $minutesAgo !== null && $minutesAgo < $stale, 'last_run' => $lastRun, 'minutes_ago' => $minutesAgo];

        $lastSuccess = $this->reconcileLastSuccess();
        $reconcileAgo = $lastSuccess ? (int) $lastSuccess->diffInMinutes(now()) : null;
        $reconcile = ['ok' => $reconcileAgo !== null && $reconcileAgo < $stale, 'last_success' => $lastSuccess, 'minutes_ago' => $reconcileAgo];

        $leads = $this->leads();
        $queue = $this->queue();
        $app = $this->app();

        return [
            'ok' => $scheduler['ok'] && $reconcile['ok'] && $leads['ok'] && $queue['ok'] && $app['ok'],
            'scheduler' => $scheduler,
            'reconcile' => $reconcile,
            'leads' => $leads,
            'queue' => $queue,
            'app' => $app,
        ];
    }

    /** Leads well past their check time: nothing is working through them. */
    private function leads(): array
    {
        try {
            $overdue = Lead::query()
                ->whereIn('status', LeadStatus::open())
                ->where('next_check_at', '<=', now()->subMinutes((int) config('leadsync.overdue_lead_minutes')))
                ->whereHas('client', fn ($q) => $q->where('is_active', true)->where('hold_sends', false))
                ->count();

            return ['ok' => $overdue === 0, 'overdue' => $overdue];
        } catch (Throwable) {
            return ['ok' => false, 'overdue' => null]; // database unreachable
        }
    }

    /** Waiting and failed jobs. Waiting jobs are only measurable on the database queue. */
    private function queue(): array
    {
        $connection = (string) config('queue.default');
        // "stuck": jobs wait and nothing runs them. "crashing": they run and fail.
        $result = ['ok' => true, 'stuck' => false, 'crashing' => false, 'connection' => $connection, 'waiting' => null, 'oldest_minutes' => null, 'failed' => null, 'failed_last_hour' => null];

        try {
            if (Schema::hasTable('failed_jobs')) {
                $result['failed'] = DB::table('failed_jobs')->count();
                // Several recent crashes turn /health red, so the uptime monitor
                // notices. One or two only show on the dashboard.
                $result['failed_last_hour'] = DB::table('failed_jobs')->where('failed_at', '>=', now()->subHour())->count();
                $result['crashing'] = $result['failed_last_hour'] >= max(1, (int) config('leadsync.failed_jobs_alarm'));
                $result['ok'] = ! $result['crashing'];
            }

            if (config("queue.connections.{$connection}.driver") !== 'database') {
                return $result;
            }

            $jobs = DB::table(config("queue.connections.{$connection}.table", 'jobs'))->whereNull('reserved_at');
            $result['waiting'] = (clone $jobs)->count();
            $oldest = (clone $jobs)->min('available_at');

            if ($oldest && $oldest <= now()->getTimestamp()) {
                $result['oldest_minutes'] = (int) floor((now()->getTimestamp() - $oldest) / 60);
                $result['stuck'] = $result['oldest_minutes'] >= (int) config('leadsync.stale_queue_minutes');
                $result['ok'] = $result['ok'] && ! $result['stuck'];
            }
        } catch (Throwable) {
            $result['ok'] = false; // database unreachable
        }

        return $result;
    }

    /**
     * Settings that break things quietly: debug pages left on in production,
     * or an APP_KEY that no longer opens the saved Pabbly URLs and secrets.
     */
    private function app(): array
    {
        $debug = app()->isProduction() && (bool) config('app.debug');
        $readable = $this->secretsReadable();

        return ['ok' => ! $debug && $readable, 'debug_in_production' => $debug, 'secrets_readable' => $readable];
    }

    /** False if APP_KEY was changed or lost (or a saved value is damaged). */
    public function secretsReadable(): bool
    {
        return $this->unreadableSecrets() === [];
    }

    /**
     * The clients and landing pages whose saved secrets can't be decrypted,
     * by name only.
     *
     * @return list<string>
     */
    public function unreadableSecrets(): array
    {
        $unreadable = [];

        try {
            $clients = Client::query()
                ->select(['id', 'name', 'engageflow_webhook_secret', 'pabbly_webhook_url'])
                ->lazyById(200);

            foreach ($clients as $client) {
                if (! $this->decrypts($client, 'engageflow_webhook_secret', 'pabbly_webhook_url')) {
                    $unreadable[] = "client \"{$client->name}\"";
                }
            }

            $pages = LandingPage::query()
                ->select(['id', 'client_id', 'name', 'pabbly_webhook_url'])
                ->whereNotNull('pabbly_webhook_url')
                ->with('client:id,name')
                ->lazyById(200);

            foreach ($pages as $page) {
                if (! $this->decrypts($page, 'pabbly_webhook_url')) {
                    $unreadable[] = "landing page \"{$page->name}\" ({$page->client?->name})";
                }
            }
        } catch (Throwable) {
            // database trouble is reported by the other checks
        }

        return $unreadable;
    }

    private function decrypts(Model $model, string ...$attributes): bool
    {
        try {
            foreach ($attributes as $attribute) {
                $model->getAttribute($attribute);
            }

            return true;
        } catch (DecryptException) {
            return false;
        }
    }

    private function timestamp(string $key): ?Carbon
    {
        try {
            $timestamp = Cache::get($key);
        } catch (Throwable) {
            return null;
        }

        return $timestamp ? Carbon::createFromTimestamp($timestamp) : null;
    }
}
