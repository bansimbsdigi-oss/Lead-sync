<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Retry rules
    |--------------------------------------------------------------------------
    |
    | A lead is sent to Pabbly at most "max_attempts" times. After the last
    | attempt, if EngageFlow still hasn't confirmed it, the lead is FAILED.
    |
    */

    // At least 1 (with 0 every lead would fail unsent). Blank = 3.
    'max_attempts' => max(1, (int) (env('LEADSYNC_MAX_ATTEMPTS') === '' ? 3 : env('LEADSYNC_MAX_ATTEMPTS', 3))),
    // As typed, so leadsync:check can report a bad value.
    'max_attempts_set' => env('LEADSYNC_MAX_ATTEMPTS', 3),

    // Minutes to wait for EngageFlow before the first send to Pabbly.
    // 0 (default) = a lead that isn't in EngageFlow is sent at once. Raise it
    // (e.g. 5) if your landing pages also push leads to EngageFlow directly,
    // so those aren't sent twice.
    'grace_minutes' => (int) env('LEADSYNC_GRACE_MINUTES', 0),

    // The landing page posts to EngageFlow and to us at the same time, so
    // EngageFlow can have the contact a moment before our own copy of the
    // sign-up arrives. A contact dated (or, if it confirmed a lead before and
    // there is a grace period, received) up to this many seconds before the
    // sign-up still counts as being about that sign-up. It also covers a
    // difference between EngageFlow's clock and ours.
    'early_webhook_seconds' => (int) env('LEADSYNC_EARLY_WEBHOOK_SECONDS', 120),

    // A lead EngageFlow confirms is deleted straight away (with its sends to
    // Pabbly, its sign-ups and the matching EngageFlow record): the job is done.
    // Only a daily count per client is kept, for the dashboard. The raw form
    // submission stays in the webhook log until it is pruned (90 days).
    // false = keep matched leads, marked "Synced", with their full history.
    'delete_matched_leads' => (bool) env('LEADSYNC_DELETE_MATCHED_LEADS', true),

    // A sign-up not yet sent to Pabbly is only confirmed by a contact dated no more than
    // "early_webhook_seconds" before it: an older contact is the same person from earlier, and
    // the new sign-up must still get its list and tag. For a repeat sign-up on a lead already
    // sent, a contact may date back this many minutes (never before the first send).
    // For the upper limit see "date_match_hours".
    'confirmation_lookback_minutes' => (int) env('LEADSYNC_CONFIRMATION_LOOKBACK_MINUTES', 60),

    // ...and dated no more than this many hours after the sign-up, or after the
    // latest send to Pabbly if that is later. The date is EngageFlow's own (see
    // "date_keys"), or when its webhook reached us if it sends none.
    // 0 = no upper limit. With "wait_for_engageflow" on, it is never less than
    // the longest "wait_minutes" plus "engageflow_max_wait_hours".
    'date_match_hours' => (int) env('LEADSYNC_DATE_MATCH_HOURS', 24),

    // Minutes to wait for EngageFlow's confirmation after try 1, 2, 3...
    // Default: 8 hours each, so the 3 tries are spread over a day.
    'wait_minutes' => array_values(array_filter(array_map('intval', explode(',', (string) env('LEADSYNC_WAIT_MINUTES', '480,480,480')))))
        ?: [480, 480, 480],

    // A try is only made, and only counts, once EngageFlow data has reached us
    // for that client: any data before the first send, and new data since the
    // latest send after that. Until then the lead waits and is looked at again
    // every "engageflow_recheck_minutes", for "engageflow_max_wait_hours" at
    // most. After a send Pabbly did not accept there is nothing to wait for.
    'wait_for_engageflow' => (bool) env('LEADSYNC_WAIT_FOR_ENGAGEFLOW', true),
    'engageflow_recheck_minutes' => 15,
    // The longest wait for that data: from the sign-up (or a retry) before the
    // first send, and from when the next try is due after a send. Then the lead
    // is sent, or marked Failed, without it. 0 or less = 24 (there is no "no limit").
    'engageflow_max_wait_hours' => (int) env('LEADSYNC_ENGAGEFLOW_MAX_WAIT_HOURS', 24),

    /*
    |--------------------------------------------------------------------------
    | Incoming webhooks
    |--------------------------------------------------------------------------
    */

    // Largest landing page submission accepted (uploaded files don't count),
    // and the most fields and levels of nesting in one.
    'max_lp_body_kb' => (int) env('LEADSYNC_MAX_LP_BODY_KB', 256),
    'max_lp_keys' => (int) env('LEADSYNC_MAX_LP_KEYS', 2000),
    'max_lp_depth' => (int) env('LEADSYNC_MAX_LP_DEPTH', 10),

    // Max requests per minute to one landing page's webhook URL.
    'webhook_rate_limit' => (int) env('LEADSYNC_WEBHOOK_RATE_LIMIT', 120),

    // Max requests per minute to one client's shared landing page webhook
    // (/api/webhooks/leads/{key}), which all of that client's pages post to.
    'client_webhook_rate_limit' => (int) env('LEADSYNC_CLIENT_WEBHOOK_RATE_LIMIT', 300),

    /*
    |--------------------------------------------------------------------------
    | One webhook per client: finding the landing page
    |--------------------------------------------------------------------------
    |
    | A lead sent to the client's webhook is matched to a landing page by the
    | page's address: from the first of these fields in the submission, else
    | the browser's Referer / Origin header. Vaguely named fields (the "weak"
    | list) only count when they point to one of the client's own sites.
    | Only http(s) addresses count. A page address seen for the first
    | time creates the landing page automatically (up to `auto_pages_per_day`
    | per client, so junk can't create hundreds); otherwise, or without any
    | address, the lead goes to the client's "Unknown page".
    |
    */

    'page_url_keys' => [
        'landing_page_url', 'page_url', 'pageUrl', 'page_link', 'source_url', 'form_url', 'meta.page_url',
    ],

    // Often something else: the visitor's own website, or where they came from.
    'weak_page_url_keys' => ['url', 'referrer', 'referer'],

    'auto_pages_per_day' => (int) env('LEADSYNC_AUTO_PAGES_PER_DAY', 20),

    // A landing page that received a submission in the last this many days
    // can't be deleted in the admin (turn it off instead). Keep it below
    // "keep_webhook_logs_days", which is where submissions are looked up.
    'page_delete_quiet_days' => (int) env('LEADSYNC_PAGE_DELETE_QUIET_DAYS', 30),
    // Per client's EngageFlow webhook URL: higher, as bulk imports come in bursts.
    'engageflow_rate_limit' => (int) env('LEADSYNC_ENGAGEFLOW_RATE_LIMIT', 600),

    // The same person submitting the same landing page again within this many
    // minutes counts as a duplicate delivery (no extra lead source is recorded).
    'duplicate_window_minutes' => (int) env('LEADSYNC_DUPLICATE_WINDOW_MINUTES', 2),

    /*
    |--------------------------------------------------------------------------
    | Other form fields
    |--------------------------------------------------------------------------
    |
    | Every field a landing page sends is kept and passed on to Pabbly.
    |
    */

    // Most distinct field names listed in the tool (they become columns). After
    // that, new fields are still stored and sent, but not listed. Merged fields
    // don't count. Also the most fields one lead keeps.
    'max_lead_fields' => (int) env('LEADSYNC_MAX_LEAD_FIELDS', 300),

    // Most new field names listed per client per day, so junk posts can't fill
    // the list. Fields over the limit are still stored and sent, just not listed.
    'new_lead_fields_per_day' => (int) env('LEADSYNC_NEW_LEAD_FIELDS_PER_DAY', 30),

    // Never kept or sent: secrets, captchas, card data and form builder noise. Spelling variants
    // count too ("CSRF Token" = "csrf_token").
    'ignored_field_keys' => [
        'password', 'pass', 'pwd', 'token', '_token', 'csrf_token', 'g-recaptcha-response',
        'h-captcha-response', 'cf-turnstile-response', 'captcha', 'card_number', 'cvv',
        'password_confirmation', 'confirm_password', 'user_password', 'new_password', 'passwd',
        'cvc', 'card_no', 'cc_number', 'cc_cvv', 'card_cvc', 'otp', 'access_token', 'api_key',
        // Elementor's "Powered by" line: not something the person filled in.
        'meta_credit',
    ],

    // Also never kept or sent: names that merely contain one of these ("Your Password", "CVV2").
    // Spaces and case don't count. The 3-letter ones must sit inside one word ("CV Copy" is kept).
    'ignored_field_contains' => ['password', 'passwd', 'cvv', 'cvc', 'creditcardno', 'creditcardnumber', 'debitcardno', 'debitcardnumber'],

    /*
    |--------------------------------------------------------------------------
    | EngageFlow webhook format
    |--------------------------------------------------------------------------
    |
    | GUESSED until we have a real sample from EngageFlow. Every list is tried
    | in order; dot notation reaches nested fields ("custom_fields.lead_id").
    | Once the real format is known, put the exact keys first (or only).
    |
    */

    'engageflow' => [

        // Where the lead sits in the body. The body itself is also tried, and a
        // list (top-level array, or under one of these keys) is read as a batch.
        'container_keys' => ['data', 'lead', 'contact', 'payload', 'record', 'leads', 'contacts', 'records'],

        // EngageFlow's own id for the lead.
        'id_keys' => ['id', 'lead_id', 'contact_id', '_id', 'uuid'],

        // Our lead id, if Pabbly saved it into an EngageFlow (custom) field.
        // Only names that clearly mean OUR id: an "external_id" may be another
        // tool's number, which would confirm someone else's lead.
        'lead_ref_keys' => [
            'lead_ref', 'lp_lead_id', 'leadsync_id',
            'custom_fields.lead_ref', 'custom_fields.lead_sync_id',
            'meta.lead_ref', 'metadata.lead_ref',
        ],

        // Our field => EngageFlow keys (common names like "mobile" are also tried).
        'fields' => [
            'name' => ['name', 'full_name', 'contact.name'],
            'email' => ['email', 'email_address', 'contact.email'],
            'phone' => ['phone', 'mobile', 'phone_number', 'whatsapp', 'contact.phone'],
            'first_name' => ['first_name'],
            'last_name' => ['last_name'],
        ],

        // EngageFlow's date for the contact, first one that can be read.
        // ISO 8601 or a Unix timestamp in seconds; no timezone = UTC.
        'date_keys' => ['updated_at'],

        // Event name keys, and events that do NOT mean "this lead exists".
        'event_keys' => ['event', 'type', 'event_type', 'action'],
        // Case and separators don't matter: "contact_deleted" = "Contact Deleted".
        'ignored_events' => ['lead.deleted', 'contact.deleted', 'lead.delete', 'contact.delete', 'deleted', 'delete'],

        // Reject EngageFlow webhooks for clients that have no secret saved.
        // On by default: without it, anyone with the URL could fake confirmations.
        // Only false, 0 or off switch it off; blank means on.
        'require_secret' => ! in_array(env('LEADSYNC_ENGAGEFLOW_REQUIRE_SECRET', true), [false, '0', 'off', 'OFF', 'Off'], true),

        // Largest EngageFlow webhook body accepted.
        'max_body_kb' => (int) env('LEADSYNC_MAX_ENGAGEFLOW_BODY_KB', 2048),

        // A signed webhook with the same body is ignored for this many hours (0 = never).
        'replay_window_hours' => (int) env('LEADSYNC_ENGAGEFLOW_REPLAY_HOURS', 24),

        // Also accept the secret as ?secret=... in the URL. Off by default: URLs
        // end up in server access logs. Turn on only if EngageFlow can't send headers.
        'allow_query_secret' => (bool) env('LEADSYNC_ENGAGEFLOW_ALLOW_QUERY_SECRET', false),

        // Header that may carry an HMAC-SHA256 signature of the raw body.
        'signature_header' => env('LEADSYNC_ENGAGEFLOW_SIGNATURE_HEADER', 'X-Engageflow-Signature'),

        // Header that may carry the plain shared secret instead.
        'secret_header' => env('LEADSYNC_ENGAGEFLOW_SECRET_HEADER', 'X-Webhook-Secret'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Pabbly
    |--------------------------------------------------------------------------
    */

    'pabbly_timeout' => (int) env('LEADSYNC_PABBLY_TIMEOUT', 15),

    /*
    |--------------------------------------------------------------------------
    | Normalization
    |--------------------------------------------------------------------------
    |
    | Country code added to phone numbers that arrive without one
    | (e.g. "98765 43210" becomes "919876543210").
    |
    */

    'default_country_code' => env('LEADSYNC_DEFAULT_COUNTRY_CODE', '91'),

    // Length of a local mobile number (without country code) for the default country.
    'local_phone_length' => (int) env('LEADSYNC_LOCAL_PHONE_LENGTH', 10),

    // Numbers people type to skip a required field. Treated as "no phone", so
    // they never link different people. Numbers made of one repeated digit
    // (9999999999, 0000000000) are always ignored too.
    'junk_phones' => ['1234567890', '0123456789', '1234512345'],

    /*
    |--------------------------------------------------------------------------
    | Notifications
    |--------------------------------------------------------------------------
    */

    'notify_every_minutes' => (int) env('LEADSYNC_NOTIFY_EVERY_MINUTES', 15),

    // Circuit breaker (leads:check-confirmations, every 5 minutes): if Pabbly
    // accepted at least `min_leads` of a client's leads between
    // `expect_confirmation_minutes` and `window_minutes` ago, none is confirmed,
    // and EngageFlow sent no webhook since, the client's sends go on hold and
    // the team is told. Stops every lead being sent 3 times when EngageFlow is
    // silent.
    'breaker' => [
        'enabled' => (bool) env('LEADSYNC_BREAKER_ENABLED', true),
        'min_leads' => (int) env('LEADSYNC_BREAKER_MIN_LEADS', 5),
        'expect_confirmation_minutes' => (int) env('LEADSYNC_BREAKER_EXPECT_MINUTES', 15),
        'window_minutes' => (int) env('LEADSYNC_BREAKER_WINDOW_MINUTES', 60),
    ],

    'alerts' => [

        // Our team: gets every alert. Comma-separated emails, and/or a Slack
        // "Incoming Webhook" URL.
        'mail_to' => array_values(array_filter(array_map('trim', explode(',', (string) env('LEADSYNC_ALERT_EMAILS', ''))))),
        'slack_webhook_url' => env('LEADSYNC_SLACK_WEBHOOK_URL'),

        // Also email each client about their own failed leads (to clients.notify_to).
        'notify_clients' => (bool) env('LEADSYNC_NOTIFY_CLIENTS', false),

        // Most leads listed one by one in a summary; the rest are counted.
        'max_leads_listed' => 20,

        // More clients than this with new failures in one run: the team gets one
        // combined alert instead of one per client (likely one shared outage).
        'digest_over_clients' => (int) env('LEADSYNC_ALERT_DIGEST_OVER_CLIENTS', 3),

        // Send the team a short "alerts are working" message every morning. If it
        // stops arriving, email or Slack is broken.
        'daily_check' => (bool) env('LEADSYNC_DAILY_ALERT_CHECK', false),
        'daily_check_at' => env('LEADSYNC_DAILY_ALERT_CHECK_AT', '09:00'),

        // Times in alerts are shown in this timezone.
        'timezone' => env('LEADSYNC_ALERT_TIMEZONE', env('APP_TIMEZONE', 'UTC')),

        // A broken Pabbly webhook is reported at most once per client per this many minutes.
        'broken_webhook_cooldown_minutes' => 60,

        // The same for "no Pabbly webhook address is set", which lasts until one is added.
        'no_address_cooldown_minutes' => (int) env('LEADSYNC_NO_ADDRESS_COOLDOWN_MINUTES', 1440),

        // Health check: alert if a client got landing page leads but no EngageFlow
        // webhook for this many hours (EngageFlow's webhook may be switched off).
        'engageflow_silent_hours' => (int) env('LEADSYNC_ENGAGEFLOW_SILENT_HOURS', 6),

        // Health check: alert if a landing page that used to get leads got none for this many days.
        'lp_silent_days' => (int) env('LEADSYNC_LP_SILENT_DAYS', 7),

        // Health check: alert if this many EngageFlow contacts of a client matched a lead today but
        // were dated outside the allowed time (usually EngageFlow's clock or "updated_at").
        'misdated_contacts_threshold' => (int) env('LEADSYNC_MISDATED_CONTACTS_ALERT', 10),

        // The same health problem is reported at most once per this many hours.
        'health_cooldown_hours' => 24,

        // Health check: remind the team when a client on hold or switched off has
        // a lead waiting longer than this many hours.
        'held_leads_hours' => (int) env('LEADSYNC_HELD_LEADS_HOURS', 24),
    ],

    /*
    |--------------------------------------------------------------------------
    | Server
    |--------------------------------------------------------------------------
    |
    | On shared hosting (e.g. Hostinger) nothing can run all the time, so the
    | scheduler starts a queue worker every minute that stops when the queue is
    | empty. On a VPS with Supervisor, leave this off and run queue:work there.
    |
    */

    'queue_from_scheduler' => (bool) env('LEADSYNC_QUEUE_FROM_SCHEDULER', false),

    // Set true when a separate cron line runs the worker instead (DEPLOY.md
    // 1.8): safer on hosts that kill a cron job's child processes. The
    // scheduler still needs proc_open for its other jobs either way.
    // Only tells `leadsync:check` that something runs the queue.
    'worker_cron' => (bool) env('LEADSYNC_WORKER_CRON', false),

    // A queue worker started by the scheduler stops after this many seconds.
    'scheduled_worker_seconds' => (int) env('LEADSYNC_SCHEDULED_WORKER_SECONDS', 50),

    // /health and the dashboard report a problem when the scheduler has not run
    // for this many minutes, or a queued job has waited this long.
    'stale_scheduler_minutes' => 3,
    'stale_queue_minutes' => 5,

    // ...or a lead is this many minutes past its check time (reconcile isn't
    // keeping up, or keeps crashing).
    'overdue_lead_minutes' => 10,

    // ...or at least this many jobs crashed in the last hour. Fewer show as a
    // warning on the dashboard only, so one odd webhook doesn't page anyone.
    'failed_jobs_alarm' => (int) env('LEADSYNC_FAILED_JOBS_ALARM', 3),

    // Raw webhook logs are deleted after this many days (leads keep their own copy).
    // At least 8, because the health check looks back 7 days.
    'keep_webhook_logs_days' => (int) env('LEADSYNC_KEEP_WEBHOOK_LOGS_DAYS', 90),

    // "Sync history" lines (with the person's name, email and phone, also of
    // deleted leads) are deleted after this many days.
    'keep_lead_history_days' => (int) env('LEADSYNC_KEEP_LEAD_HISTORY_DAYS', 90),

    // The ids of EngageFlow contacts that confirmed a lead (no personal data) are
    // forgotten this many days after the last confirmation. At least 8.
    'keep_used_contacts_days' => (int) env('LEADSYNC_KEEP_USED_CONTACTS_DAYS', 365),

    // A received webhook whose processing failed (or that sat unprocessed this
    // many minutes) is queued again by webhooks:retry, up to this many times.
    // After that the team gets an alert, so no lead is lost silently.
    'webhook_retries' => 3,
    'webhook_stale_minutes' => 15,

];
