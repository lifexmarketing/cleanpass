# CleanPass (v2)

Collects **every** Gravity Forms entry from every client site, spam or not, into one Cloudflare D1 database. Claude reviews each entry once and stores a verdict. People act on the verdicts from the dashboard or the daily findings.

```
WP site (CleanPass plugin) --signed POST--> Worker /v1/ingest  --> D1 (entries)
        |  status changes (spam, Not Spam, trash, delete) --> /v1/status
        |  daily sweep + heartbeat ------------------------> /v1/heartbeat
MCP server / dashboard / review job --Bearer REVIEW_TOKEN--> /v1/queue, /v1/entries, /v1/findings, ...
You, from a terminal ---------------Bearer ADMIN_TOKEN---> /v1/admin/sites/:site/key | revoke | remove
```

## What changed from v1

| | v1 (draft) | v2 |
|---|---|---|
| What's stored | Spam entries only | Every entry; `initial_status` keeps what the filters decided |
| Site keys | Derived from one `MASTER_KEY` | Random key per site, stored encrypted in D1, issued and revoked one site at a time |
| Revoked site | Not possible without changing the master key | `403 site_revoked`, so the plugin knows to stop |
| Verdicts | `review_status`, could be overwritten | `verdict` (junk, lead, unsure) written once; a person can override |
| Last-24-hours view | none | `GET /v1/findings?hours=24` reads stored verdicts and never re-runs Claude |
| Dashboard support | none | `GET /v1/entries` sorts, filters, searches, and pages |

## 1. Deploy the Worker

Run from the `worker` folder on your own computer:

```bash
npm install
npx wrangler login                                          # LifeX Cloudflare account
npx wrangler d1 create cleanpass --location enam            # skip if already created
# paste the database_id into wrangler.toml
npm run db:init                                             # creates the tables in the remote D1
openssl rand -hex 32 | npx wrangler secret put KEY_WRAP
openssl rand -hex 32 | npx wrangler secret put ADMIN_TOKEN
openssl rand -hex 32 | npx wrangler secret put REVIEW_TOKEN
npx wrangler secret put ANTHROPIC_API_KEY   # paste a key from the Claude Console
npm run deploy
```

**Before you pipe each value into Wrangler, save it in the LifeX password manager.** If you lose `KEY_WRAP`, every site key becomes unreadable and every site needs a new one. Rotating `ADMIN_TOKEN` or `REVIEW_TOKEN` only means updating whatever uses them.

Check that it's up: `curl https://cleanpass.<account>.workers.dev/` returns `{"ok": true, ...}`.

## 2. Test it end to end

The smoke test makes a throwaway site, sends signed entries, records verdicts, reports a rescue, and removes the site:

```bash
BASE=https://cleanpass.<account>.workers.dev ADMIN_TOKEN=... REVIEW_TOKEN=... npm test
```

If it stops partway, it can leave test rows under a `smoke-<timestamp>.test` site. They're deleted by the 45-day purge, or right away with:
```bash
npx wrangler d1 execute cleanpass --remote --command "DELETE FROM entries WHERE site LIKE 'smoke-%.test'; DELETE FROM sites WHERE site LIKE 'smoke-%.test';"
```

For a database made before plugin 2.7.2, run `add-login-url.sql` once before deploying, the same way as `schema.sql`. For one made before site suggestions, run `add-dismissed.sql` too, and for one made before the Guidance page, `add-guidance.sql`.

## 3. Issue or revoke a site key

```bash
# Issue (or replace) a key. The key is shown once.
curl -s -X POST -H "Authorization: Bearer $ADMIN_TOKEN" \
  https://cleanpass.<account>.workers.dev/v1/admin/sites/lifexmarketing.com/key

# Shut a site off
curl -s -X POST -H "Authorization: Bearer $ADMIN_TOKEN" \
  https://cleanpass.<account>.workers.dev/v1/admin/sites/lifexmarketing.com/revoke

# Delete a site, its key and all its entries for good
curl -s -X POST -H "Authorization: Bearer $ADMIN_TOKEN" \
  https://cleanpass.<account>.workers.dev/v1/admin/sites/lifexmarketing.com/remove
```

Issuing a key again for a revoked site turns it back on with a new key.

## 4. Review API

All review calls need `Authorization: Bearer <REVIEW_TOKEN>`.

| Call | Used by | Purpose |
|---|---|---|
| `GET /v1/queue?after=<id>&limit=50` | Review job | Entries with no verdict, oldest first. Page with `next_after`. |
| `PATCH /v1/entries/:id` | Review job | `{"verdict":"junk"\|"lead"\|"unsure","reason":"...","by":"rules:disposable-email"}`. Written once; returns 409 if already set unless `"override": true`. |
| `GET /v1/findings?hours=24` | MCP / LifeX users | Stored verdicts from the window: `to_rescue` (lead/unsure entries still in spam) and `slipped_through` (junk the filters let through, still active), until a person decides, plus counts |
| `POST /v1/entries/:id/settle` | Dashboard | `{"status":"active"\|"spam","by":"..."}`: a person reviewed the entry and is leaving it there. Returns 409 if its status has changed. |
| `GET /v1/entries` | Dashboard | Filters: `needs` (`rescue`: possible leads in spam; `challenge`: possible junk let through), `site`, `verdict` (one, or several with commas), `gf_status`, `initial_status`, `ip`, `email_domain`, `rescued=1`, `since`, `until`, `q` (text search). `sort` = submitted_at, received_at, site, form_title, gf_status, verdict, verdict_at, ip, email_domain; `dir` = asc/desc; `limit` up to 200; `offset`. |
| `GET /v1/entries/:id` | Dashboard | One entry with fields, GF notes, and the wp-admin link |
| `GET /v1/sites` | Dashboard | Every site: key issued, revoked, last heartbeat, GF version, spam tools, 24h counts, `stale` |
| `GET /v1/summary` | Dashboard | Counts by verdict and by initial vs current status, and stale sites |

`q` text search scans every row, so pair it with a `site` or date filter.

## 5. Claude's review

`worker/src/review.js` runs every 5 minutes and reviews up to `REVIEW_BATCH` (10) waiting entries, oldest first. Each gets one verdict and a one-line reason, and is never reviewed again. Claude only writes the verdict: it can't change an entry on a site or email anyone.

- **When Claude disagrees with the filter**, the dashboard asks a person: either a possible lead is in spam, or an entry that got through looks like junk. They change it on the site or leave it as it is. Claude never challenges an entry a person rescued. Emails that already went out can't be taken back.
- **Sent to the Claude API:** the site, form, page, time, name, message and other answers, the filter's decision and notes, whether an ad brought them, and how often the same IP address appeared in the last 7 days. Contact details are described, not sent: the email's domain and whether it fits the name, the phone's area code and whether it looks valid, the address's town and state. Emails, phone numbers and IP addresses inside the message or notes are masked. A street address typed into a message is not caught. The rules are in `worker/src/trim.js`. Entries deleted on the site are skipped.
- **Model:** `REVIEW_MODEL` in `wrangler.toml`.
- **When it stops** (no key, no credit, an outage), entries keep waiting, the dashboard says why, and it picks up again by itself.
- **When Claude gives no usable answer** three times, the entry becomes `unsure`, so a person sees it.
- **Try the judgement** on a made-up entry with `POST /v1/review/test` and `{"entry":{"site":"...","form_title":"...","initial_status":"spam","fields":[{"label":"Message","type":"textarea","value":"..."}]}}`. Nothing is stored.
- **Test it** without a real key: see the top of `worker/scripts/review-test.mjs`.

An existing database needs these once each, before deploying:

```bash
npx wrangler d1 execute cleanpass --remote --command "ALTER TABLE entries ADD COLUMN review_attempts INTEGER NOT NULL DEFAULT 0"
# Before plugin 2.3's review decisions:
npx wrangler d1 execute cleanpass --remote --command "ALTER TABLE entries ADD COLUMN settled_status TEXT; ALTER TABLE entries ADD COLUMN settled_by TEXT; ALTER TABLE entries ADD COLUMN settled_at TEXT"
# Before plugin 2.4's trimming:
npx wrangler d1 execute cleanpass --remote --command "ALTER TABLE entries ADD COLUMN from_ad INTEGER NOT NULL DEFAULT 0"
npm run db:init   # adds the new review_state table; existing tables are left as they are
```

Then, after deploying, trim what older plugins already sent (once, can't be undone):

```bash
npx wrangler d1 execute cleanpass --remote --file trim-stored.sql
```

## 6. Retention

WordPress keeps every entry in full, so CleanPass keeps less: no hidden or tracking fields, uploads, signatures, browser details, page query strings or notes about sent emails. The Worker drops them even if an older plugin sends them.

When an entry is permanently deleted on the site, its contents, IP address and Claude's reason are erased here at once. The site, form, dates, statuses and verdict stay for counting. D1's own point-in-time backups (Time Travel) can still hold erased data until they expire.

The filters that caught an entry (`caught_by`, read from their notes) are also kept, so the panel's Insights page (`GET /v1/insights`, `worker/src/insights.js`) can compare filters after the notes are erased. The page also suggests one change per site when the entries clearly support it (`worker/src/advice.js`). A dismissed suggestion stays hidden until twice as many entries are behind it.

The panel's Guidance page (`/v1/guidance`) holds the team's own advice on what counts as spam. It is added to Claude's built-in instructions (`worker/src/review.js`) for every site, from the next review on.

A daily cron (07:17 UTC, `worker/src/cleanup.js`) does three things:

- **Settled entries** lose their contents and Claude's reason `SETTLED_DAYS` (7) after the last thing that happened to them. Settled means Claude has reviewed it and nobody is being asked about it: Claude and the site agree, or a person decided. The site, form, dates, statuses, verdict and WordPress link stay. An entry edited on the site after that is sent again, and erased again 7 days later.
- **IP addresses** are erased 7 days after an entry arrives, decided or not.
- **Everything** older than `RETENTION_DAYS` (45) is deleted, verdicts included. Entries still waiting for a review or a decision keep their contents until then.

## WordPress plugin

`wordpress/cleanpass/cleanpass.php` (v2.8.0) is a regular plugin, not an mu-plugin. Download `cleanpass.zip` from the [latest release](https://github.com/lifexmarketing/cleanpass/releases/latest), upload it under Plugins → Add New → Upload, and activate it. Then open **Forms → CleanPass**, paste the site's key from step 3 (or from the LifeX MCP panel: CleanPass → Sites), and click **Save settings**. Saving tests the key with a heartbeat and says whether the Worker accepted it.

Every setting lives on that page; there is nothing to add to `wp-config.php`:

- **CleanPass key:** write-only. The page never shows it again; paste a new key to replace it, or remove it. Deleting the plugin deletes the key.
- **Rescue emails:** send the form's notification emails when an entry the filter caught is marked Not Spam (on by default).
- **Environments:** also send when `WP_ENVIRONMENT_TYPE` is not `production` (off by default).

Behind Cloudflare, the plugin records the visitor's address from Cloudflare's `CF-Connecting-IP` header, but only when the connection comes from Cloudflare, since anyone can send that header. The Worker drops Cloudflare's own addresses from sites that haven't updated, so visitors sharing one don't look like a single sender. Tests: `php wordpress/ip-test.php` and `node worker/scripts/ip-test.mjs`.

The Worker address is built in. Saving a key also records the site's address (without `www.`), which is the name the site reports as. If the site's address later changes, as on a staging copy made from the live database, sending pauses and the Plugins screen says why. A live site that moved needs a key issued for its new name.

For many sites, `wp cleanpass set-key < key.txt` saves a key from the command line; it reads STDIN so the key stays out of shell history.

What it does:

| Event | Hook | Sent |
|---|---|---|
| New submission, spam or not | `gform_after_submission` | Whole entry to `/v1/ingest` |
| Added or edited by code | `gform_post_add_entry`, `gform_post_update_entry` | Whole entry |
| Edited on the entry page | `gform_after_update_entry` | Whole entry |
| Spam, Not Spam, trash, restore | `gform_update_status` | `/v1/status` with the previous status; an entry the Worker hasn't seen is sent in full first |
| Deleted permanently | `gform_delete_entry` | `/v1/status` with `deleted` |
| Key accepted, then daily | WP-cron | Sends or resends what the Worker hasn't acknowledged in the last 14 days, then a heartbeat, which includes the login page's address if a security plugin moved it |

- Sends happen on `shutdown`, after the visitor's page is flushed (on PHP-FPM), with a 5-second timeout. Every handler catches its own errors.
- Password, credit card, captcha, honeypot, layout, hidden, file upload and signature fields are never sent, nor are ad click IDs, browser details, page query strings or notes about sent emails.
- It only sends when `WP_ENVIRONMENT_TYPE` is `production` (or unset), so staging copies stay quiet.
- On `403 site_revoked` it stops sending, logs it, and shows an admin notice until a different key is set. Repeated `401`s show a warning notice.
- Not Spam sends the form's submission notifications once, with an entry note, even before a key is saved. It sends nothing if they already went out at submission: the plugin records whether the filter caught each new entry (`cleanpass_first_status`), and for older entries looks for Gravity Forms' own email notes.

### Updates

From 2.7.0, sites find new releases by themselves, about twice a day, and offer them on the normal Plugins and Updates screens. **Nothing installs until someone clicks Update** (or runs `wp plugin update cleanpass`): CleanPass turns WordPress's automatic installs off for itself. A web host or site management tool that runs its own plugin updates can still install it, so exclude CleanPass there.

- **Forms → CleanPass** shows the installed and latest versions, the last check and any error, with a **Check now** button. The LifeX panel's Sites page shows every site's version and marks the ones behind.
- The check reads `update.json` from the latest release. It works without a key and sends nothing about the site or its entries. It accepts only this repo's own zip for that version; if GitHub is down or the file is wrong, nothing is offered.
- Updates need the plugin at `cleanpass/cleanpass.php`. Anywhere else, the settings page explains how to move it.
- Versions before 2.7.0 can't update themselves, so each site needs 2.7.0 uploaded by hand once.

**To publish a release:**

1. Change the version in the plugin header and `CLEANPASS_VERSION`, and add a section for it to `CHANGELOG.md`.
2. Push to `main`. Ordinary commits never reach client sites.
3. Push a tag: `git tag v2.7.1`, then `git push origin v2.7.1`.

`.github/workflows/release.yml` then checks that the commit is on `main`, that the tag and both versions match, and that the PHP parses. Any problem stops the release. To try the build locally: `php tools/release.php v2.7.1 <folder>`.

Anyone who can push a `v*` tag or edit a release can run code on every client site that updates. Keep two-factor sign-in on for the GitHub account, and limit who can push `v*` tags (Settings → Rules → Rulesets).

### Rescue: two steps, one click

A rescue is two things: marking the entry **Not Spam** on the site, and sending the form's **notification emails** the client missed. The plugin bundles them:

- **Gravity Forms' own Not Spam** (single or bulk) does both: the status change triggers the notifications.
- **Breakwater** sends the notifications itself for entries it caught. CleanPass leaves them to it, records that they went out, and sends them only if Breakwater didn't.
- **Rescue page** `wp-admin/admin.php?page=cleanpass-rescue&entry=<id>`: shows the entry, both steps, and which emails will go to whom, with one button for whatever is left. It also restores from Trash. It needs the `gravityforms_edit_entries` capability.
- **Entry box:** each Gravity Forms entry screen gets a "CleanPass" box showing both steps, with a rescue button while the entry is in Spam or Trash.
- **Mark as spam:** on an active entry, the same page and box can mark it as spam, for junk the filter let through.
- **Resend any time:** the rescue page and the entry box have a button to send the notification emails again, for any entry in any status. It asks first, lists who gets them, and changes nothing else.
- **Dashboard:** the plugin reports when it sent the emails (`notified_at`), so the dashboard shows both steps per entry, links to the rescue page ("rescue on site"), and can filter for "rescued, emails not sent".


WP-CLI: `wp cleanpass status` (config and a test heartbeat), `wp cleanpass sweep`, `wp cleanpass send <entry_id>`.

`initial_status` is what the filter decided at submission. The plugin records it for each new entry. For entries submitted before CleanPass 2.2, it's `active` if Gravity Forms logged a notification email within 10 minutes of submission; with no such note, the status when the entry was first sent is used, which can be wrong if someone had already changed it.
