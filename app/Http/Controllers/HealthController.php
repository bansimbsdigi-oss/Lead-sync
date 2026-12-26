<?php

namespace App\Http\Controllers;

use App\Services\SystemHealth;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/health: is cron running, is the lead check finishing, is the queue
 * moving, and are the settings safe? 503 if not, for an uptime monitor.
 * Shows counts only: no lead data, no secrets.
 */
class HealthController
{
    public function __invoke(SystemHealth $health): JsonResponse
    {
        $report = $health->report();

        return response()->json([
            'status' => $report['ok'] ? 'ok' : 'problem',
            'scheduler' => [
                'ok' => $report['scheduler']['ok'],
                'last_run_minutes_ago' => $report['scheduler']['minutes_ago'],
            ],
            'lead_check' => [
                'ok' => $report['reconcile']['ok'],
                'last_success_minutes_ago' => $report['reconcile']['minutes_ago'],
                'overdue_leads' => $report['leads']['overdue'],
            ],
            'queue' => [
                'ok' => $report['queue']['ok'],
                'waiting' => $report['queue']['waiting'],
                'oldest_job_minutes' => $report['queue']['oldest_minutes'],
                'failed_jobs' => $report['queue']['failed'],
                'failed_jobs_last_hour' => $report['queue']['failed_last_hour'],
            ],
            'settings' => [
                'ok' => $report['app']['ok'],
                'debug_in_production' => $report['app']['debug_in_production'],
                'saved_secrets_readable' => $report['app']['secrets_readable'],
            ],
        ], $report['ok'] ? 200 : 503);
    }
}
