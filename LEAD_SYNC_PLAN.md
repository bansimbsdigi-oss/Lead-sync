# Lead Sync Tool (Laravel): Landing Pages → Pabbly → EngageFlow

## 1. Goal

We have **many clients**, and each client has **many landing pages (LPs)**. Built in **Laravel**, the tool must:

1. **Receive leads from landing pages by webhook** and store them, tagged with **client** and **landing page**.
2. **Receive leads from EngageFlow by webhook** (EngageFlow calls us whenever a lead is created) and store them as well.
3. Match the two lists **within the same client**. Matched leads are done; unmatched leads get **sent to Pabbly** (Pabbly then puts them into EngageFlow).
4. Wait for EngageFlow's webhook to confirm that the lead arrived. If it doesn't arrive, resend to Pabbly.
5. Allow **up to 3 tries per lead**. After 3 failed tries, **send an error notification** that names the client and landing page.

**Who does what:**
| System | Direction | How |
|---|---|---|
| Landing pages | → our tool | webhook (`POST /api/webhooks/lp/{lp_key}`) |
| EngageFlow | → our tool | webhook (`POST /api/webhooks/engageflow/{client_key}`) |
| Our tool | → Pabbly | HTTP POST to the Pabbly webhook URL |
| Pabbly | → EngageFlow | Pabbly workflow (assumed) |

> **Key idea:** both sides **push** data to us, so we never have to poll. We keep a local copy of EngageFlow's leads (`engageflow_leads` table) and match against it. "Fetch from EngageFlow" in the original plan now means "look in our local copy that EngageFlow's webhooks keep filling".

---

## 2. Structure

```
Client A ──┬── LP A1 ─┐
           ├── LP A2 ─┼─webhook─►┌───────────────────┐──POST──► Pabbly (A) ──► EngageFlow (A)
           └── LP A3 ─┘          │                   │                              │
                                 │   LARAVEL TOOL    │◄────────webhook──────────────┘
Client B ──┬── LP B1 ─┐          │  (match, retry,   │
           └── LP B2 ─┴─webhook─►│   notify)         │──POST──► Pabbly (B) ──► EngageFlow (B)
                                 │                   │◄────────webhook──────────────┘
                                 └───────────────────┘
```

- Each **client** has: a `client_key` (used in the EngageFlow webhook URL), a **Pabbly webhook URL**, and notification settings.
- Each **landing page** belongs to one client and has: an `lp_key` (used in its webhook URL), a field mapping, an optional Pabbly URL override, and list/tag values.
- Each client is processed **separately**. One client's error never blocks another.

---

## 3. Lead life cycle (statuses)

```
           LP webhook arrives
                  │
                  ▼
            ┌──────────┐   EngageFlow webhook matches   ┌──────────┐
            │ PENDING  │ ─────────────────────────────► │  SYNCED  │
            └────┬─────┘   (already in EngageFlow)      └──────────┘
                 │ grace period over, still no match          ▲
                 ▼                                            │
            ┌──────────┐   EngageFlow webhook matches         │
            │   SENT   │ ─────────────────────────────────────┘
            │ (try n)  │
            └────┬─────┘
                 │ wait window over, no match
                 ├── tries < 3 → send to Pabbly again (stays SENT, try n+1)
                 └── tries = 3 → ┌──────────┐
                                 │  FAILED  │ → notification
                                 └──────────┘
   (no email and no phone → INVALID → notification)
```

| Status | Meaning |
|---|---|
| `PENDING` | Lead received from the LP. Waiting a short **grace period** (e.g. 5 min), in case it reaches EngageFlow some other way (e.g. the LP is also connected to EngageFlow directly). |
| `SENT` | Sent to Pabbly; waiting for EngageFlow's webhook to confirm it. |
| `SYNCED` | Seen in EngageFlow. Done. |
| `FAILED` | Not in EngageFlow after 3 tries. Notification sent. |
| `INVALID` | Can't be matched (no email and no phone). |

---

## 4. Step-by-step flow

### Step 1: LP webhook → store lead
`POST /api/webhooks/lp/{lp_key}` → `LpWebhookController`
1. Find the landing page by `lp_key` (404 if unknown, 410 if disabled).
2. Save the raw request in `webhook_logs` (so nothing is lost).
3. Reply **200 right away**, and dispatch the `ProcessLpLead` job (queue).

`ProcessLpLead` job:
- Apply the LP's **field mapping** (e.g. `your_mobile` → `phone`) and **normalize** (email lowercase/trimmed, phone digits only with country code).
- **Upsert** using `(client_id, email)` / `(client_id, phone)`. If the same person submits on another LP of the same client, add a row in `lead_sources` instead of creating a new lead.
- **Match right away** against `engageflow_leads` for this client → if found: `SYNCED`.
- Otherwise: status `PENDING`, `next_check_at = now + grace period`.

### Step 2: EngageFlow webhook → store and match
`POST /api/webhooks/engageflow/{client_key}` → `EngageflowWebhookController`
1. Find the client by `client_key`, check the webhook secret or signature.
2. Save the raw request in `webhook_logs`, reply **200**, dispatch the `ProcessEngageflowLead` job.

`ProcessEngageflowLead` job:
- Normalize and upsert into `engageflow_leads` (keyed by `engageflow_id`).
- Find a matching `PENDING` / `SENT` / `FAILED` lead for **this client**:
  1. by our `lead_id`, if Pabbly saved it into an EngageFlow custom field (best)
  2. otherwise by **email OR phone**
- Match found → `SYNCED`, save `engageflow_id`, `synced_at`. A `FAILED` lead that arrives late also becomes `SYNCED`, with a "recovered" note.

### Step 3: Reconcile (scheduler, every minute)
`php artisan leads:reconcile` (runs from the Laravel scheduler):
- Pick leads where `status IN (PENDING, SENT)` and `next_check_at <= now`, grouped by client.
- For each lead (inside a lock, re-checked so a webhook that just arrived wins):
  - Matched in `engageflow_leads` now? → `SYNCED`.
  - `attempt_count < 3` → dispatch `SendLeadToPabbly`.
  - `attempt_count = 3` → `FAILED`, queue it for a notification.

### Step 4: Send to Pabbly
`SendLeadToPabbly` job:
- URL = the LP's `pabbly_webhook_url`, otherwise the client's.
- `Http::timeout(15)->post($url, $payload)` with **one lead per request**:
  ```json
  {
    "lead_id": 1234,
    "client": "Client A",
    "landing_page": "Free Webinar",
    "landing_page_url": "https://...",
    "name": "Ravi Kumar",
    "email": "ravi@example.com",
    "phone": "919876543210",
    "list": "Webinar Dec",
    "tag": "fb-ads",
    "attempt": 1,
    "submitted_at": "2026-12-17T10:15:00Z"
  }
  ```
- `attempt_count += 1`, `status = SENT`, `next_check_at = now + wait window` (**8 hours after each try** by default).
- **Waiting for EngageFlow:** a try is only made, or counted, once EngageFlow data has arrived for the client, or after a day (`engageflow_max_wait_hours`, 24). Before the first send the day starts at the sign-up (or a retry); after a send it starts when the next try is due. A send Pabbly did not accept is retried after the normal wait, without waiting for EngageFlow.
- Log the status code and response in `sync_attempts`.
- Pabbly 2xx = accepted only (not proof the lead is in EngageFlow). Non-2xx or timeout = failed send, still counts as a try.
- **A 4xx from Pabbly** (wrong or deleted URL) → alert straight away; no need to wait for 3 tries.

### Step 5: Notifications
`leads:notify-failures` (scheduler, every 10–15 min) collects new `FAILED` / `INVALID` leads that haven't been reported (`notified_at IS NULL`) and sends **one summary per client**:
> *Client A: 4 leads failed (Free Webinar – 3, Masterclass – 1). Pabbly accepted all 4, but EngageFlow never confirmed them. Check the Pabbly task history.*

---

## 5. Laravel building blocks

| Piece | Laravel feature |
|---|---|
| Webhook endpoints | `routes/api.php` + controllers; `throttle` middleware; a custom middleware to check the EngageFlow secret |
| Background work | **Queued jobs** (`ProcessLpLead`, `ProcessEngageflowLead`, `SendLeadToPabbly`) on the database or Redis queue; **Horizon** if Redis |
| Timed checks | **Task scheduler** (`routes/console.php`): `leads:reconcile` every minute, `leads:notify-failures` every 15 min |
| Calling Pabbly | `Http` client (timeout, retry on connection error) |
| Race safety | `Cache::lock("lead:{id}")` or `lockForUpdate()` in a DB transaction, so a webhook and the reconcile job never act on the same lead at once |
| Secrets | `encrypted` model casts for the Pabbly URL and the webhook secret |
| Alerts | **Notifications** (`LeadsFailedNotification`) via mail + Slack (and WhatsApp through an API if needed) |
| Admin panel | **Filament** (fast CRUD + dashboard), or Blade/Livewire |
| Logs | `webhook_logs`, `sync_attempts` tables + Laravel log |
| Tests | Pest/PHPUnit with `Http::fake()`, `Queue::fake()`, `Notification::fake()` |

### Suggested folder layout
```
app/
  Http/
    Controllers/Webhooks/LpWebhookController.php
    Controllers/Webhooks/EngageflowWebhookController.php
    Middleware/VerifyEngageflowSignature.php
  Jobs/
    ProcessLpLead.php
    ProcessEngageflowLead.php
    SendLeadToPabbly.php
  Console/Commands/
    ReconcileLeads.php          # leads:reconcile
    NotifyFailedLeads.php       # leads:notify-failures
  Models/
    Client.php  LandingPage.php  Lead.php  LeadSource.php
    EngageflowLead.php  WebhookLog.php  SyncAttempt.php
  Services/
    LeadNormalizer.php          # email/phone/name cleaning
    FieldMapper.php             # LP field mapping
    LeadMatcher.php             # match rules (lead_id → email → phone)
    PabblyClient.php            # builds payload + sends
  Enums/LeadStatus.php          # PENDING, SENT, SYNCED, FAILED, INVALID
  Notifications/LeadsFailedNotification.php
  Filament/Resources/...        # admin screens
config/leadsync.php             # grace period, wait windows, max tries
database/migrations/...
routes/api.php
routes/console.php
tests/Feature/...
```

### `config/leadsync.php`
```php
return [
    'max_attempts'      => 3,
    'grace_minutes'     => 5,            // wait for EngageFlow before the first send
    'wait_minutes'      => [480, 480, 480],  // wait after try 1, 2, 3 (8 hours each)
    'engageflow_max_wait_hours' => 24,   // a try counts once EngageFlow data has arrived, or after this long
    'pabbly_timeout'    => 15,
    'notify_every_min'  => 15,
];
```

---

## 6. Database tables (migrations)

**`clients`**: id, name, `client_key` (unique, for the EngageFlow webhook URL), `engageflow_webhook_secret` (encrypted), `pabbly_webhook_url` (encrypted), notify_channel, notify_to, is_active, timestamps.

**`landing_pages`**: id, client_id, name, url, `lp_key` (unique), field_mapping (json), `pabbly_webhook_url` (nullable, encrypted), list, tag, campaign, is_active, timestamps.

**`leads`**
| column | notes |
|---|---|
| id | also sent to Pabbly as `lead_id` |
| client_id, landing_page_id | first LP the lead came from |
| name, email, phone | normalized; index on `(client_id, email)` and `(client_id, phone)` |
| raw_payload | json |
| status | enum: PENDING / SENT / SYNCED / FAILED / INVALID |
| attempt_count | 0–3 |
| next_check_at | when the reconcile job looks at it next (indexed) |
| engageflow_id, synced_at | filled once matched |
| notified_at | when a failure alert was sent |
| timestamps | |

**`lead_sources`**: lead_id, landing_page_id, submitted_at.

**`engageflow_leads`**: id, client_id, `engageflow_id` (unique per client), lead_ref (our lead_id if present), name, email, phone (normalized, indexed), raw_payload, received_at.

**`webhook_logs`**: id, source (`lp` / `engageflow`), client_id, landing_page_id, headers, payload, ip, processed_at, error.

**`sync_attempts`**: id, lead_id, attempt_no, pabbly_url_used, request_payload, status_code, response_body, error, sent_at.

---

## 7. Pseudocode (Laravel style)

```php
// ProcessLpLead::handle()
$data = $mapper->map($this->payload, $lp->field_mapping);
$data = $normalizer->normalize($data);

if (! $data['email'] && ! $data['phone']) {
    return Lead::create([...$data, 'status' => LeadStatus::Invalid]);
}

$lead = Lead::upsertForClient($lp->client_id, $lp->id, $data, $this->payload);

if ($matcher->findInEngageflow($lead)) {
    $lead->markSynced($match->engageflow_id);
} else {
    $lead->update(['status' => LeadStatus::Pending,
                   'next_check_at' => now()->addMinutes(config('leadsync.grace_minutes'))]);
}

// ProcessEngageflowLead::handle()
$efLead = EngageflowLead::updateOrCreate([...]);
if ($lead = $matcher->findOpenLead($efLead)) {
    Cache::lock("lead:{$lead->id}", 10)->block(5, fn () => $lead->markSynced($efLead->engageflow_id));
}

// ReconcileLeads::handle()   (every minute)
Lead::whereIn('status', [LeadStatus::Pending, LeadStatus::Sent])
    ->where('next_check_at', '<=', now())
    ->chunkById(200, function ($leads) use ($matcher) {
        foreach ($leads as $lead) {
            Cache::lock("lead:{$lead->id}", 10)->block(5, function () use ($lead, $matcher) {
                $lead->refresh();
                if ($lead->isClosed()) return;                       // a webhook got here first

                if ($m = $matcher->findInEngageflow($lead)) return $lead->markSynced($m->engageflow_id);
                if ($lead->attempt_count >= config('leadsync.max_attempts')) return $lead->markFailed();

                $lead->update(['next_check_at' => now()->addMinutes(2)]);  // stop it being picked twice
                SendLeadToPabbly::dispatch($lead);
            });
        }
    });

// SendLeadToPabbly::handle()
$attempt = $lead->attempt_count + 1;
$response = Http::timeout(15)->post($lead->pabblyUrl(), $pabbly->payload($lead, $attempt));
$lead->sync_attempts()->create([...status/response...]);
$lead->update([
    'status'        => LeadStatus::Sent,
    'attempt_count' => $attempt,
    'next_check_at' => now()->addMinutes(config('leadsync.wait_minutes')[$attempt - 1]),
]);
if ($response->clientError()) event(new PabblyUrlBroken($lead));   // alert right away
```

---

## 8. Error notifications

- **Triggers:**
  - a lead becomes `FAILED` (3 tries, never confirmed by EngageFlow) or `INVALID`
  - Pabbly returns 4xx/5xx or times out (4xx = alert right away)
  - **many leads of one client fail together** → probably the Pabbly workflow is off, out of tasks, or its EngageFlow step is broken
  - **no EngageFlow webhook for a client for X hours** while leads are coming in → EngageFlow's webhook may be switched off
  - an LP that received no leads for X days (form may be broken)
- **Routing:** our team always gets every alert; each client optionally gets their own alerts only.
- **Content:** client, LP name/URL, lead name/email/phone, try times, Pabbly response, and a hint about where it broke.
- **Manual fix (admin panel):** "Retry" for one lead, one LP or one client (resets `attempt_count`, sets status back to `PENDING`).

---

## 9. Admin panel (Filament)

- **Clients:** add/edit; shows their **EngageFlow webhook URL** to paste into EngageFlow; Pabbly URL with a **"Send test lead"** button; notification settings.
- **Landing pages:** add under a client → shows the **LP webhook URL** to paste into the form; field mapping editor; list/tag; Pabbly URL override.
- **Leads:** filter by client / LP / status; detail page with sources, every Pabbly try and the matching EngageFlow record; retry action.
- **Dashboard:** per client and per LP counts of PENDING / SENT / SYNCED / FAILED, last LP webhook and last EngageFlow webhook times.
- **Webhook logs:** raw requests, for debugging field-mapping problems.

---

## 10. Edge cases

- **EngageFlow webhook arrives before the LP webhook** → it's saved in `engageflow_leads`; when the LP lead arrives, Step 1 matches it right away.
- **EngageFlow webhook and reconcile happen at the same moment** → the lock + `refresh()` makes sure we don't send a lead that just got synced.
- **Pabbly slow, not broken** → longer waits; a late EngageFlow webhook still marks the lead SYNCED (even if it was FAILED).
- **Duplicates in EngageFlow from resends** → ask the Pabbly workflow to "find by email/phone first, create only if not found".
- **EngageFlow webhook missed or switched off** → nothing would get confirmed, so the "no EngageFlow webhook for X hours" alert catches it. Optional: before marking a lead FAILED, do one last check through EngageFlow's API (if it has one).
- **The same webhook delivered twice** (LP or EngageFlow retries) → upserts make processing safe to repeat.
- Same person on two LPs of one client → one lead, two `lead_sources`. Same person under two clients → two leads.
- **Webhook spam** → unknown keys rejected, `throttle` middleware, optional honeypot on forms.
- Our server down for a while → LPs and EngageFlow may retry their webhooks; for anything lost, the "Import CSV" option in the admin panel can be a fallback.

---

## 11. Server setup

- PHP 8.3+, latest Laravel, MySQL/PostgreSQL, Redis (recommended for queue + locks).
- **Queue worker** running all the time (Supervisor, or Horizon with Redis).
- **Cron**: `* * * * * php artisan schedule:run`.
- HTTPS required (webhook URLs carry secret keys).

---

## 12. Build phases

1. **Phase 1: Setup.** Laravel project, migrations, models, enum, `config/leadsync.php`, normalizer + matcher services (with unit tests).
2. **Phase 2: LP webhook.** Route, controller, `ProcessLpLead`, field mapping, `webhook_logs`. Test with one client and one LP.
3. **Phase 3: EngageFlow webhook.** Route, signature check, `ProcessEngageflowLead`, matching → SYNCED.
4. **Phase 4: Pabbly sender + reconcile.** `SendLeadToPabbly`, `leads:reconcile`, grace period, wait windows, 3-try limit, locks.
5. **Phase 5: Notifications.** `leads:notify-failures`, mail + Slack, client-level alerts.
6. **Phase 6: Admin panel.** Filament resources, dashboard, retry actions, "Send test lead".
7. **Phase 7: Testing.** Feature tests with `Http::fake()` / `Queue::fake()`; end-to-end with a test Pabbly workflow; simulate failures (Pabbly workflow off, wrong URL, slow delay step, EngageFlow webhook off).
8. **Phase 8: Deploy and roll out.** Server, queue worker, cron; add real clients one by one.

---

## 13. Open questions (need answers before coding)

1. **Landing page webhook:** which builders are used, and can they all send a webhook on form submit? What fields do they send?
2. **EngageFlow webhook:** what **payload** does it send (sample JSON)? Which events (lead created only, or also updated)? Does it sign requests or send a secret, so we can check it's really EngageFlow?
3. **EngageFlow webhook per client:** can each client's EngageFlow have its own webhook URL (our `client_key` in the URL), or is there one webhook for all clients with a client ID inside the payload?
4. **Pabbly:** one workflow per client or per LP? Does it push into EngageFlow (our assumption)? Can it save our `lead_id` into EngageFlow, and do "find before create"?
5. **EngageFlow API:** is there also an API we could use for a last check before marking FAILED? (optional)
6. **Grace period:** do LPs also send leads to EngageFlow directly (so we should wait a few minutes before sending to Pabbly), or does every lead go only through our tool (then send right away)?
7. **Notifications:** only our team, or clients too? Email, Slack or WhatsApp?
8. Roughly **how many clients / LPs / leads per day**? (Decides database vs Redis queue, and Pabbly task usage.)
