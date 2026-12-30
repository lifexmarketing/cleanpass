/**
 * CleanPass: Cloudflare Worker + D1  (v2)
 *
 * Every Gravity Forms entry from every client site, spam or not, lands in one D1 table.
 * Claude's verdict on each entry is written once by the review job (review.js, every few minutes)
 * and only read after that.
 *
 * Signed endpoints (called by the CleanPass WordPress plugin; HMAC with the site's own key):
 *   POST /v1/ingest      store or refresh one entry (any status)
 *   POST /v1/status      an entry changed status on the site (spam, Not Spam, trash, restore, delete)
 *   POST /v1/heartbeat   daily health report from a site
 *
 * Admin endpoints (Bearer ADMIN_TOKEN; run by a person from a terminal):
 *   POST /v1/admin/sites/:site/key      issue a new key for a site (returned once; replaces any old key)
 *   POST /v1/admin/sites/:site/revoke   shut a site off; its requests get 403 site_revoked
 *   POST /v1/admin/sites/:site/remove   delete a site, its key and all its entries for good
 *
 * Review endpoints (Bearer REVIEW_TOKEN; used by the MCP server, the dashboard and the review job):
 *   GET   /v1/queue              entries with no verdict yet, oldest first (for the review job)
 *   GET   /v1/entries            browse/sort/filter all entries (for the dashboard)
 *   GET   /v1/entries/:id        one entry
 *   PATCH /v1/entries/:id        record a verdict (once; a second write needs "override": true)
 *   POST  /v1/entries/:id/settle  a person agrees with where the entry is, whatever Claude said
 *   GET   /v1/findings?hours=24  stored verdicts from the last N hours that need a person's attention
 *   GET   /v1/sites              every site, with key/revoked/stale flags
 *   GET   /v1/summary            counts for a quick glance, and whether the review is running
 *   GET   /v1/insights           how well each spam filter tells leads from junk, and changes worth making on a site
 *   POST  /v1/insights/dismiss   hide one suggestion ({key, by}); /v1/insights/restore brings them all back
 *   GET   /v1/guidance           the team's guidance for Claude, and Claude's built-in instructions
 *   POST  /v1/guidance           replace it ({text, by, was}); was is the time of the version being edited
 *   POST  /v1/review/test        what Claude would say about a made-up entry, optionally with other guidance; nothing is stored
 *
 * Secrets:  KEY_WRAP (encrypts site keys at rest), ADMIN_TOKEN, REVIEW_TOKEN, ANTHROPIC_API_KEY
 * Vars:     RETENTION_DAYS (default 45), HEARTBEAT_STALE_HOURS (default 48)
 */

import { runReview, judge, configured, errorCode, getGuidance, instructions, UnusableAnswer } from './review.js';
import { cleanUp, NEEDS, ERASE } from './cleanup.js';
import { visitorIp } from './ip.js';
import { caughtBy, dismiss, insights } from './insights.js';
import { keepField, keepNote, pageOnly, fromAd } from './trim.js';

const MAX_BODY_BYTES = 256 * 1024;
const MAX_CLOCK_SKEW_SECONDS = 300;
const MAX_FIELD_VALUE = 4000;
const MAX_FIELDS = 100;
const MAX_NOTES = 30;
const GF_STATUSES = ['active', 'spam', 'trash', 'deleted'];
const VERDICTS = ['pending', 'junk', 'lead', 'unsure'];
const SORTABLE = ['submitted_at', 'received_at', 'updated_at', 'site', 'form_title', 'gf_status', 'verdict', 'verdict_at', 'ip', 'email_domain'];

// The site's plugin version tells the dashboard which actions its pages offer, and login_url how to reach them signed out.
const ENTRY = `SELECT entries.*, (SELECT plugin_version FROM sites WHERE sites.site = entries.site) AS plugin_version,
  (SELECT login_url FROM sites WHERE sites.site = entries.site) AS login_url FROM entries`;

const enc = new TextEncoder();
const dec = new TextDecoder();

export default {
  async fetch(request, env, ctx) {
    try {
      return await route(request, env);
    } catch (err) {
      if (err instanceof HttpError) return json({ error: err.message }, err.status);
      console.error('Unhandled error', err && err.stack ? err.stack : err);
      return json({ error: 'internal_error' }, 500);
    }
  },

  async scheduled(event, env, ctx) {
    // Must match the cleanup line in wrangler.toml; every other timer runs the review.
    ctx.waitUntil(event.cron === '17 7 * * *' ? cleanUp(env) : runReview(env, hydrate));
  },
};

/* ------------------------------------------------------------------ routing */

async function route(request, env) {
  const url = new URL(request.url);
  const path = url.pathname.replace(/\/+$/, '') || '/';
  const method = request.method;

  if (path === '/' && method === 'GET') return json({ ok: true, service: 'cleanpass', version: 2 });

  // Signed, site-originated calls
  if (method === 'POST' && path === '/v1/ingest') return handleIngest(await verifySigned(request, env), env);
  if (method === 'POST' && path === '/v1/status') return handleStatus(await verifySigned(request, env), env);
  if (method === 'POST' && path === '/v1/heartbeat') return handleHeartbeat(await verifySigned(request, env), env);

  // Admin
  const admin = path.match(/^\/v1\/admin\/sites\/([^/]+)\/(key|revoke|remove)$/);
  if (admin && method === 'POST') {
    requireToken(request, env.ADMIN_TOKEN, 'admin_token_not_configured');
    const site = normalizeSite(decodeURIComponent(admin[1]));
    if (!site) throw new HttpError(400, 'bad_site');
    return { key: issueKey, revoke: revokeSite, remove: removeSite }[admin[2]](site, env);
  }

  // Review API
  if (path.startsWith('/v1/')) {
    requireToken(request, env.REVIEW_TOKEN, 'review_token_not_configured');
    if (method === 'GET' && path === '/v1/queue') return queue(url, env);
    if (method === 'GET' && path === '/v1/entries') return listEntries(url, env);
    if (method === 'GET' && path === '/v1/findings') return findings(url, env);
    if (method === 'GET' && path === '/v1/sites') return listSites(env);
    if (method === 'GET' && path === '/v1/summary') return summary(env);
    if (method === 'GET' && path === '/v1/insights') return json(await insights(env));
    if (method === 'POST' && path === '/v1/insights/dismiss') {
      const body = await request.json().catch(() => null);
      if (!(await dismiss(env, String(body?.key || ''), clip(String(body?.by || 'unknown'), 100)))) throw new HttpError(404, 'not_found');
      return json({ ok: true });
    }
    if (method === 'POST' && path === '/v1/insights/restore') {
      await env.DB.prepare('DELETE FROM dismissed').run();
      return json({ ok: true });
    }
    if (method === 'GET' && path === '/v1/guidance') return json({ ...(await getGuidance(env)), built_in: instructions('') });
    if (method === 'POST' && path === '/v1/guidance') return setGuidance(request, env);
    if (method === 'POST' && path === '/v1/review/test') return testReview(request, env);
    const m = path.match(/^\/v1\/entries\/(\d+)$/);
    if (m && method === 'GET') return getEntry(Number(m[1]), env);
    if (m && method === 'PATCH') return patchEntry(Number(m[1]), request, env);
    const settle = path.match(/^\/v1\/entries\/(\d+)\/settle$/);
    if (settle && method === 'POST') return settleEntry(Number(settle[1]), request, env);
  }

  throw new HttpError(404, 'not_found');
}

/* ------------------------------------------------------------- signed calls */

async function verifySigned(request, env) {
  if (!env.KEY_WRAP) throw new HttpError(500, 'key_wrap_not_configured');

  const site = normalizeSite(request.headers.get('X-CleanPass-Site') || '');
  const ts = request.headers.get('X-CleanPass-Timestamp') || '';
  const sig = (request.headers.get('X-CleanPass-Signature') || '').toLowerCase();
  if (!site || !/^\d{9,11}$/.test(ts) || !/^[0-9a-f]{64}$/.test(sig)) {
    throw new HttpError(401, 'missing_or_malformed_signature');
  }
  if (Math.abs(Date.now() / 1000 - Number(ts)) > MAX_CLOCK_SKEW_SECONDS) {
    throw new HttpError(401, 'timestamp_out_of_range');
  }

  const declaredLength = Number(request.headers.get('Content-Length') || 0);
  if (declaredLength > MAX_BODY_BYTES) throw new HttpError(413, 'payload_too_large');
  const raw = await request.text();
  if (enc.encode(raw).byteLength > MAX_BODY_BYTES) throw new HttpError(413, 'payload_too_large');

  const row = await env.DB.prepare('SELECT key_enc, revoked_at FROM sites WHERE site = ?1').bind(site).first();
  // 403 tells the plugin to stop retrying; 401 means "something is wrong with this request".
  if (row && row.revoked_at) throw new HttpError(403, 'site_revoked');
  if (!row || !row.key_enc) throw new HttpError(401, 'unknown_site');

  const siteKey = await unwrapKey(env.KEY_WRAP, row.key_enc);
  const expected = await hmacHex(siteKey, `${ts}.${raw}`);
  if (!safeEqual(expected, sig)) throw new HttpError(401, 'bad_signature');

  let body;
  try {
    body = JSON.parse(raw);
  } catch {
    throw new HttpError(400, 'invalid_json');
  }
  if (!body || typeof body !== 'object') throw new HttpError(400, 'invalid_body');
  if (normalizeSite(body.site || '') !== site) throw new HttpError(400, 'site_mismatch');

  return { site, body };
}

async function handleIngest({ site, body }, env) {
  const e = body.entry;
  if (!e || typeof e !== 'object') throw new HttpError(400, 'missing_entry');
  const entryId = toPosInt(e.entry_id);
  const formId = toPosInt(e.form_id);
  if (!entryId || !formId) throw new HttpError(400, 'missing_entry_or_form_id');

  const status = GF_STATUSES.includes(e.status) ? e.status : 'active';
  // What the filter decided, when the site knows it. Otherwise the current status is the best guess.
  const known = e.initial_status === 'spam' || e.initial_status === 'active';
  const initial = known ? e.initial_status : status === 'spam' ? 'spam' : 'active';

  const sent = Array.isArray(e.fields)
    ? e.fields.slice(0, MAX_FIELDS).map((f) => ({
        label: clip(String(f && f.label != null ? f.label : ''), 200),
        type: clip(String((f && f.type) || ''), 40),
        value: clip(String(f && f.value != null ? f.value : ''), MAX_FIELD_VALUE),
        ...(f && f.place && typeof f.place === 'object' ? { place: {
          street: !!f.place.street,
          town: clip(str(f.place.town), 100),
          state: clip(str(f.place.state), 100),
          country: clip(str(f.place.country), 100),
        } } : {}),
      }))
    : [];
  // Older plugins send more than CleanPass keeps.
  const fields = sent.filter(keepField);
  const notes = Array.isArray(e.notes)
    ? e.notes.slice(0, MAX_NOTES).map((n) => ({
        by: clip(String((n && n.by) || ''), 100),
        type: clip(String((n && n.type) || ''), 50),
        date: clip(String((n && n.date) || ''), 40),
        text: clip(String((n && n.text) || ''), 1000),
      })).filter(keepNote)
    : [];
  const tools = Array.isArray(e.spam_tools) ? e.spam_tools.slice(0, 10).map((t) => clip(String(t), 50)) : [];

  const now = new Date().toISOString();
  // A guessed initial_status is set on first insert only, so a later rescue never rewrites what the filter
  // decided. One the site states outright replaces an earlier guess.
  // Re-sends refresh the data but never touch a verdict, and one that arrives late can't refill a deleted entry.
  await env.DB.prepare(
    `INSERT INTO entries
       (site, entry_id, form_id, form_title, submitted_at, received_at, updated_at, source_url, ip, from_ad,
        email_domain, fields_json, notes_json, spam_tools, admin_url, initial_status, gf_status, notified_at, caught_by)
     VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?6, ?7, ?8, ?9, ?10, ?11, ?12, ?13, ?14, ?15, ?16, ?17, ?19)
     ON CONFLICT (site, entry_id) DO UPDATE SET
       form_id      = excluded.form_id,
       form_title   = excluded.form_title,
       updated_at   = excluded.updated_at,
       source_url   = excluded.source_url,
       from_ad      = excluded.from_ad,
       email_domain = excluded.email_domain,
       fields_json  = excluded.fields_json,
       notes_json   = excluded.notes_json,
       admin_url    = excluded.admin_url,
       initial_status = CASE WHEN ?18 = 1 THEN excluded.initial_status ELSE entries.initial_status END,
       gf_status    = excluded.gf_status,
       notified_at  = COALESCE(excluded.notified_at, entries.notified_at),
       caught_by    = COALESCE(excluded.caught_by, entries.caught_by)
     WHERE entries.gf_status != 'deleted'`
  )
    .bind(
      site,
      entryId,
      formId,
      clip(str(e.form_title), 300),
      clip(str(e.submitted_at), 40),
      now,
      clip(pageOnly(str(e.source_url)), 2000),
      visitorIp(e.ip),
      fromAd(e, sent) ? 1 : 0,
      emailDomain(fields),
      JSON.stringify(fields),
      JSON.stringify(notes),
      JSON.stringify(tools),
      clip(str(e.admin_url), 1000),
      initial,
      status,
      isoOrNull(e.notified_at),
      known ? 1 : 0,
      caughtBy(notes),
    )
    .run();

  await touchSite(env, site, now);
  return json({ ok: true, site, entry_id: entryId });
}

async function handleStatus({ site, body }, env) {
  const entryId = toPosInt(body.entry_id);
  const status = String(body.status || '');
  const previous = String(body.previous_status || '');
  if (!entryId || !GF_STATUSES.includes(status)) throw new HttpError(400, 'bad_status_update');

  const now = new Date().toISOString();
  const rescued = previous === 'spam' && status === 'active';
  const res = await env.DB.prepare(
    `UPDATE entries SET gf_status = ?3, updated_at = ?4,
            rescued_at = CASE WHEN ?5 = 1 THEN ?4 ELSE rescued_at END,
            notified_at = COALESCE(?6, notified_at)
     WHERE site = ?1 AND entry_id = ?2 AND (gf_status != 'deleted' OR ?3 = 'deleted')`
  )
    .bind(site, entryId, status, now, rescued ? 1 : 0, isoOrNull(body.notified_at))
    .run();

  // The site no longer has it, so its contents go too. What's left is only good for counting.
  if (status === 'deleted') {
    await env.DB.prepare(
      `UPDATE entries SET ${ERASE}
       WHERE site = ?1 AND entry_id = ?2`
    ).bind(site, entryId).run();
  }

  await touchSite(env, site, now);
  const changed = res.meta ? res.meta.changes : 0;
  // The plugin answers unknown_entry by sending the whole entry through /v1/ingest.
  if (!changed) throw new HttpError(404, 'unknown_entry');
  return json({ ok: true, rescued });
}

async function handleHeartbeat({ site, body }, env) {
  const now = new Date().toISOString();
  await env.DB.prepare(
    `UPDATE sites SET last_seen_at = ?2, last_heartbeat_at = ?2, plugin_version = ?3, gf_version = ?4,
            spam_tools = ?5, entries_last_24h = ?6, spam_last_24h = ?7, unsent = ?8, login_url = ?9,
            first_seen_at = COALESCE(first_seen_at, ?2)
     WHERE site = ?1`
  )
    .bind(
      site,
      now,
      clip(str(body.plugin_version), 20),
      clip(str(body.gf_version), 20),
      JSON.stringify(Array.isArray(body.spam_tools) ? body.spam_tools.slice(0, 10).map((t) => clip(String(t), 50)) : []),
      toNonNegInt(body.entries_last_24h),
      toNonNegInt(body.spam_last_24h),
      toNonNegInt(body.unsent),
      ownUrl(str(body.login_url), site),
    )
    .run();
  return json({ ok: true });
}

async function touchSite(env, site, now) {
  await env.DB.prepare('UPDATE sites SET last_seen_at = ?2, first_seen_at = COALESCE(first_seen_at, ?2) WHERE site = ?1')
    .bind(site, now)
    .run();
}

/* -------------------------------------------------------------------- admin */

async function issueKey(site, env) {
  if (!env.KEY_WRAP) throw new HttpError(500, 'key_wrap_not_configured');
  const raw = crypto.getRandomValues(new Uint8Array(32));
  const key = [...raw].map((b) => b.toString(16).padStart(2, '0')).join('');
  const now = new Date().toISOString();
  await env.DB.prepare(
    `INSERT INTO sites (site, key_enc, key_created_at, revoked_at) VALUES (?1, ?2, ?3, NULL)
     ON CONFLICT (site) DO UPDATE SET key_enc = ?2, key_created_at = ?3, revoked_at = NULL`
  )
    .bind(site, await wrapKey(env.KEY_WRAP, key), now)
    .run();
  // Shown once. Only the encrypted copy is kept.
  return json({
    ok: true,
    site,
    key,
    note: 'Paste this into Forms > CleanPass on the site now. It is not shown again; issuing another key replaces it.',
  });
}

async function revokeSite(site, env) {
  const now = new Date().toISOString();
  const res = await env.DB.prepare('UPDATE sites SET revoked_at = ?2, key_enc = NULL WHERE site = ?1').bind(site, now).run();
  if (!res.meta || !res.meta.changes) throw new HttpError(404, 'unknown_site');
  return json({ ok: true, site, revoked_at: now });
}

// Deletes everything held about a site. The key goes in the same transaction, so nothing more is accepted from it.
async function removeSite(site, env) {
  const [entries, sites] = await env.DB.batch([
    env.DB.prepare('DELETE FROM entries WHERE site = ?1').bind(site),
    env.DB.prepare('DELETE FROM sites WHERE site = ?1').bind(site),
    env.DB.prepare('DELETE FROM dismissed WHERE site = ?1').bind(site),
  ]);
  if (!entries.meta.changes && !sites.meta.changes) throw new HttpError(404, 'unknown_site');
  return json({ ok: true, site });
}

/* --------------------------------------------------------------- review API */

function requireToken(request, expected, missingMsg) {
  if (!expected) throw new HttpError(500, missingMsg);
  const auth = request.headers.get('Authorization') || '';
  const token = auth.startsWith('Bearer ') ? auth.slice(7).trim() : '';
  if (!token || !safeEqual(token, expected)) throw new HttpError(401, 'unauthorized');
}

/** Entries waiting for a verdict, oldest first. The review job pages through with ?after=<id>. */
async function queue(url, env) {
  const q = url.searchParams;
  const after = toPosInt(q.get('after')) || 0;
  const limit = Math.min(Math.max(toPosInt(q.get('limit')) || 50, 1), 200);
  const { results } = await env.DB.prepare(
    `SELECT * FROM entries WHERE verdict = 'pending' AND id > ?1 ORDER BY id ASC LIMIT ?2`
  )
    .bind(after, limit)
    .all();
  const page = results.map(hydrate);
  return json({ entries: page, count: page.length, next_after: page.length === limit ? page[page.length - 1].id : null });
}

/** Dashboard listing: filter, sort and page through every entry. */
async function listEntries(url, env) {
  const q = url.searchParams;
  const where = [];
  const binds = [];
  const add = (sql, v) => where.push(sql.replace('?', `?${binds.push(v)}`));

  if (q.get('verdict')) {
    // One verdict, or several separated by commas: lead,unsure
    const wanted = [...new Set(q.get('verdict').split(','))];
    if (!wanted.every((v) => VERDICTS.includes(v))) throw new HttpError(400, 'bad_verdict');
    where.push(`verdict IN (${wanted.map((v) => `?${binds.push(v)}`).join(', ')})`);
    // Entries deleted on the site are never reviewed, so they aren't waiting for a verdict.
    if (q.get('verdict') === 'pending' && !q.get('gf_status')) where.push("gf_status != 'deleted'");
  }
  if (q.get('needs')) {
    if (!Object.hasOwn(NEEDS, q.get('needs'))) throw new HttpError(400, 'bad_needs');
    where.push(NEEDS[q.get('needs')]);
  }
  if (q.get('gf_status')) {
    if (!GF_STATUSES.includes(q.get('gf_status'))) throw new HttpError(400, 'bad_gf_status');
    add('gf_status = ?', q.get('gf_status'));
  }
  if (q.get('initial_status')) add('initial_status = ?', q.get('initial_status'));
  if (q.get('site')) add('site = ?', normalizeSite(q.get('site')));
  if (q.get('ip')) add('ip = ?', q.get('ip'));
  if (q.get('email_domain')) add('email_domain = ?', q.get('email_domain').toLowerCase());
  if (q.get('rescued') === '1') where.push('rescued_at IS NOT NULL');
  // notified=0 with rescued=1 finds rescues whose notification emails were never sent
  if (q.get('notified') === '1') where.push('notified_at IS NOT NULL');
  if (q.get('notified') === '0') where.push('notified_at IS NULL');
  if (q.get('since')) add('submitted_at >= ?', String(q.get('since')));
  if (q.get('until')) add('submitted_at < ?', String(q.get('until')));
  if (q.get('q')) add('fields_json LIKE ?', `%${String(q.get('q')).slice(0, 100)}%`); // full scan: keep other filters on

  const sort = SORTABLE.includes(q.get('sort')) ? q.get('sort') : 'submitted_at';
  const dir = q.get('dir') === 'asc' ? 'ASC' : 'DESC';
  const limit = Math.min(Math.max(toPosInt(q.get('limit')) || 50, 1), 200);
  const offset = Math.min(toNonNegInt(q.get('offset')) || 0, 100000);
  const whereSql = where.length ? 'WHERE ' + where.join(' AND ') : '';

  const [rows, total] = await env.DB.batch([
    env.DB.prepare(`${ENTRY} ${whereSql} ORDER BY ${sort} ${dir}, id ${dir} LIMIT ${limit} OFFSET ${offset}`).bind(...binds),
    env.DB.prepare(`SELECT COUNT(*) AS n FROM entries ${whereSql}`).bind(...binds),
  ]);
  return json({ entries: rows.results.map(hydrate), total: total.results[0].n, limit, offset, sort, dir: dir.toLowerCase() });
}

async function getEntry(id, env) {
  const row = await env.DB.prepare(`${ENTRY} WHERE id = ?1`).bind(id).first();
  if (!row) throw new HttpError(404, 'not_found');
  return json(hydrate(row));
}

/** Record a verdict. Written once; a person can correct it later with "override": true. */
async function patchEntry(id, request, env) {
  let body;
  try {
    body = await request.json();
  } catch {
    throw new HttpError(400, 'invalid_json');
  }
  const verdict = body && body.verdict;
  if (!VERDICTS.includes(verdict) || verdict === 'pending') throw new HttpError(400, 'verdict must be junk, lead or unsure');
  const reason = body.reason == null ? null : clip(String(body.reason), 2000);
  const by = clip(String(body.by || 'unknown'), 100);
  const override = body.override === true;

  const res = await env.DB.prepare(
    `UPDATE entries SET verdict = ?2, verdict_reason = ?3, verdict_by = ?4, verdict_at = ?5
     WHERE id = ?1 ${override ? '' : "AND verdict = 'pending'"}`
  )
    .bind(id, verdict, reason, by, new Date().toISOString())
    .run();
  if (!res.meta || res.meta.changes === 0) {
    const exists = await env.DB.prepare('SELECT verdict FROM entries WHERE id = ?1').bind(id).first();
    if (!exists) throw new HttpError(404, 'not_found');
    throw new HttpError(409, 'verdict_already_recorded');
  }
  return getEntry(id, env);
}

/**
 * A person reviewed the entry and is leaving it where it is. Body: { status, by }, where status is what they
 * saw, so a decision is never recorded against an entry that has moved since.
 */
async function settleEntry(id, request, env) {
  let body;
  try {
    body = await request.json();
  } catch {
    throw new HttpError(400, 'invalid_json');
  }
  const status = body && body.status;
  if (status !== 'active' && status !== 'spam') throw new HttpError(400, 'status must be active or spam');
  const res = await env.DB.prepare(
    'UPDATE entries SET settled_status = ?2, settled_by = ?3, settled_at = ?4 WHERE id = ?1 AND gf_status = ?2'
  )
    .bind(id, status, clip(String(body.by || 'unknown'), 100), new Date().toISOString())
    .run();
  if (!res.meta || !res.meta.changes) {
    const exists = await env.DB.prepare('SELECT id FROM entries WHERE id = ?1').bind(id).first();
    throw new HttpError(exists ? 409 : 404, exists ? 'status_changed' : 'not_found');
  }
  return getEntry(id, env);
}

/**
 * Stored verdicts from the last N hours (default 24) that need a person:
 *   - lead / unsure entries still in spam
 *   - junk entries that the filters let through and are still active
 * Either way, only until a person decides (see NEEDS).
 * Nothing here re-runs Claude; it only reads what the review job already wrote.
 */
async function findings(url, env) {
  const hours = Math.min(Math.max(toPosInt(url.searchParams.get('hours')) || 24, 1), 24 * 14);
  const cutoff = new Date(Date.now() - hours * 3600 * 1000).toISOString();
  const [toRescue, slippedThrough, counts] = await env.DB.batch([
    env.DB.prepare(
      `SELECT * FROM entries WHERE verdict_at >= ?1 AND ${NEEDS.rescue}
         ORDER BY verdict DESC, submitted_at DESC LIMIT 200`
    ).bind(cutoff),
    env.DB.prepare(
      `SELECT * FROM entries WHERE verdict_at >= ?1 AND ${NEEDS.challenge}
         ORDER BY submitted_at DESC LIMIT 200`
    ).bind(cutoff),
    env.DB.prepare(
      `SELECT initial_status, verdict, COUNT(*) AS n FROM entries WHERE verdict_at >= ?1
         GROUP BY initial_status, verdict`
    ).bind(cutoff),
  ]);
  return json({
    window_hours: hours,
    since: cutoff,
    to_rescue: toRescue.results.map(hydrate),
    slipped_through: slippedThrough.results.map(hydrate),
    counts: counts.results,
  });
}

async function listSites(env) {
  const staleHours = Number(env.HEARTBEAT_STALE_HOURS || 48);
  const cutoff = new Date(Date.now() - staleHours * 3600 * 1000).toISOString();
  const { results } = await env.DB.prepare(
    `SELECT site, key_created_at, revoked_at, first_seen_at, last_seen_at, last_heartbeat_at, plugin_version,
            gf_version, spam_tools, entries_last_24h, spam_last_24h, unsent,
            key_enc IS NOT NULL AS has_key
     FROM sites ORDER BY site`
  ).all();
  return json({
    stale_after_hours: staleHours,
    sites: results.map((s) => ({
      ...s,
      has_key: !!s.has_key,
      spam_tools: safeParse(s.spam_tools, []),
      stale: !s.revoked_at && (!s.last_heartbeat_at || s.last_heartbeat_at < cutoff),
    })),
  });
}

async function summary(env) {
  const staleHours = Number(env.HEARTBEAT_STALE_HOURS || 48);
  const cutoff = new Date(Date.now() - staleHours * 3600 * 1000).toISOString();
  const [byVerdict, byStatus, stale, waiting, state] = await env.DB.batch([
    env.DB.prepare('SELECT verdict, COUNT(*) AS n FROM entries GROUP BY verdict'),
    env.DB.prepare('SELECT initial_status, gf_status, COUNT(*) AS n FROM entries GROUP BY initial_status, gf_status'),
    env.DB.prepare(
      `SELECT site, last_heartbeat_at FROM sites
       WHERE revoked_at IS NULL AND (last_heartbeat_at IS NULL OR last_heartbeat_at < ?1) ORDER BY site`
    ).bind(cutoff),
    env.DB.prepare("SELECT COUNT(*) AS n FROM entries WHERE verdict = 'pending' AND gf_status != 'deleted'"),
    env.DB.prepare('SELECT last_run_at, last_error FROM review_state WHERE id = 1'),
  ]);
  return json({
    waiting: waiting.results[0].n,
    review: state.results[0] || { last_run_at: null, last_error: null },
    by_verdict: Object.fromEntries(byVerdict.results.map((r) => [r.verdict, r.n])),
    by_status: byStatus.results,
    stale_sites: stale.results,
  });
}

/** An ISO 8601 UTC timestamp from a site, or null. */
function isoOrNull(v) {
  const s = typeof v === 'string' ? v.trim() : '';
  return /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?Z$/.test(s) ? s : null;
}

function hydrate(row) {
  const { fields_json, notes_json, spam_tools, ...rest } = row;
  return { ...rest, fields: safeParse(fields_json, []), notes: safeParse(notes_json, []), spam_tools: safeParse(spam_tools, []) };
}

/* ---------------------------------------------------------------- retention */

/** Applies from the next review on. Entries that already have a verdict keep it. */
const MAX_GUIDANCE = 5000;
async function setGuidance(request, env) {
  const body = await request.json().catch(() => null);
  if (typeof body?.text !== 'string') throw new HttpError(400, 'text is required');
  const text = body.text.trim();
  if (text.length > MAX_GUIDANCE) throw new HttpError(400, 'too_long');
  const at = new Date().toISOString();
  // Saves only over the version the person was editing, so two people can't undo each other's changes unseen.
  const saved = await env.DB.prepare(
    `INSERT INTO guidance (id, text, by, at) SELECT 1, ?1, ?2, ?3
     WHERE (SELECT at FROM guidance WHERE id = 1) IS ?4
     ON CONFLICT (id) DO UPDATE SET text = excluded.text, by = excluded.by, at = excluded.at`
  ).bind(text, clip(String(body.by || 'unknown'), 100), at, body.was || null).run();
  if (!saved.meta.changes) throw new HttpError(409, 'changed_since');
  return json(await getGuidance(env));
}

/** Try the review on a made-up entry, to check its judgement. Nothing is stored. */
async function testReview(request, env) {
  if (!configured(env)) throw new HttpError(503, 'no_api_key');
  let body;
  try {
    body = await request.json();
  } catch {
    throw new HttpError(400, 'invalid_json');
  }
  if (!body || !body.entry || !Array.isArray(body.entry.fields)) throw new HttpError(400, 'entry.fields is required');
  try {
    const guidance = typeof body.guidance === 'string' ? body.guidance : (await getGuidance(env)).text;
    return json(await judge(env, body.entry, body.repeats, guidance));
  } catch (err) {
    throw new HttpError(502, err instanceof UnusableAnswer ? `unusable_answer: ${err.message}` : errorCode(err));
  }
}

/* ------------------------------------------------------------------ helpers */

class HttpError extends Error {
  constructor(status, message) {
    super(message);
    this.status = status;
  }
}

function json(data, status = 200) {
  return new Response(JSON.stringify(data, null, 2), {
    status,
    headers: { 'Content-Type': 'application/json; charset=utf-8', 'Cache-Control': 'no-store' },
  });
}

/** Lowercase host, no scheme, path, port or leading www. */
// A web address on the site itself, or null.
function ownUrl(value, site) {
  if (!value || value.length > 500 || !URL.canParse(value)) return null;
  const u = new URL(value);
  return /^https?:$/.test(u.protocol) && normalizeSite(u.hostname) === site ? u.href : null;
}

export function normalizeSite(input) {
  let s = String(input || '').trim().toLowerCase();
  s = s.replace(/^[a-z]+:\/\//, '').split('/')[0].split(':')[0].replace(/^www\./, '');
  return /^[a-z0-9.-]{3,253}$/.test(s) && s.includes('.') ? s : '';
}

function emailDomain(fields) {
  const byType = fields.find((f) => f.type === 'email' && f.value.includes('@'));
  const any = byType || fields.find((f) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(f.value.trim()));
  if (!any) return null;
  return clip(any.value.trim().split('@').pop().toLowerCase(), 253);
}

async function hmacHex(key, message) {
  const k = await crypto.subtle.importKey('raw', enc.encode(key), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
  const sig = await crypto.subtle.sign('HMAC', k, enc.encode(message));
  return [...new Uint8Array(sig)].map((b) => b.toString(16).padStart(2, '0')).join('');
}

/** AES-GCM key derived from the KEY_WRAP secret. Site keys are stored as base64(iv || ciphertext). */
async function wrapCryptoKey(secret) {
  const digest = await crypto.subtle.digest('SHA-256', enc.encode(secret));
  return crypto.subtle.importKey('raw', digest, { name: 'AES-GCM' }, false, ['encrypt', 'decrypt']);
}

export async function wrapKey(secret, plain) {
  const iv = crypto.getRandomValues(new Uint8Array(12));
  const ct = new Uint8Array(await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, await wrapCryptoKey(secret), enc.encode(plain)));
  const out = new Uint8Array(iv.length + ct.length);
  out.set(iv);
  out.set(ct, iv.length);
  return btoa(String.fromCharCode(...out));
}

export async function unwrapKey(secret, stored) {
  try {
    const bytes = Uint8Array.from(atob(stored), (c) => c.charCodeAt(0));
    const pt = await crypto.subtle.decrypt({ name: 'AES-GCM', iv: bytes.slice(0, 12) }, await wrapCryptoKey(secret), bytes.slice(12));
    return dec.decode(pt);
  } catch {
    throw new HttpError(500, 'site_key_unreadable');
  }
}

function safeEqual(a, b) {
  const x = enc.encode(String(a));
  const y = enc.encode(String(b));
  if (x.byteLength !== y.byteLength) return false;
  let diff = 0;
  for (let i = 0; i < x.byteLength; i++) diff |= x[i] ^ y[i];
  return diff === 0;
}

function safeParse(s, fallback) {
  try {
    return JSON.parse(s);
  } catch {
    return fallback;
  }
}

function str(v) {
  return v == null ? null : String(v);
}

function clip(s, max) {
  if (s == null) return null;
  return s.length > max ? s.slice(0, max) : s;
}

function toPosInt(v) {
  const n = Number(v);
  return Number.isInteger(n) && n > 0 ? n : 0;
}

function toNonNegInt(v) {
  const n = Number(v);
  return Number.isInteger(n) && n >= 0 ? n : null;
}
