<?php

use App\Http\Controllers\HealthController;
use App\Http\Controllers\Webhooks\EngageflowWebhookController;
use App\Http\Controllers\Webhooks\LpWebhookController;
use App\Http\Middleware\VerifyEngageflowWebhook;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Webhooks
|--------------------------------------------------------------------------
|
| Landing page forms post their leads here. The {lpKey} tells us which
| client and landing page the lead belongs to; {clientKey} tells us whose
| EngageFlow is calling.
|
*/

Route::post('webhooks/lp/{lpKey}', LpWebhookController::class)
    ->middleware('throttle:webhooks')
    ->where('lpKey', '[A-Za-z0-9]{20,64}')
    ->name('webhooks.lp');

// One webhook for all of a client's landing pages: the page is found from the
// page address sent with the lead (and created if it is new).
Route::post('webhooks/leads/{clientLpKey}', [LpWebhookController::class, 'client'])
    ->middleware('throttle:webhooks')
    ->where('clientLpKey', '[A-Za-z0-9]{20,64}')
    ->name('webhooks.client-lp');

// Each client's EngageFlow posts here whenever a lead is created or updated.
Route::post('webhooks/engageflow/{clientKey}', EngageflowWebhookController::class)
    ->middleware(['throttle:webhooks', VerifyEngageflowWebhook::class])
    ->where('clientKey', '[A-Za-z0-9]{20,64}')
    ->name('webhooks.engageflow');

/*
|--------------------------------------------------------------------------
| Health
|--------------------------------------------------------------------------
|
| For an uptime monitor (e.g. UptimeRobot): 200 while cron and the queue are
| running, 503 when either has stopped. Shows no lead or client data.
|
*/

Route::get('health', HealthController::class)
    ->middleware('throttle:webhooks')
    ->name('health');
