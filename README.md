# LifeX GF Relay (v2)

Collects **every** Gravity Forms entry from every client site, spam or not, into one Cloudflare D1 database. Claude reviews each entry once and stores a verdict. People act on the verdicts from the dashboard or the daily findings.

```
WP site (relay plugin) --signed POST--> Worker /v1/ingest  --> D1 (entries)
        |  status changes (spam, Not Spam, trash, delete) --> /v1/status
        |  daily sweep + heartbeat ------------------------> /v1/heartbeat
MCP server / dashboard / review job --Bearer REVIEW_TOKEN--> /v1/queue, /v1/entries, /v1/findings, ...
You, from a terminal ---------------Bearer ADMIN_TOKEN---> /v1/admin/sites/:site/key | revoke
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
npx wrangler d1 create lifex-spam-review --location enam    # skip if already created
# paste the database_id into wrangler.toml
npm run db:init                                             # creates the tables in the remote D1
openssl rand -hex 32 | npx wrangler secret put KEY_WRAP
openssl rand -hex 32 | npx wrangler secret put ADMIN_TOKEN
openssl rand -hex 32 | npx wrangler secret put REVIEW_TOKEN
npm run deploy
```

**Before you pipe each value into Wrangler, save it in the LifeX password manager.** If you lose `KEY_WRAP`, every site key becomes unreadable and every site needs a new one. Rotating `ADMIN_TOKEN` or `REVIEW_TOKEN` only means updating whatever uses them.

Check that it's up: `curl https://lifex-gf-relay.<account>.workers.dev/` returns `{"ok": true, ...}`.

## 2. Test it end to end

The smoke test makes a throwaway site, sends signed entries, records verdicts, reports a rescue, and revokes the site:

```bash
BASE=https://lifex-gf-relay.<account>.workers.dev ADMIN_TOKEN=... REVIEW_TOKEN=... npm test
```

It leaves two test rows under a `smoke-<timestamp>.test` site. They're deleted by the 45-day purge, or right away with:
```bash
npx wrangler d1 execute lifex-spam-review --remote --command "DELETE FROM entries WHERE site LIKE 'smoke-%.test'; DELETE FROM sites WHERE site LIKE 'smoke-%.test';"
```

## 3. Issue or revoke a site key

```bash
# Issue (or replace) a key. The key is shown once.
curl -s -X POST -H "Authorization: Bearer $ADMIN_TOKEN" \
  https://lifex-gf-relay.<account>.workers.dev/v1/admin/sites/lifexmarketing.com/key

# Shut a site off
curl -s -X POST -H "Authorization: Bearer $ADMIN_TOKEN" \
  https://lifex-gf-relay.<account>.workers.dev/v1/admin/sites/lifexmarketing.com/revoke
```

Issuing a key again for a revoked site turns it back on with a new key.

## 4. Review API

All review calls need `Authorization: Bearer <REVIEW_TOKEN>`.

| Call | Used by | Purpose |
|---|---|---|
| `GET /v1/queue?after=<id>&limit=50` | Review job | Entries with no verdict, oldest first. Page with `next_after`. |
| `PATCH /v1/entries/:id` | Review job | `{"verdict":"junk"\|"lead"\|"unsure","reason":"...","by":"rules:disposable-email"}`. Written once; returns 409 if already set unless `"override": true`. |
| `GET /v1/findings?hours=24` | MCP / LifeX users | Stored verdicts from the window: `to_rescue` (lead/unsure entries still in spam) and `slipped_through` (junk the filters let through), plus counts |
| `GET /v1/entries` | Dashboard | Filters: `site`, `verdict`, `gf_status`, `initial_status`, `ip`, `email_domain`, `rescued=1`, `since`, `until`, `q` (text search). `sort` = submitted_at, received_at, site, form_title, gf_status, verdict, verdict_at, ip, email_domain; `dir` = asc/desc; `limit` up to 200; `offset`. |
| `GET /v1/entries/:id` | Dashboard | One entry with fields, GF notes, and the wp-admin link |
| `GET /v1/sites` | Dashboard | Every site: key issued, revoked, last heartbeat, GF version, spam tools, 24h counts, `stale` |
| `GET /v1/summary` | Dashboard | Counts by verdict and by initial vs current status, and stale sites |

`q` text search scans every row, so pair it with a `site` or date filter.

## 5. Retention

A daily cron (07:17 UTC) deletes entries older than `RETENTION_DAYS` (45 by default), verdicts included.

## WordPress plugin

`wordpress/lifex-gf-spam-relay.php` is still the v1 draft (spam only, master-key secrets). It gets updated in the next step to send every entry, report status changes with the previous status, and use `LIFEX_RELAY_KEY`.
