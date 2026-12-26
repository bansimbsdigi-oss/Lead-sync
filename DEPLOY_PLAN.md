# Lead Sync: plan for going live on shared hosting

You are putting Lead Sync (the admin panel and the webhooks) on shared hosting, at an address like `leads.your-domain.com`.
This is the plan: what to check, what to decide, and the order of work. The exact clicks and commands are in [DEPLOY.md](DEPLOY.md), written for Hostinger.
Rough effort: about 7 to 12 hours of work (estimates are under each stage), then a day or two of watching one client.

## Check the hosting plan first

| Need | Why | How to check |
|---|---|---|
| SSH access (typing commands on the server) | Install, update and fix the app | DEPLOY.md says Hostinger Premium, Business or Cloud. Elsewhere, ask your host. |
| PHP 8.4.1 or newer, for website, SSH and cron | The app does not start on older PHP | DEPLOY.md, "1.2 PHP" |
| PHP extensions (add-ons): `pdo_mysql`, `mbstring`, `openssl`, `curl`, `fileinfo`, `zip`, `intl`, `dom`/`xml`, `ctype`, `tokenizer`, `json`, `filter`, `xmlreader`, `iconv`, `session` | The app and admin panel use them | PHP settings in your panel, or `php -m` over SSH |
| `pcntl` extension (nice to have) | Stops a stuck job blocking the queue | `leadsync:check` warns if it is missing |
| `bcmath` extension (nice to have) | Some number handling can use it. Not a reason to stop. | `php -m` over SSH |
| MySQL 8.0+ or MariaDB 10.3+ | The app stores JSON (structured text) | Panel or phpMyAdmin shows the version. Check with your host. |
| Cron (timed jobs) every 1 minute, two entries | All background work runs from cron | Panel, "Cron Jobs". Check with your host. |
| `proc_open` allowed for command-line PHP (lets PHP start other programs) | The every-minute jobs cannot run without it, even with two cron lines | Ask your host, or run `php -r "var_dump(function_exists('proc_open'));"` with the 8.4 path. It must say `true`. |
| Outgoing HTTPS and SMTP (email sending) on port 465 | Pabbly, Slack and alert emails | Ask your host. Tested again in stage 5. |
| Web folder can point to `lead-sync/public` | Keeps passwords and code off the web | DEPLOY.md, "1.7 Point the web folder at `lead-sync/public`" |

You do not need Node, Redis or Supervisor.

**If any of these is missing, stop: upgrade the plan or use a VPS (your own virtual server).** Exceptions: `pcntl` and `bcmath` are optional, and SSH can be worked around (end of stage 3), but updates and fixes become much harder.

## Decisions to make before starting

| Decision | Options | Recommended |
|---|---|---|
| Address | Subdomain, or a whole domain | Subdomain: `leads.your-domain.com`. Never replace your main website's folder. |
| How code gets to the server | Git (private online copy) or zip upload | Git. Updates are one command, and you can go back. |
| Who gets alerts | Email, Slack, or both | Both. One broken channel then does not silence everything. |
| Confirmed leads | Delete, or keep | Delete (the default) holds less personal data. Keep if you need the history in the tool. The original form submission stays in Webhook logs for 90 days (`LEADSYNC_KEEP_WEBHOOK_LOGS_DAYS`). |
| Grace minutes (wait before sending to Pabbly) | `0` or `5` | `5` if your landing pages also post to EngageFlow directly (the flow in [ENGAGEFLOW.md](ENGAGEFLOW.md)). Otherwise `0`. |
| Admin login | Email, optional username, password | A real mailbox you read, and a password of 12+ characters kept in a password manager. |
| Phone country code and alert timezone | Defaults are `91` and `Asia/Kolkata` | Change them only if your leads or team are elsewhere. |

## Things to have ready

- [ ] Hosting login, with SSH access turned on and someone who can use it
- [ ] Access to your domain's DNS (the domain's address book)
- [ ] A private GitHub account (for the Git way)
- [ ] A mailbox for alerts (`alerts@your-domain.com`) and a Slack webhook URL if you use Slack
- [ ] The Pabbly webhook URL for the first client (must start with `https://`)
- [ ] EngageFlow's side ready: the webhook, the contact API for Pabbly and the `lead_ref` field (plus the form endpoint if you use grace minutes `5`). See [ENGAGEFLOW.md](ENGAGEFLOW.md). **Ask them for a date first. Stage 6 cannot finish without this, and it is not in the hours above.**
- [ ] Access to the first client's landing page forms, and a password manager

## Stages

### 1. Prepare the code

**Goal:** a tested copy of the app, ready to send to the server. **Who:** Developer. **Effort:** about 1 hour.

- [ ] On your PC, run `php artisan test`. Everything should pass.
- [ ] Git way: make the first commit and push it (DEPLOY.md, "1.5 Get the code onto the server"). The project has no commits and no remote yet:

```bash
git add .
git rm -r -q --cached .claude   # assistant settings, not app code
git status          # .env and the sqlite database must NOT be listed
git commit -m "First release"
git remote add origin git@github.com:<you>/lead-sync.git
git push -u origin main
```

- [ ] Zip way: follow the same section. Also leave out `.git`, `.claude`, `.phpunit.result.cache`, the log files and `bootstrap/cache/*.php`. Keep the empty folders inside `storage`.

**Done when:** tests pass, and the code is in the private repository (or the zip is made).

### 2. Prepare hosting

**Goal:** an empty, ready server. **Who:** Owner, with Developer for the PHP check. **Effort:** 1 to 2 hours.

- [ ] Create the subdomain and turn on SSL: DEPLOY.md, "1.1 Domain and HTTPS"
- [ ] Set PHP 8.4 and extensions, and note the path of PHP 8.4 over SSH: DEPLOY.md, "1.2 PHP"
- [ ] Create the database and user: DEPLOY.md, "1.3 Database"
- [ ] Create the alert mailbox: DEPLOY.md, "1.4 Mailbox for alerts"

**Done when:** `https://leads.your-domain.com` opens without a certificate warning, SSH works, and you have the database name, user and password saved.

### 3. Install the app

**Goal:** the admin login page opens. **Who:** Developer. Owner supplies passwords. **Effort:** 1 to 2 hours.

- [ ] Put the code in `lead-sync`, **outside** `public_html`: DEPLOY.md, "1.5 Get the code onto the server"
- [ ] Fill in `.env` (the settings file), install, create the key, build the tables: DEPLOY.md, "1.6 Settings". See also the settings table below.
- [ ] If plain `php` is not 8.4, run Composer (the package installer) with the 8.4 path too:

```bash
/opt/alt/php84/usr/bin/php "$(command -v composer)" install --no-dev --optimize-autoloader
```

If this prints script text or a syntax error, ask your host for the path to `composer.phar`.

- [ ] `storage` and `bootstrap/cache` must be writable. `leadsync:check` reports it if not.
- [ ] No extra step for new database changes: `php artisan migrate --force` includes the two newest ones (lead form fields, EngageFlow date).
- [ ] Create the admin user (end of "1.6 Settings"). Then delete `ADMIN_EMAIL`, `ADMIN_USERNAME` and `ADMIN_PASSWORD` from `.env`.
- [ ] Save the `APP_KEY` line in your password manager. **Never create a new one.** Saved Pabbly URLs and secrets are locked with it.
- [ ] Point the web folder: DEPLOY.md, "1.7 Point the web folder at `lead-sync/public`"

**Done when:** `https://leads.your-domain.com` shows the admin login, you can sign in, and `https://leads.your-domain.com/.env` does **not** show the file.

**If you have no SSH:** SSH is strongly recommended, and DEPLOY.md does not cover going without it. You would need to:

- Run `composer install --no-dev --optimize-autoloader` on a copy of the project on a PC with the same PHP version. Upload the result, including `vendor` and `public`, but **not** `.env`, `database/database.sqlite`, `node_modules`, `.git`, `.claude`, the log files or `bootstrap/cache/*.php`. On the server, create `.env` from `.env.production.example`. (`vendor` is about 113 MB with test tools, less without.)
- Get a key on the PC with `php artisan key:generate --show` and paste it into `.env`.
- Run `php artisan migrate --force`, then the admin user command, as temporary cron jobs, with the PHP 8.4 path and the full path to `artisan`. Delete each job as soon as it has run once. Never use `migrate:fresh`: it wipes the database. `bash deploy.sh` and the stage 5 checks need the same workaround.
- Change the web folder in the panel, because you cannot make a symlink (shortcut folder). Check with your host.

### 4. Background work

**Goal:** leads are processed without anyone clicking. **Who:** Developer. **Effort:** about 30 minutes.

- [ ] Add cron line 1 (the scheduler), every minute: DEPLOY.md, "1.8 Cron job (required)"
- [ ] Add cron line 2 (the queue worker, which processes and sends leads), every minute: same section
- [ ] Use the PHP 8.4 path in **both** lines. With older PHP, cron can fail silently.
- [ ] In `.env`, set `LEADSYNC_QUEUE_FROM_SCHEDULER=false` and `LEADSYNC_WORKER_CRON=true`. **The example file has the opposite values, so you must change both.**
- [ ] Run `php artisan optimize` (with the 8.4 path) after any `.env` change.

**Done when:** after 2 or 3 minutes, `/api/health` shows `scheduler`, `lead_check` and `queue` as OK. The queue also shows OK when it is empty, so cron line 2 is only proven in stage 6, when your first test sign-up appears as a lead within a minute or two.

### 5. Check

**Goal:** no failures, and alerts reach you. **Who:** Developer runs, Owner confirms the alerts. **Effort:** about 1 hour.

- [ ] Run the checks: DEPLOY.md, "1.9 Check everything" (includes `leadsync:check --network`)
- [ ] Fix every FAIL. Read every WARN.
- [ ] Open `https://leads.your-domain.com/api/health`. It should say `"status":"ok"`.
- [ ] Run `php artisan leadsync:test-alert`. Email and Slack both arrive.
- [ ] Check the alert email is not in spam. Set up SPF and DKIM (email sender proof) as section 1.9 says.
- [ ] Log in to `/admin`. Remember that **every** user account can log in there.
- [ ] Add the uptime monitor on `/api/health`: DEPLOY.md, "1.10 Uptime monitor (strongly recommended)"
- [ ] Turn on backups: DEPLOY.md, "1.11 Backups"

**Done when:** no FAIL lines, health is `ok`, you have seen the test alert yourself, and the monitor and backups are on.

### 6. Connect one test client, end to end

**Goal:** one lead travels landing page → Lead Sync → Pabbly → EngageFlow → confirmed. **Who:** Owner and Developer. **Effort:** 2 to 4 hours.

- [ ] Add the client with **Hold Pabbly sends ON**: DEPLOY.md, "3.1 In Lead Sync (admin panel)"
- [ ] Set up EngageFlow's webhook: DEPLOY.md, "3.2 In EngageFlow"
- [ ] Set up the Pabbly workflow, saving `lead_id` in EngageFlow: DEPLOY.md, "3.3 In the Pabbly workflow"
- [ ] Set up one landing page form: DEPLOY.md, "3.4 Landing pages". While on hold, real sign-ups wait, so use a quiet time.
- [ ] If this form already sends leads straight to Pabbly, write that old URL down, then replace it with the Lead Sync URL. Leaving both sends every lead twice. If something goes wrong, put the old URL back. (Keep a direct post to EngageFlow only if you chose grace minutes `5`.)
- [ ] Test on hold: DEPLOY.md, "3.5 Test while on hold"
- [ ] Look at the first real EngageFlow webhook in **Webhook logs**. The app's idea of its format is still a **guess**. Fix it in `config/leadsync.php` if email, phone or `lead_ref` are not found.
- [ ] Turn hold off and submit your own test sign-up with a new email and phone.
- [ ] If grace minutes is `5`, also test the Pabbly path: use another new email on a form that posts **only** to Lead Sync. It should go to Pabbly after 5 to 7 minutes, then be confirmed.

**Done when:** your test sign-up reaches EngageFlow **once**, with the right list and tag, and Lead Sync counts it as Synced. (With delete on, it leaves the Leads page.)

### 7. Go live

**Goal:** real clients, watched and backed up. **Who:** Owner, Developer on call. **Effort:** about 1 hour, then watching.

- [ ] Delete the test contacts and confirm **Hold Pabbly sends** is OFF: DEPLOY.md, "3.6 Go live"
- [ ] Watch for a day or two. Then add clients one at a time.

**Done when:** the first client has had a full day with Synced growing and no unexplained Failed leads.

## Settings to set in `.env`

Only the ones you must fill in or decide. True/false values must be written `true` or `false`.

| Setting | Value to use |
|---|---|
| `APP_URL` | `https://leads.your-domain.com` (exactly) |
| `APP_ENV`, `APP_DEBUG` | `production`, `false` (already set in the example) |
| `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | From stage 2 |
| `MAIL_USERNAME`, `MAIL_FROM_ADDRESS`, `MAIL_PASSWORD` | Your alert mailbox |
| `MAIL_HOST` | `smtp.hostinger.com` on Hostinger. Elsewhere, ask your host (port and scheme too). |
| `LEADSYNC_QUEUE_FROM_SCHEDULER` | `false` (change it) |
| `LEADSYNC_WORKER_CRON` | `true` (change it) |
| `LEADSYNC_ALERT_EMAILS` | `<you@your-domain.com,team@your-domain.com>` |
| `LEADSYNC_SLACK_WEBHOOK_URL` | `<Slack webhook URL>`, if you use Slack |
| `LEADSYNC_DAILY_ALERT_CHECK` | `true` if you want a daily "alerts work" message |
| `LEADSYNC_GRACE_MINUTES` | `5` if pages also post to EngageFlow, else `0` |
| `LEADSYNC_DELETE_MATCHED_LEADS` | `true` deletes confirmed leads and their form fields, `false` keeps them. The original form submission stays in Webhook logs for 90 days (`LEADSYNC_KEEP_WEBHOOK_LOGS_DAYS`). |
| `LEADSYNC_DEFAULT_COUNTRY_CODE`, `LEADSYNC_ALERT_TIMEZONE` | `91`, `Asia/Kolkata`, unless you are elsewhere |
| `ADMIN_EMAIL`, `ADMIN_USERNAME`, `ADMIN_PASSWORD` | Only until the admin user exists, then delete |

Leave these at their defaults unless you have a reason: `LEADSYNC_EARLY_WEBHOOK_SECONDS` (120), `LEADSYNC_DATE_MATCH_HOURS` (24), `LEADSYNC_MAX_LEAD_FIELDS` (300).

## After go-live

**Updating** (DEPLOY.md, "2. Updating later"):

- Git way: test on your PC, push, then run `bash deploy.sh` on the server.
- Zip way: keep a copy of the old version, upload the changed files, then run `bash deploy.sh --no-pull`.
- If plain `php` is not 8.4: `PHP=/opt/alt/php84/usr/bin/php bash deploy.sh`.
- Do not update during a busy campaign. Do not use maintenance mode, because leads sent then can be lost.

**Going back:** with Git, use the command `deploy.sh` prints (same section). Database changes stay. Fix the problem in the repository before you pull again. With zip, upload your saved copy.

**Watch in the first week:**

- [ ] `/api/health` and the dashboard, daily
- [ ] Failed and unusable leads
- [ ] **Webhook logs**: landing page and EngageFlow entries both arriving
- [ ] Size of `storage/logs` (one file a day, 30 days kept) and of the database
- [ ] Compare the lead count with the form tool's own records

**Backups:** only `.env` and the database cannot be rebuilt. Keep a copy somewhere other than your host, and test one restore.

If something is wrong, start with DEPLOY.md, "4. Troubleshooting".

## Risks on shared hosting

| Risk | What happens | What we do |
|---|---|---|
| Cron stops, or runs old PHP | Leads stop being checked, with no error | PHP 8.4 path in both lines, uptime monitor on `/api/health` |
| Site is down for a moment (maintenance, resource limit, expired domain) | Many form tools do not retry, so the lead is lost | Keep a second copy at the form (for example, email on submit). Auto-renew the domain. |
| Host kills long or extra processes | Queue stalls, leads wait | Second cron line with short runs. Check `leadsync:check` and health. |
| No always-running worker | Leads go out in about a minute, not instantly. A big backlog is slow. | Accept it. Release held clients at quiet times. Move to a VPS if volume grows. |
| EngageFlow webhook is silent or in an unexpected format | Leads are resent, then Failed | Test with a real webhook first. The app puts a client on hold automatically in many cases. |
| A burst or spam hits the webhook limit | Some sign-ups are refused (error 429) | Watch logs. Raise the `LEADSYNC_..._RATE_LIMIT` settings if real traffic needs it. |
| `.env` lost or `APP_KEY` changed | Saved Pabbly URLs and secrets cannot be read | Back up `.env`. Never run setup twice. |
| Database or disk fills up | Sign-ups and updates fail | Check sizes monthly. Ask your host for your limits. |

More detail: [RISKS.md](RISKS.md).

## Final checklist

Tick all of these before you tell clients it is live.

- [ ] `https://leads.your-domain.com` has SSL and shows the admin login
- [ ] `/.env` cannot be opened in a browser
- [ ] `APP_DEBUG=false`
- [ ] `APP_KEY` and `.env` are saved somewhere safe
- [ ] Admin lines are removed from `.env`
- [ ] Both cron lines run on PHP 8.4
- [ ] `LEADSYNC_QUEUE_FROM_SCHEDULER=false` and `LEADSYNC_WORKER_CRON=true`
- [ ] Grace minutes matches how your landing pages work
- [ ] `leadsync:check --network` has no FAIL
- [ ] `/api/health` says `ok`
- [ ] Test alert received by email (not spam) and Slack
- [ ] Uptime monitor is on
- [ ] Backups are on
- [ ] One test sign-up went all the way to EngageFlow, once
- [ ] Test contacts are deleted and **Hold Pabbly sends** is OFF
