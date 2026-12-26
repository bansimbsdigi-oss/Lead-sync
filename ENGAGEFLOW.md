# EngageFlow and Lead Sync: What EngageFlow Has to Build

This is the complete guide for your team: the process, what to build, the exact formats, how we test, and the order of work.

## Contents
- The full process
- Task 1: Form endpoint
- Task 2: Webhook to Lead Sync
- Task 3: Create-or-update contact API for Pabbly
- Task 4: Custom field
- Task 5: Settings screen
- What we give you
- What we need from you
- How we test together
- Order of work
- Checklist

## The full process
EngageFlow has two jobs so it works with our tool, Lead Sync:

1. **Take leads in:** directly from the landing page form, and from Pabbly.
2. **Tell Lead Sync** about each saved contact, by webhook.

Pabbly is only the safety net, for leads you have not confirmed in time.

```
                 Person submits the landing page form
                                  |
                 sent to both, at the same time
                 |                                |
                 v                                v
            EngageFlow  ------ webhook ------>  Lead Sync
            (saves the contact,                   |
             adds list and tag)                   |
                 ^                                |
                 |               webhook matched? |-- yes --> Confirmed. Done.
                 |                                |
                 |                                no, after 5 minutes
                 |                                v
                 +---------- upsert API ------- Pabbly
                             (with lead_ref)
```

| Who | Does what |
|---|---|
| Landing page (us) | Sends each sign-up to EngageFlow and to Lead Sync at the same time |
| EngageFlow (you) | Saves the contact, sets list and tag, sends a webhook to Lead Sync |
| Lead Sync (us) | Waits for your webhook, confirms the lead, or sends it to Pabbly |
| Pabbly (us) | Calls your create-or-update API with our lead number |

**Step by step**
1. A person submits a landing page form. The page sends it to your form endpoint and to Lead Sync at the same time.
2. EngageFlow creates or updates the contact, puts it in the right list with the right tag, and within seconds sends a webhook to Lead Sync: "I have this contact".
3. Lead Sync waits 5 minutes. It matches the webhook to the lead by email, or by phone when there is no email. Matched means confirmed, and nothing else happens.
4. No match within 5 minutes: Lead Sync sends the lead to Pabbly, and Pabbly calls your upsert API with our lead number in `lead_ref`.
5. EngageFlow saves it and sends the webhook again, now with `lead_ref`. Lead Sync confirms the lead.
6. Still nothing: Lead Sync sends it up to 3 times in all, at 5, 10 and 25 minutes after the sign-up. At about 55 minutes with no webhook, the lead is marked Failed and we get an alert. A late webhook still confirms it, as long as its `updated_at` is within the allowed time.
7. If 5 or more leads sent to Pabbly for a client go unconfirmed for 15 minutes and no webhook arrives at all, Lead Sync pauses sending for that client and alerts us.

## Task 1: Form endpoint (take the lead from the landing page)
Suggested request. The path is your choice; tell us what it is.

```
POST https://ENGAGEFLOW-DOMAIN/api/forms/{client-form-key}
```

Use one key per client account (or one per form). The call comes from the visitor's browser or from the form plugin's server, so:

- Accept both `application/json` and `application/x-www-form-urlencoded`. Allow cross-origin requests (CORS), and answer `OPTIONS`.
- Ask for no secret in the browser. The key in the URL identifies the account.
- Rate-limit per key (for example 120 a minute) and add basic spam protection.

| Field | Rule |
|---|---|
| `name`, or `first_name` + `last_name` | Optional. |
| `email` | Email or phone must be present. Trim it and make it lowercase. |
| `phone` | Email or phone must be present. Keep digits only. Drop a leading `00`, or a single leading `0` from an 11-digit number. Then a 10-digit number gets `91` in front (`9876543210` becomes `919876543210`), unless it was typed with another country's code (`+65 9123 4567` stays `6591234567`). |
| `page_url` | Optional. The landing page address. Use it to choose the list and tag. Ignore `http`/`https`, `www.`, a trailing slash, and everything after `?` or `#`. |
| `utm_source`, `utm_medium`, `utm_campaign`, `utm_term`, `utm_content` | Optional. |

Example form post:

```json
{ "name": "Riya Sharma", "email": "riya@example.com", "phone": "+91 98765 43210",
  "page_url": "https://example.com/demo-webinar?utm_source=fb",
  "utm_source": "fb", "utm_campaign": "dec-webinar" }
```

Answer: `200` `{"status":"ok"}`

**Rules**
- Save with the same contact rules as the upsert API (Task 3).
- Every form save sets the contact's updated time, even when nothing changed.
- Form contacts have no `lead_ref`. Leave it empty, and never invent one. Do not erase one the contact already has.
- If neither email nor phone is present, answer `422`. Otherwise answer within 2 to 3 seconds. Send the webhook after answering, within seconds.

**List and tag: the main difference from the Pabbly path.** EngageFlow must put a form lead in the right list and add the right tag **itself**. A lead confirmed this way never goes through Pabbly, so nobody else will do it. EngageFlow needs a setting that maps a page address (or form key) to a list, tag and campaign.

If the page is missing or not in the mapping, still save the contact, use a default list, show it to the admin, and send the webhook.

## Task 2: Webhook to Lead Sync (most important)
### Settings
Each client account needs three settings.

| Setting | Notes |
|---|---|
| **URL** | Do not add query parameters to it. |
| **Secret** | Sent in a header with every request, or used to sign it (see Request). |
| **On/off** | Switches sending for this client. |

### Request
```
POST https://LEADSYNC-DOMAIN/api/webhooks/engageflow/<40-character key>
Content-Type: application/json
X-Webhook-Secret: <secret>
```

Instead of `X-Webhook-Secret`, you may send `X-Engageflow-Signature: sha256=<hex HMAC-SHA256 of the exact body, using the secret>`.

### Events
| Case | `event` value |
|---|---|
| Contact created | `contact.created` |
| Contact updated, or saved again with no change | `contact.updated` |
| Contact deleted (optional; a deleted contact no longer confirms any sign-up) | `contact.deleted` |

Do not send other event types to this URL.

### Body
JSON, UTF-8.

```json
{
  "event": "contact.created",
  "data": {
    "id": "ef_98231",
    "name": "Riya Sharma",
    "email": "riya@example.com",
    "phone": "919876543210",
    "updated_at": "2026-12-24T10:15:30+05:30",
    "custom_fields": { "lead_ref": "1042" }
  }
}
```

| Field | Required | Rule |
|---|---|---|
| `event` | Yes | One of the values above. Must be in the body; a header is not read. |
| `data.id` | Yes | Your contact's permanent id. It never changes. |
| `data.email` | Email or phone | At least one of email or phone is needed. Send both when the contact has them. Email in any case. |
| `data.phone` | Email or phone | With country code, for example `919876543210`. Put `+` in front for non-Indian numbers. |
| `data.name` | No | Full name. |
| `data.updated_at` | Yes | When the contact was created or last saved. ISO 8601 with timezone, for example `2026-12-24T10:15:30+05:30`. A Unix timestamp in seconds is also accepted. A time without a timezone is read as UTC. A date without a time, milliseconds and other formats are not read. |
| `data.custom_fields.lead_ref` | If you have it | Empty or left out for contacts that only came through the form. Once Pabbly has set it, send the newest value we sent, unchanged, digits only, in every event. An old value can confirm the wrong lead or none. |

- `contact.updated` must contain the full contact (id, name, email, phone, lead_ref), not only the changed fields. We do not keep old values.
- Do not put fields named `type`, `action` or `event_type` inside `data`.
- A contact confirms a sign-up only if its `updated_at` is no more than 2 minutes before the sign-up. Until we have sent the lead to Pabbly, it must also be no later than 7 minutes after the sign-up. Once we have sent it, up to 24 hours after the sign-up or our latest send, whichever is later. If we had to send it late (more than 7 minutes after the sign-up), `updated_at` must be no more than 2 minutes before that send.
- If the contact's email differs from the sign-up's email, its `lead_ref` does not confirm that sign-up.
- If `updated_at` is missing or we cannot read it, we use the time we received the webhook.
- Keep your server clock correct (NTP). We compare your times with ours.

### Many contacts in one call
Send `data` as a list, with 100 or fewer contacts per call.

```json
{
  "event": "contact.created",
  "data": [
    { "id": "ef_1", "email": "riya@example.com", "updated_at": "2026-12-24T10:15:30+05:30", "custom_fields": { "lead_ref": "1042" } },
    { "id": "ef_2", "phone": "919876543211", "updated_at": "2026-12-24T10:15:30+05:30" }
  ]
}
```

### When to send (hard rules)
1. On **every create and every update** through the upsert API or a form. Other sources (imports, manual edits) are welcome but not required.
2. **Also when nothing changed** (or only `lead_ref` changed), for every form save and every upsert call: still send `contact.updated`. A returning contact needs a **new** webhook for each new sign-up, sent after that sign-up. A webhook sent for an earlier sign-up does not count. `updated_at` must be the time of this save, never the old one.
3. Send **after** the contact is saved, within a few seconds. For a form lead it must reach Lead Sync within 5 minutes of the sign-up, or the lead also goes to Pabbly (harmless but wasteful). After the first Pabbly send, Lead Sync waits 5 minutes before the next one. A late webhook still counts as long as its `updated_at` is within the allowed time, so always send it.
4. Never hold back a new event because an older one is being retried. A retry must send the contact's current data, not the old copy.

### Responses and retries
Use a 10 second timeout. `200` means received, not that the lead was matched. Sending the same event or contact twice is safe: we update it by `data.id`.

| Response | What to do |
|---|---|
| `200` `{"status":"received"}` | Done. |
| `401` wrong or missing secret | Do not retry. Show the error to the admin, and Resend once the secret is fixed. |
| `404` wrong URL or client key | Do not retry. Fix the URL. |
| `422` empty or unreadable body | Do not retry. Fix the body. |
| `429` too many requests (limit: 600 per minute per client) | Wait and retry. |
| `5xx` (our side failed) or timeout | Retry after 30 s, 2 min, 10 min, 30 min, 1 hour. Then mark as failed. |

### Delivery log
Log each delivery (time, event, contact id, HTTP status, response) and add **Resend** and **Send test** buttons. **Send test** must use a made-up id and email, the current time as `updated_at`, and no lead_ref. **Resend** must send the contact's current data, with its current `updated_at`.

### Example
```bash
curl -X POST "https://LEADSYNC-DOMAIN/api/webhooks/engageflow/YOUR_CLIENT_KEY" \
  -H "Content-Type: application/json" \
  -H "X-Webhook-Secret: YOUR_SECRET" \
  -d '{"event":"contact.created","data":{"id":"ef_98231","name":"Riya Sharma","email":"riya@example.com","phone":"919876543210","updated_at":"2026-12-24T10:15:30+05:30"}}'
```

This example has no `lead_ref`, which is normal for a contact that came through the form: we match it by email or phone. Use a made-up email and phone when testing.

## Task 3: Create-or-update contact API for Pabbly (the safety net)
This path is only used for leads that were not confirmed through the form within 5 minutes, and for landing pages that do not post to EngageFlow directly.

Suggested request. The path and the authentication are your choice; tell us what they are.

```
POST https://ENGAGEFLOW-DOMAIN/api/contacts/upsert
Authorization: Bearer <client API key>
```

Pabbly receives these fields from Lead Sync and can map any of them to your API:

| Field from Lead Sync | Notes |
|---|---|
| `lead_id` | Our lead number (digits). Pabbly puts it into your custom field `lead_ref`. |
| `name`, `email`, `phone` | Phone is digits with country code, for example `919876543210`. It is already cleaned: do not add `91` again. |
| `list`, `tag`, `campaign` | Where to put the contact. |
| `landing_page`, `landing_page_url`, `client`, `submitted_at` | Extra details about the sign-up. |
| `attempt` | Which send this is (normally 1 to 3). |
| `utm_source`, ... | Every other form field from the landing page is also sent, under its cleaned name. |

Your API must accept at least `name`, `email`, `phone`, `list`, `tag`, `campaign` and a custom field `lead_ref`. Any field other than `lead_ref` may be empty, but email or phone is always there. **An empty value must never erase existing data.** An update that changes nothing must still set a new `updated_at`.

**Contact rules (form endpoint and upsert API)**
- Find an existing contact in the same client account by email. If none, find by phone, but only if that contact has no email or the lead has no email. Same phone with a different email is a different person.
- Found: update it. Fill empty fields, add the list and tag (never remove existing ones), and when a `lead_ref` is sent, always replace the old value with it.
- Not found: create it. Never create duplicates, also when the form and Pabbly arrive at the same moment.
- The same lead can arrive several times (normally up to 3). This must be safe.

**Answers** (within 15 seconds). Never answer `200` if the contact was not saved.

| Code | When |
|---|---|
| `200` or `201`, with the contact id | The contact was saved. |
| `400` or `422` | Bad data. |
| `401` | Wrong key. |

## Task 4: Custom field
Add a contact custom field. The upsert API sets it, and every webhook returns it when the contact has one.

| Key | Label | Type |
|---|---|---|
| `lead_ref` | Lead Sync ID | text (digits only) |

## Task 5: Settings screen (per client account)
| Setting | Used for |
|---|---|
| Form key(s) and form endpoint URL | You give these to us for the landing pages |
| Page address to list, tag and campaign | Sorting form leads |
| API key | Pabbly calls the upsert API |
| Webhook URL, secret, on/off | Sending contacts to Lead Sync |
| Delivery log with Resend and Send test | Finding and fixing failed deliveries |

## What we give you (per client)
- One Lead Sync webhook URL and one secret
- The landing page addresses, with the list, tag and campaign each one needs
- The fields our forms send

## What we need from you
- Form endpoint URL(s) and key(s) for each client, and the upsert API URL, authentication method and exact field names
- A test account or sandbox, and one real sample of each webhook (created, updated) from it
- Written confirmation that a webhook is sent when a save or upsert changes nothing
- Your retry schedule and a contact person for incidents

## How we test together
1. We create a test client in Lead Sync, on hold, and give you its webhook URL and secret. You give us a test form key and API key.
2. You configure the webhook and press **Send test**. Expect `200`.
3. **Form path:** we take the client off hold and submit a test landing page form that posts to both EngageFlow and Lead Sync. Expect: the contact is created in EngageFlow with the right list and tag, the webhook arrives within seconds, the lead shows as confirmed, and nothing is sent to Pabbly.
4. **Safety-net path:** with a **new email**, we submit a form that posts **only** to Lead Sync. Expect: after 5 to 7 minutes Lead Sync sends it to Pabbly, your upsert API creates the contact with `lead_ref` set, your webhook arrives with that `lead_ref`, and the lead shows as confirmed.
5. **Returning person:** we wait 5 minutes and submit the form path again with the **same email**. Expect a new `contact.updated` webhook and a confirmation again. Then you call the upsert API twice with identical data. Expect a webhook each time. An update that changes nothing must still set a new `updated_at`.
6. **Wrong secret:** expect `401`, with the error visible in your delivery log. Fix the secret and **Resend**.
7. **Webhook off:** you switch the webhook off and we send one test lead. Use a form that posts only to Lead Sync. Expect three sends to Pabbly (at about 5, 10 and 25 minutes), Failed at about 55 minutes, and an alert up to 15 minutes later. Allow 75 minutes. This proves the alarm works. Switch the webhook back on.
8. **Old date:** we submit a form that posts only to Lead Sync. Within 5 minutes, you send a webhook for that email with an `updated_at` two days old. Expect `200`, but the lead is not confirmed by it.
9. Delete the test contacts, then go live with one client and watch for a day.

## Order of work
| Step | What | Who | Done when |
|---|---|---|---|
| 1 | Custom field `lead_ref` | EngageFlow | The field exists on contacts |
| 2 | Form endpoint with page to list and tag mapping | EngageFlow | A form post creates a contact in the right list with the right tag |
| 3 | Webhook settings and sending on every form save and upsert, including no-change ones | EngageFlow | Each save sends a webhook |
| 4 | Upsert API | EngageFlow | It creates and updates without duplicates |
| 5 | Retries, delivery log, test button | EngageFlow | A failed delivery is retried and visible |
| 6 | Landing pages post to both EngageFlow and Lead Sync | Us | One sign-up reaches both |
| 7 | Pabbly workflow, with lead_id mapped to lead_ref | Us | A test lead reaches the upsert API |
| 8 | Send us samples and a test account | EngageFlow | We have both |
| 9 | Joint test | Both | All test steps pass |
| 10 | Go live with one client and watch for a day | Both | Leads are confirmed with no failure alerts |
| 11 | Remaining clients | Both | All clients are live |

## Checklist
**Form endpoint**
- [ ] Accepts JSON and form-encoded posts, with CORS and `OPTIONS`, and no secret in the browser
- [ ] Rate limit per key and basic spam protection
- [ ] Email and phone are cleaned; `422` when both are missing
- [ ] Sets list, tag and campaign from the page address or form key, with a default list for unknown pages
- [ ] Answers `200` within 2 to 3 seconds, then sends the webhook

**Webhook**
- [ ] URL, secret and on/off are set per client, with no query parameters
- [ ] `X-Webhook-Secret` (or the signature header) is sent
- [ ] `event` and `data.id` are in the body of every webhook
- [ ] Webhook carries `updated_at` with timezone
- [ ] Email, phone and `lead_ref` (when set) are included, and updates carry the full contact
- [ ] Fires on every create and update through a form or the upsert API
- [ ] Also fires when a form save or an upsert changes nothing
- [ ] Sent after saving, within seconds; retries send current data
- [ ] Bulk calls have 100 contacts or fewer
- [ ] Retries on `429`, `5xx` and timeouts; no retry on `401`, `404` or `422`
- [ ] Delivery log with **Resend** and **Send test**

**Upsert API**
- [ ] API key per client
- [ ] Finds by email, then phone (never merging two different emails), then updates or creates, with no duplicates
- [ ] Adds the list and tag without removing existing ones; empty values erase nothing
- [ ] Answers within 15 seconds and never says `200` when nothing was saved
- [ ] The same lead arriving 3 times is safe

**Other**
- [ ] Custom field `lead_ref` exists and holds the newest value
- [ ] Settings screen per client account
- [ ] Test account, webhook samples and incident contact sent to us
