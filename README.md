# Lead Sync

Lead Sync receives lead webhooks from landing pages.
If EngageFlow doesn't already have the person, the lead is sent to Pabbly.
EngageFlow's contact webhooks confirm each lead, and confirmed leads are deleted.
Unconfirmed leads are sent again, then marked Failed and reported to the team.
Clients, landing pages and leads are managed in an admin panel (`/admin`).

## Admin screens: failed leads and history

- **Send to Pabbly now** (on a failed lead, or select several leads): sends it straight away and shows what Pabbly answered. The lead then shows as Sent and waits for EngageFlow as usual. It is not available while the client is turned off or on hold. **Retry** still works as before.
- **Sync history** (in the Leads menu): everything that happened to leads (received, sent to Pabbly, send failed, synced, failed, retried, deleted), also after the lead is deleted. Lines are removed after 90 days (`LEADSYNC_KEEP_LEAD_HISTORY_DAYS`). It starts empty: nothing from before it was added is listed.

## Requirements

- PHP 8.4.1 or newer, and Composer
- MySQL on the server (SQLite is used locally and in tests)

## Tests

```bash
php artisan test
```

Tests use an in-memory SQLite database.

## More documents

- [DEPLOY.md](DEPLOY.md): putting it on the server and updating it
- [ENGAGEFLOW.md](ENGAGEFLOW.md): everything the EngageFlow team has to build (process, formats, tests, order of work)
- [BUGS.md](BUGS.md): bugs found and fixed
- [RISKS.md](RISKS.md): what could go wrong later
- [TEST_REPORT.md](TEST_REPORT.md): latest test report
