# UI upgrade plan (reviewed)

Goal: make the admin panel look like its own product and make daily work faster.
Limit: the server has no Node, so nothing here needs a Vite build. Everything is PHP (Filament settings) plus small static files in `public/`.

Changes after review are already worked in. Dropped after review: status doughnut chart, full lead timeline, caching the failed badge, lead-field merged filter.

## Package A: shell, dashboard, setup screens

1. **Look and layout** (`AdminPanelProvider.php`)
   - Logo (SVG, light and dark) and a real favicon (the current one is empty).
   - Full colour set.
   - One small static stylesheet `public/css/admin.css`, loaded with a render hook and a version in the URL.
   - Collapsible sidebar, full width for tables, limited width for forms and detail pages.
   - "Unsaved changes" warning on forms. Global search debounce 500 ms.
2. **Dashboard** (`app/Filament/Widgets`)
   - Icons on every stat. "Waiting" and "Unusable" become clickable like "Failed".
   - Mini trend line on "Synced (7 days)" (from the synced tally, which is exact).
   - New chart, 14 days: form submissions (from webhook logs) vs confirmed (from the synced tally), grouped by UTC day, no auto-refresh, cached as plain arrays.
   - New table: latest 5 failed leads.
   - Order: stats → chart → clients → failed leads → system.
3. **Clients, landing pages, lead fields**
   - Active and Hold become badges with a confirm step. Separate actions ("Turn on" / "Turn off", "Hold" / "Release hold") that set a fixed value.
   - Turning off a landing page warns that new leads from it will be refused.
   - Filters: clients (active, on hold), landing pages (active, auto-created).
   - Empty states with heading, text and icon. "New landing page" button only on the main list.
   - Helper text on fields that lack it. Field mapping gets a real label.
   - Confirm before regenerating the EngageFlow secret on the edit page ("takes effect when you save").
   - Notice at the top of a client page when it is on hold or switched off.
   - Icons on main sections.
4. **Clean-up**
   - Delete the unused `welcome.blade.php`.
   - Static branded error pages (403, 404, 419, 429, 500, 503), inline CSS only.

## Package B: leads and logs

1. **Statuses**
   - `LeadStatus`: icon and one-line meaning per status (shown as tooltip).
   - New `WebhookSource` enum (label, colour, icon) for display only. The model keeps its plain strings.
2. **Leads**
   - Global search by name, email and phone; result shows client and status. No keys or secrets.
   - Tabs above the table: All / Waiting / Sent / Failed / Invalid (and Synced only when it has rows), counts from one grouped query. The status filter stays.
   - Email shown under the name; email column hidden by default.
   - "Received between" filter in the team's timezone, with a visible indicator. Filters remembered in the session.
   - Refresh every 30 seconds, paused while a pop-up is open.
   - Notice at the top of the lead page: status, what it means, what happens next.
3. **Webhook logs**
   - Source badge with icon. Search on error text and IP. "Received between" filter.
   - Refresh every 30 seconds.
   - Menu badge: logs from the last 24 hours that have an error or are stuck.
   - "Copy" button on body and headers.
4. **Dates**: full date in the column with "x ago" as tooltip, and the other way round where "x ago" is shown.

## Not in this plan

- Custom Tailwind theme (needs a build step).
- Changes to how leads are processed.

## Done when

- All existing tests pass unchanged; new tests cover each widget, the enum, tabs, filters and the confirm actions.
- Every admin page opens without errors, with and without data.
