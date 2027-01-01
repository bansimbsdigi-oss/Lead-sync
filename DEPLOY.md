# Deploying Lead Sync on Hostinger

This guide is for Hostinger **shared or cloud web hosting** (hPanel) with a MySQL database.
hPanel menu names change from time to time; if a menu isn't where this says, use hPanel's search.

**What runs where**

| Piece | On Hostinger |
|---|---|
| Website, admin panel, webhooks | The domain or subdomain's web folder points at `lead-sync/public` |
| Database | MySQL (hPanel > Databases) |
| Every-minute jobs (check leads, resend to Pabbly, alerts) | A cron job running `artisan schedule:run` |
| Queue (processing webhooks, sending to Pabbly) | **A second cron job**, also every minute (section 1.8) |
| Alert emails | A Hostinger mailbox over SMTP |

You need a plan with **SSH access** (Premium, Business or Cloud).

---

## 1. One-time server setup

### 1.1 Domain and HTTPS
1. Choose the address, e.g. `leads.your-domain.com`. Create it under **Domains > Subdomains** (or use a whole domain).
2. Turn on the free SSL certificate for it (**Security > SSL**) and force HTTPS.

### 1.2 PHP
1. **Advanced > PHP Configuration**: choose **PHP 8.4** for the site. **8.4.1 or newer is required**: on 8.3 the app doesn't start at all.
2. Under PHP extensions, make sure these are on: `pdo_mysql`, `mbstring`, `openssl`, `intl`, `fileinfo`, `curl`, `zip`, `dom`, `xml`, `xmlreader`, `iconv`, `ctype`, `tokenizer`, `session` (most are on by default). `bcmath` is nice to have.
3. Over SSH, check the command-line PHP: `php -v`. It is often a different version from the website's. If it isn't 8.4, use the full path instead, e.g. `/opt/alt/php84/usr/bin/php` (run `ls /opt/alt/` to see which versions exist). Use that path everywhere below where it says `php`.

### 1.3 Database
**Databases > MySQL Databases**: create a database and a user with a strong password. Note the full names (they start with your account prefix, e.g. `u123456789_leadsync`). The host is `localhost`.

### 1.4 Mailbox for alerts
**Emails**: create a mailbox such as `alerts@your-domain.com`. Its password goes in `.env`.

### 1.5 Get the code onto the server
Connect with SSH (**Advanced > SSH Access** shows the command). Your site folders are under `~/domains/`.

**With Git (recommended)**: put the project in a private GitHub repository, then on the server:
```bash
cd ~/domains/your-domain.com
git clone git@github.com:<you>/lead-sync.git lead-sync
```
(Add the server's SSH key, shown in hPanel under **Advanced > Git**, to the GitHub repository's deploy keys.)

Git is what makes a failed update easy to undo (section 2).

> **Before cloning:** the project folder has no commits and no remote repository yet, so there is nothing to clone. Make a first commit and push it to your private GitHub repository (check that `.env` is not included), or use the upload method below.

**Without Git** (uploading the files; there is no easy way back, so keep a copy of the version you upload): zip the project on your computer *without* `vendor`, `node_modules`, `.env`, `database/database.sqlite`, `.git`, `.claude`, the log files and `bootstrap/cache/*.php`, upload it with **File Manager** to `~/domains/your-domain.com/`, and extract it into a `lead-sync` folder.

Keep the app **outside** `public_html`, so only `lead-sync/public` is reachable from the web.

### 1.6 Settings
```bash
cd ~/domains/your-domain.com/lead-sync
cp .env.production.example .env
chmod 600 .env     # only your account may read it: it holds the passwords and the key
nano .env          # fill in every <...>
composer install --no-dev --optimize-autoloader
php artisan key:generate
php artisan migrate --force
```
Composer must also run on PHP 8.4. If plain `php` is not 8.4, use: `/opt/alt/php84/usr/bin/php "$(command -v composer)" install --no-dev --optimize-autoloader`

Rules for `.env`: true/false settings must be `true` or `false` (`off` and `no` count as ON, except `LEADSYNC_ENGAGEFLOW_REQUIRE_SECRET`, which `false`, `0` or `off` switch off), a blank number is read as 0 (blank `LEADSYNC_MAX_ATTEMPTS` means 3), and put quotes around any value containing `#` or spaces (e.g. a password).

Optional: `TRUSTED_PROXIES` (comma-separated proxy addresses) limits which proxies are trusted to report the visitor's IP address. Leave it unset unless you know your host's proxy addresses.

Back up the `APP_KEY` line from `.env` somewhere safe (a password manager). **Without it, the saved Pabbly URLs and EngageFlow secrets can't be read.**

> **Run this section only once.** Never run `cp .env.production.example .env` or `key:generate` again on a live server: a new key makes every saved secret unreadable, every send crash, and every lead fail. If the key ever must change, put the old one in `APP_PREVIOUS_KEYS=base64:...` so old secrets still open, then re-save each client. `leadsync:check` and `/api/health` report a key that no longer opens the secrets.

Create your admin login: put `ADMIN_EMAIL` and `ADMIN_PASSWORD` (at least 12 characters; a shorter one is refused) in `.env`, run
`php artisan db:seed --class=AdminUserSeeder --force`, then delete the three lines `ADMIN_EMAIL`, `ADMIN_USERNAME` and `ADMIN_PASSWORD` from `.env`.
(Or run `php artisan make:filament-user` and answer the questions. Use a password of at least 12 characters: this command does not check it.)

**Managing logins later** (over SSH, in the app folder):
- **Add a person:** `php artisan make:filament-user` (password of at least 12 characters).
- **Change a password:** put that person's `ADMIN_EMAIL` and the new `ADMIN_PASSWORD` in `.env`, run `php artisan db:seed --class=AdminUserSeeder --force`, then delete those lines again. (It also sets the person's display name to "Admin".) Use the exact email: a new one creates a new login.
- **Remove a person:** `php artisan tinker --execute="App\Models\User::where('email', 'person@example.com')->delete();"`, with their email. Keep at least one login.

### 1.7 Point the web folder at `lead-sync/public`
The subdomain's web folder must serve `lead-sync/public`. The simplest way is a symlink, done once over SSH.

1. Create the subdomain in hPanel (**Domains > Subdomains**, e.g. `leads`). hPanel shows its folder. Usually it is `~/domains/your-domain.com/public_html/leads` or `~/domains/leads.your-domain.com/public_html`.
2. Replace **that folder only** with a link to the app. Put the subdomain's folder in `SITE_DIR`:
```bash
SITE_DIR=~/domains/your-domain.com/public_html/leads   # the SUBDOMAIN's folder from hPanel
mv "$SITE_DIR" "${SITE_DIR}_old"                     # keep the old folder until the site works
ln -s ~/domains/your-domain.com/lead-sync/public "$SITE_DIR"
```
> ⚠️ Never point `SITE_DIR` at the main domain's own `public_html` unless the whole domain is only for Lead Sync. Replacing it takes the main website offline.

Open `https://leads.your-domain.com`: it should go to the admin login. If Hostinger shows "403" or an empty page, it doesn't follow the link. Use **Websites > your subdomain > Advanced > Change document root** to point it at `lead-sync/public` instead, if your plan offers it, or ask Hostinger support to.

### 1.8 Cron job (required)
**Advanced > Cron Jobs**, custom, **every minute** (`* * * * *`):
```
/opt/alt/php84/usr/bin/php /home/<u123456789>/domains/your-domain.com/lead-sync/artisan schedule:run >> /dev/null 2>&1
```
Use the same PHP 8.4 path that worked in 1.2: the cron's default `php` may be older, and then cron fails silently. This entry runs the scheduled jobs: checking leads, resending, alerts, the hourly health check and nightly clean-up.

**The queue worker: a second cron line (recommended on Hostinger).** It processes webhooks and sends to Pabbly. Add a second job, also every minute:
```
cd /home/<u123456789>/domains/your-domain.com/lead-sync && flock -n storage/framework/worker.lock /opt/alt/php84/usr/bin/php artisan queue:work --stop-when-empty --max-time=50 --sleep=3 >> /dev/null 2>&1
```
Then in `.env`: `LEADSYNC_QUEUE_FROM_SCHEDULER=false` and `LEADSYNC_WORKER_CRON=true` (the example file ships with the opposite values), and run `php artisan optimize`. (`flock` makes sure only one worker runs at a time.)

**Alternative (one cron job only):** keep `LEADSYNC_QUEUE_FROM_SCHEDULER=true` and `LEADSYNC_WORKER_CRON=false`, and the scheduler starts the worker itself. Both setups need `proc_open`, because the scheduler starts each timed job as its own process. Check it with the PHP 8.4 path: `php -r "var_dump(function_exists('proc_open'));"` must say `true`. The one-cron setup also works only if the host doesn't kill a cron job's background processes. To check, run `ps aux | grep queue:work` over SSH a few times in a minute: you should see it most of the time. If you see it only for a second or two, the host is killing it: use the second cron line.

### 1.9 Check everything
```bash
php artisan optimize
php artisan filament:optimize
php artisan leadsync:check --network
```
Wait 2 minutes after adding the cron job, so "Cron runs every minute" turns OK. Fix every **FAIL**. Read the **WARN** lines (a client with no landing pages yet is fine).

Also open `https://leads.your-domain.com/api/health`. It should show `"status":"ok"`.

Then try the alerts: `php artisan leadsync:test-alert`. Every channel should arrive. Set **both** email and Slack if you can (`LEADSYNC_ALERT_EMAILS` and `LEADSYNC_SLACK_WEBHOOK_URL`), so one broken channel doesn't silence everything. With `LEADSYNC_DAILY_ALERT_CHECK=true` the team gets a short "alerts are working" message every morning: if it stops, alerts are broken.
Check once that alert emails don't land in spam (e.g. send one to mail-tester.com): the domain needs SPF and DKIM records, which hPanel sets up under **Emails**.

### 1.10 Uptime monitor (strongly recommended)
If the cron job ever stops, leads quietly stop being checked, and nothing inside the app can tell you. Add a free monitor (e.g. UptimeRobot) on
`https://leads.your-domain.com/api/health` that alerts you when it doesn't answer **200**. The page returns **503** when:
- cron has stopped, or the lead check (`leads:reconcile`) stopped finishing,
- leads are more than 10 minutes past their check time,
- the queue is stuck, or 3+ jobs crashed in the last hour (1-2 only show on the dashboard),
- `APP_DEBUG` is on in production, or `APP_KEY` no longer opens the saved secrets.
Turn on the monitor's SSL-certificate expiry check too, if it has one.

### 1.11 Backups
Turn on Hostinger's automatic backups. The `.env` file and the database are the only things that can't be rebuilt from the code.

---

## 2. Updating later

```bash
cd ~/domains/your-domain.com/lead-sync
bash deploy.sh          # or: PHP=/opt/alt/php84/usr/bin/php bash deploy.sh
```
It prints the current version, pulls the code (if using Git), checks the server can run it (if not, it puts the old code back and stops), installs packages, migrates, rebuilds caches, restarts the queue and runs `leadsync:check`. If a step fails, it ends with `DEPLOY FAILED at step: ...`, the previous version and the command to go back.
If only the final check fails, it says `Deployed, but the setup check found problems`: the new code is live, so fix the listed items (no need to go back). On a first deploy, before the cron job is set up (section 1.8), the check is expected to fail.

Every deploy must run the database migrations, because updates can add tables and columns. `deploy.sh` does this; if you deploy by hand, run `php artisan migrate --force`. The **Sync history** screen needs a new table (`lead_events`), so run the migrations when you put this update on the server.
**Once, after updating from a version that saved form passwords and card numbers:** run `php artisan leadsync:redact-stored-payloads` to remove them from the submissions, lead fields and sent data already stored.

It does **not** use maintenance mode, because that would reject webhooks and lose leads.

**If an update goes wrong**, go back to the version it printed at the start (if you ran it again after a failure, use the commit from the first run):
```bash
git reset --hard <previous commit> && bash deploy.sh --no-pull
```
Without Git, upload the new files first, then run `bash deploy.sh --no-pull`. Uploading over the old folder keeps files that no longer exist in the new version, and those can break the app: delete them too, or extract into a fresh folder, copy `.env` and `storage` from the old one, and switch the folders.

After changing `.env`, always run `php artisan optimize` again (settings are cached).

---

## 3. Adding clients one by one

Go live with **one client first**, watch it for a day or two, then add the next.

### 3.1 In Lead Sync (admin panel)
1. **Clients > New**: name, Pabbly webhook URL, and keep the generated EngageFlow secret. Turn **Hold Pabbly sends ON**.
2. Open the client and copy its **Landing page webhook** URL (one for all of this client's pages), and its **EngageFlow webhook URL** and **secret**.
3. **Landing pages** (optional up front): add each page with its **Page URL**, list and tag. Pages you don't add are created automatically the first time a lead arrives from them; open them afterwards to add their list, tag and field mapping. If a form uses unusual field names (`your_mobile`, `whatsapp_no`), add them in the page's field mapping.

### 3.2 In EngageFlow
Add an outgoing webhook for "lead/contact created" (and "updated", if available) to the client's EngageFlow webhook URL. Send the secret in the `X-Webhook-Secret` header (or sign the body with it: HMAC-SHA256 in `X-Engageflow-Signature`). Only if EngageFlow cannot send headers, set `LEADSYNC_ENGAGEFLOW_ALLOW_QUERY_SECRET=true` and add `?secret=...` to the URL instead.

### 3.3 In the Pabbly workflow
- Trigger: the webhook URL you saved in the client (or the landing page).
- Fields Lead Sync sends: `lead_id`, `name`, `email`, `phone`, `client`, `landing_page`, `landing_page_url`, `list`, `tag`, `campaign`, `attempt`, `submitted_at`.
- Every other form field from the landing page (for example `utm_source`) is also sent, under its cleaned name. A name already used above gets `lp_` in front (`lp_list`). A form's own `lead_id` is sent as `form_lead_id`, and its `lead_ref` or `leadsync_id` is not sent.
- Form fields named like passwords, card numbers or captcha answers are removed before a submission is saved or sent (the saved copy shows `[removed]`). They are recognised by the field's name (`ignored_field_keys` and `ignored_field_contains` in `config/leadsync.php`), so a secret in a field with another name is kept. A submission that can't be read at all is logged as it arrived.
- **Save `lead_id` into an EngageFlow custom field** (e.g. `lead_ref`). Matching is then exact. Without it, matching falls back to email, then phone.
- If possible, **find the contact before creating it**. Lead Sync resends a lead when EngageFlow doesn't confirm it in time, and this avoids duplicates.
- Keep any delay step **under 5 minutes**. Lead Sync expects EngageFlow's confirmation within about 15 minutes; if several leads go unconfirmed, it puts the client on hold.

### 3.4 Landing pages
Paste the **client's landing page webhook** into every page's form (its webhook / integration settings, or the page code).

**Send the page address with each lead**, so Lead Sync knows which page it came from:
- Hand-coded forms: add `page_url: location.href` to the data you post (or a hidden field `<input type="hidden" name="page_url">` filled with `location.href`).
- Elementor: **Advanced Data** may be on or off. Either way the form must send the page address: add a hidden field named `page_url` with the page address.
- Other form tools: add a hidden field named `page_url` with the page address, if the tool allows it.

The page address must be an `http://` or `https://` address. Pabbly webhook URLs must be `https://` on the normal port (443). Submissions over 256 KB, not counting uploaded files, are refused (`LEADSYNC_MAX_LP_BODY_KB`).

After setting up a form, send one test submission and check that the lead shows the right name, email and phone in the admin panel.

Without it, Lead Sync uses the browser's address headers when there are any. If it still can't tell, the lead is filed under the client's **Unknown page** (it is still processed and sent normally, just without a page's list or tag).
Addresses are compared without `www`, `https` and `?utm=...` parts, so ad tracking links still match.
Each page also keeps its own webhook URL (on the landing page's screen), if you'd rather use that for a page.

### 3.5 Test while on hold
1. In the client page, press **Send test lead**: Pabbly should answer OK, and the test contact should appear in EngageFlow.
2. Submit each real form once yourself.
3. **Webhook logs**: check that the landing page webhooks arrived and the lead's name, email and phone were read correctly.
4. Check that **EngageFlow's webhooks** arrive too. The first real one shows EngageFlow's exact format. If Lead Sync can't find the email, phone or our `lead_ref` in it, the keys need adjusting in `config/leadsync.php` (the `engageflow` section). Send me one webhook's payload and I'll set it.
5. Delete the test contacts from EngageFlow.

### How a lead flows
1. A landing page sends the lead. If EngageFlow has just reported this person (its contact dated no more than 2 minutes before the sign-up, for example because the form also posts to EngageFlow), the lead is matched and deleted (below). Someone EngageFlow only knows from earlier is still sent, so they get this page's list and tag.
2. If not, it is sent to Pabbly (try 1) once EngageFlow data has arrived for that client, or after a day without any.
3. Lead Sync gives EngageFlow 8 hours after each try to report the contact. As soon as it does, the lead is matched and deleted. If not, it is sent again, once EngageFlow has sent data since the last try, or after one more day. A send Pabbly did not accept is tried again after the 8 hours without waiting for EngageFlow.
4. After 3 tries without a match the lead becomes **Failed** and the team gets an alert (within 15 minutes).

If your landing pages *also* send leads to EngageFlow directly, set `LEADSYNC_GRACE_MINUTES=5` so Lead Sync waits for those first instead of sending them to Pabbly too.

### What happens to a matched lead
As soon as EngageFlow confirms a lead, Lead Sync **deletes it**, along with its sends to Pabbly and the matching EngageFlow record. A count per client per day is kept, so the dashboard still shows "Synced", and **Sync history** keeps a short record (name, email, phone and what happened) for 90 days. The **Leads** page therefore only shows leads that are still waiting, failed or unusable. The original form submission stays in **Webhook logs** for 90 days.
To keep matched leads with their history instead, set `LEADSYNC_DELETE_MATCHED_LEADS=false` and run `php artisan optimize`.

### 3.6 Go live
Turn **Hold Pabbly sends OFF**. Waiting leads are sent on the next minute if EngageFlow data has arrived for the client (or they are more than a day old). Others wait for it, for a day at most.
For the first day, glance at the dashboard: "Synced" should grow and "Failed" stay at 0. Then add the next client.

---

## 4. Troubleshooting

| Symptom | Look at |
|---|---|
| `/api/health` says scheduler not OK | The cron job: right PHP path? Right folder? Check hPanel's cron output/email. |
| Queue not OK / leads stay "Pending" | The queue worker (section 1.8). With the second cron line: is it there, with the right PHP path and folder, and `LEADSYNC_QUEUE_FROM_SCHEDULER=false`, `LEADSYNC_WORKER_CRON=true`? Without it: `LEADSYNC_QUEUE_FROM_SCHEDULER=true`. After changing `.env`, run `php artisan optimize`. |
| "Crashed jobs" on the dashboard | `storage/logs/laravel-*.log`, then `php artisan queue:retry all` |
| Every lead fails, Pabbly says OK | EngageFlow's webhook: switched on? Right URL and secret? See **Webhook logs** filtered by EngageFlow. |
| "Pabbly sends put on hold" alert | Lead Sync stopped sending for that client because Pabbly accepted leads but EngageFlow confirmed none. Fix the Pabbly workflow or EngageFlow webhook, then turn **Hold Pabbly sends** off and retry the failed leads. |
| `/api/health` says `lead_check` not OK | `leads:reconcile` is failing or very slow: newest log in `storage/logs`. |
| `/api/health` says `settings` not OK | `APP_DEBUG=true` (set false, then `php artisan optimize`) or `APP_KEY` changed (put the old one back). |
| "Pabbly webhook broken" alert | The client's or landing page's Pabbly URL; is the workflow switched on? |
| Webhooks rejected with 429 | Too many to one webhook URL per minute: raise `LEADSYNC_CLIENT_WEBHOOK_RATE_LIMIT` (a client's shared landing page webhook, 300), `LEADSYNC_WEBHOOK_RATE_LIMIT` (one page's own webhook, 120) or `LEADSYNC_ENGAGEFLOW_RATE_LIMIT` (EngageFlow). |
| Leads land on "Unknown page" | The form isn't sending the page address: add a `page_url` field (section 3.4). |
| Odd automatic landing pages appear | Someone posted junk to the client webhook. Turn those pages off (their leads are then refused). At most 20 are created per client per day (`LEADSYNC_AUTO_PAGES_PER_DAY`). |
| "Webhook(s) could not be processed" alert | The error in **Webhook logs** for that log number. After fixing the cause: `php artisan webhooks:retry --given-up`. |
| EngageFlow webhooks rejected with 401 | The client's secret must match what EngageFlow sends in `X-Webhook-Secret`. |
| Admin login loops or "page expired" | `APP_URL` must be exactly the https address, then `php artisan optimize`. |
| Changed `.env` but nothing changed | `php artisan optimize` (settings are cached). |
| "Too many login attempts" when signing in | Each account (or unknown name) gets 10 tries in 5 minutes, so someone guessing can lock a known username for 5 minutes. |
| Locked out of your username | Wait 5 minutes (your username and email address share one allowance). |
| No alert emails | `php artisan leadsync:test-alert` shows which channel fails. Then `php artisan leadsync:check`: mail settings and `LEADSYNC_ALERT_EMAILS`. |
