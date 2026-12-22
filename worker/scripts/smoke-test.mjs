#!/usr/bin/env node
// End-to-end check of the Worker. Run against `npm run dev` (local) or the deployed URL.
// Usage: BASE=http://localhost:8787 ADMIN_TOKEN=... REVIEW_TOKEN=... node scripts/smoke-test.mjs
// Uses throwaway site names, then removes them at the end.
import { createHmac } from 'node:crypto';

const BASE = (process.env.BASE || 'http://localhost:8787').replace(/\/$/, '');
const ADMIN = process.env.ADMIN_TOKEN;
const REVIEW = process.env.REVIEW_TOKEN;
if (!ADMIN || !REVIEW) {
  console.error('Set ADMIN_TOKEN and REVIEW_TOKEN.');
  process.exit(1);
}
const SITE = `smoke-${Date.now()}.test`;
let failures = 0;

function check(name, cond, detail = '') {
  console.log(`${cond ? 'PASS' : 'FAIL'}  ${name}${cond ? '' : '  ' + detail}`);
  if (!cond) failures++;
}

async function call(method, path, { token, body } = {}) {
  const res = await fetch(BASE + path, {
    method,
    headers: { 'Content-Type': 'application/json', ...(token ? { Authorization: `Bearer ${token}` } : {}) },
    body: body ? JSON.stringify(body) : undefined,
  });
  return { status: res.status, data: await res.json().catch(() => null) };
}

async function signed(path, key, data, { site = SITE, ts = Math.floor(Date.now() / 1000) } = {}) {
  const body = JSON.stringify(data);
  const sig = createHmac('sha256', key).update(`${ts}.${body}`).digest('hex');
  const res = await fetch(BASE + path, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CleanPass-Site': site, 'X-CleanPass-Timestamp': String(ts), 'X-CleanPass-Signature': sig },
    body,
  });
  return { status: res.status, data: await res.json().catch(() => null) };
}

const entry = (id, status, email) => ({
  entry_id: id,
  form_id: 1,
  form_title: 'Contact',
  status,
  submitted_at: new Date().toISOString(),
  source_url: `https://${SITE}/contact/`,
  ip: '203.0.113.7',
  user_agent: 'smoke-test',
  admin_url: `https://${SITE}/wp-admin/admin.php?page=gf_entries&view=entry&id=1&lid=${id}`,
  spam_tools: ['gf-akismet-addon'],
  fields: [
    { label: 'Name', type: 'name', value: 'Test Person' },
    { label: 'Email', type: 'email', value: email },
    { label: 'Message', type: 'textarea', value: 'Looking for a quote on a deck.' },
  ],
  notes: [],
});

// 1. Admin: issue a key
let r = await call('POST', `/v1/admin/sites/${SITE}/key`, { token: 'wrong' });
check('admin rejects a bad token', r.status === 401, r.status);
r = await call('POST', `/v1/admin/sites/${SITE}/key`, { token: ADMIN });
check('admin issues a key', r.status === 200 && /^[0-9a-f]{64}$/.test(r.data?.key || ''), JSON.stringify(r.data));
const KEY = r.data?.key;

// 2. Signed calls
r = await signed('/v1/ingest', 'f'.repeat(64), { site: SITE, entry: entry(1, 'spam', 'a@example.com') });
check('ingest rejects the wrong key', r.status === 401 && r.data?.error === 'bad_signature', JSON.stringify(r.data));
r = await signed('/v1/ingest', KEY, { site: SITE, entry: entry(1, 'spam', 'a@example.com') }, { ts: Math.floor(Date.now() / 1000) - 3600 });
check('ingest rejects an old timestamp', r.status === 401 && r.data?.error === 'timestamp_out_of_range', JSON.stringify(r.data));
r = await signed('/v1/ingest', KEY, { site: 'other-site.test', entry: entry(1, 'spam', 'a@example.com') }, { site: 'other-site.test' });
check('ingest rejects an unknown site', r.status === 401 && r.data?.error === 'unknown_site', JSON.stringify(r.data));
r = await signed('/v1/ingest', KEY, { site: SITE, entry: entry(1, 'spam', 'lead@gmail.com') });
check('ingest stores a spam entry', r.status === 200, JSON.stringify(r.data));
r = await signed('/v1/ingest', KEY, { site: SITE, entry: entry(2, 'active', 'bot@mailinator.com') });
check('ingest stores a non-spam entry', r.status === 200, JSON.stringify(r.data));
r = await signed('/v1/ingest', KEY, { site: SITE, entry: entry(2, 'active', 'bot@mailinator.com') });
check('re-sending the same entry is accepted', r.status === 200, JSON.stringify(r.data));
r = await signed('/v1/status', KEY, { site: SITE, entry_id: 999, status: 'trash', previous_status: 'active' });
check('status on an unknown entry returns unknown_entry', r.status === 404 && r.data?.error === 'unknown_entry', JSON.stringify(r.data));
r = await signed('/v1/heartbeat', KEY, { site: SITE, plugin_version: '2.0.0', gf_version: '3.2.3.1', spam_tools: ['gf-akismet-addon'], entries_last_24h: 2, spam_last_24h: 1, unsent: 0 });
check('heartbeat accepted', r.status === 200, JSON.stringify(r.data));

// 3. Review: queue, verdicts, findings
r = await call('GET', `/v1/entries?site=${SITE}&sort=submitted_at&dir=asc`, { token: REVIEW });
const rows = r.data?.entries || [];
check('dashboard listing shows exactly 2 entries (no duplicate)', r.status === 200 && r.data.total === 2, JSON.stringify(r.data));
const spamRow = rows.find((e) => e.entry_id === 1);
const passRow = rows.find((e) => e.entry_id === 2);
check('initial_status recorded', spamRow?.initial_status === 'spam' && passRow?.initial_status === 'active');
check('email_domain extracted', spamRow?.email_domain === 'gmail.com', spamRow?.email_domain);

r = await call('GET', '/v1/queue?limit=200', { token: REVIEW });
check('insights answers, for reviewers only', (await call('GET', '/v1/insights', { token: REVIEW })).data?.setups?.length > 0 && (await call('GET', '/v1/insights')).status === 401);
check('queue includes both pending entries', [spamRow?.id, passRow?.id].every((id) => r.data?.entries?.some((e) => e.id === id)));

r = await call('PATCH', `/v1/entries/${spamRow.id}`, { token: REVIEW, body: { verdict: 'lead', reason: 'Real quote request', by: 'smoke-test' } });
check('verdict recorded', r.status === 200 && r.data?.verdict === 'lead', JSON.stringify(r.data));
r = await call('PATCH', `/v1/entries/${spamRow.id}`, { token: REVIEW, body: { verdict: 'junk', by: 'smoke-test' } });
check('second verdict is refused (written once)', r.status === 409, JSON.stringify(r.data));
r = await call('PATCH', `/v1/entries/${passRow.id}`, { token: REVIEW, body: { verdict: 'junk', reason: 'Disposable email', by: 'smoke-test' } });
check('verdict on passed entry recorded', r.status === 200);

r = await call('GET', `/v1/entries?site=${SITE}&verdict=lead,unsure&gf_status=spam`, { token: REVIEW });
check('listing takes several verdicts', r.data?.total === 1 && r.data.entries[0].id === spamRow.id, JSON.stringify(r.data?.total));
r = await call('GET', `/v1/entries?site=${SITE}&verdict=lead,bogus`, { token: REVIEW });
check('listing rejects an unknown verdict in a list', r.status === 400 && r.data?.error === 'bad_verdict', JSON.stringify(r.data));

r = await call('GET', '/v1/findings?hours=24', { token: REVIEW });
check('findings: lead in to_rescue', r.data?.to_rescue?.some((e) => e.id === spamRow.id), JSON.stringify(r.data?.to_rescue?.map((e) => e.id)));
check('findings: junk-that-passed in slipped_through', r.data?.slipped_through?.some((e) => e.id === passRow.id));

// 4. Rescue: Not Spam on the site
r = await signed('/v1/status', KEY, { site: SITE, entry_id: 1, status: 'active', previous_status: 'spam' });
check('rescue reported', r.status === 200 && r.data?.rescued === true, JSON.stringify(r.data));
r = await call('GET', `/v1/entries/${spamRow.id}`, { token: REVIEW });
check('rescued entry keeps initial_status spam and gets rescued_at', r.data?.initial_status === 'spam' && r.data?.gf_status === 'active' && !!r.data?.rescued_at, JSON.stringify(r.data));
check('rescue without notified_at leaves it empty', r.data?.notified_at == null, r.data?.notified_at);
{
  const sentAt = new Date().toISOString();
  const n = await signed('/v1/status', KEY, { site: SITE, entry_id: 1, status: 'active', previous_status: 'active', notified_at: sentAt });
  const after = await call('GET', `/v1/entries/${spamRow.id}`, { token: REVIEW });
  check('notifications sent: notified_at recorded', n.status === 200 && after.data?.notified_at === sentAt, JSON.stringify(after.data?.notified_at));
  const re = await signed('/v1/ingest', KEY, { site: SITE, entry: { ...entry(1, 'active', 'lead@gmail.com') } });
  const kept = await call('GET', `/v1/entries/${spamRow.id}`, { token: REVIEW });
  check('re-sending the entry keeps notified_at', re.status === 200 && kept.data?.notified_at === sentAt, JSON.stringify(kept.data?.notified_at));
  check('re-sending without initial_status keeps it', kept.data?.initial_status === 'spam', kept.data?.initial_status);
  const initialAfter = async (value) => {
    await signed('/v1/ingest', KEY, { site: SITE, entry: { ...entry(1, 'active', 'lead@gmail.com'), initial_status: value } });
    return (await call('GET', `/v1/entries/${spamRow.id}`, { token: REVIEW })).data?.initial_status;
  };
  check('initial_status stated by the site replaces a guess', (await initialAfter('active')) === 'active' && (await initialAfter('spam')) === 'spam');
  check('null or malformed initial_status ignored', (await initialAfter(null)) === 'spam' && (await initialAfter('bogus')) === 'spam');
  const bad = await signed('/v1/status', KEY, { site: SITE, entry_id: 1, status: 'active', previous_status: 'active', notified_at: 'yesterday' });
  const still = await call('GET', `/v1/entries/${spamRow.id}`, { token: REVIEW });
  check('malformed notified_at ignored', bad.status === 200 && still.data?.notified_at === sentAt, JSON.stringify(still.data?.notified_at));
  const unsent = await call('GET', `/v1/entries?site=${SITE}&rescued=1&notified=0`, { token: REVIEW });
  check('filter: rescued but not notified excludes it', unsent.data?.total === 0, JSON.stringify(unsent.data?.total));
}
r = await call('GET', '/v1/findings?hours=24', { token: REVIEW });
check('rescued entry leaves to_rescue', !r.data?.to_rescue?.some((e) => e.id === spamRow.id));

// 4b. Claude disagrees with the filter: a person decides
{
  const needs = async (kind) => (await call('GET', `/v1/entries?site=${SITE}&needs=${kind}`, { token: REVIEW })).data?.entries?.map((e) => e.id) || [];
  const settle = (id, body) => call('POST', `/v1/entries/${id}/settle`, { token: REVIEW, body });
  const slipped = async () => (await call('GET', '/v1/findings?hours=24', { token: REVIEW })).data?.slipped_through?.some((e) => e.id === passRow.id);
  const move = (entry_id, previous_status, status) => signed('/v1/status', KEY, { site: SITE, entry_id, status, previous_status });
  const junkId = passRow.entry_id;
  check('junk that got through is challenged', (await needs('challenge')).includes(passRow.id) && (await slipped()));
  check('entry says which plugin version its site runs', 'plugin_version' in (await call('GET', `/v1/entries/${passRow.id}`, { token: REVIEW })).data);
  check('unknown needs value refused', (await call('GET', '/v1/entries?needs=toString', { token: REVIEW })).status === 400);
  check('settle needs the review token', (await call('POST', `/v1/entries/${passRow.id}/settle`, { body: { status: 'active' } })).status === 401);
  check('settle refuses other statuses', (await settle(passRow.id, { status: 'trash' })).status === 400);
  check('settle refuses an entry that moved', (await settle(passRow.id, { status: 'spam' })).status === 409);
  check('settle: unknown entry', (await settle(999999999, { status: 'active' })).status === 404);
  const kept = await settle(passRow.id, { status: 'active', by: 'a@example.com' });
  check('keeping it records who', kept.status === 200 && kept.data?.settled_status === 'active' && kept.data?.settled_by === 'a@example.com' && !!kept.data?.settled_at, JSON.stringify(kept.data));
  check('kept entry is no longer challenged', !(await needs('challenge')).includes(passRow.id) && !(await slipped()));
  await move(junkId, 'active', 'spam');
  check('marked spam: nothing left to decide', !(await needs('challenge')).includes(passRow.id) && !(await needs('rescue')).includes(passRow.id));
  // Someone marked this one as spam, then took it back, and nobody has settled it.
  await signed('/v1/ingest', KEY, { site: SITE, entry: entry(77, 'active', 'back@gmail.com') });
  const back = (await call('GET', `/v1/entries?site=${SITE}&email_domain=gmail.com&limit=200`, { token: REVIEW })).data.entries.find((e) => e.entry_id === 77);
  await call('PATCH', `/v1/entries/${back.id}`, { token: REVIEW, body: { verdict: 'junk', by: 'test' } });
  const before = (await needs('challenge')).includes(back.id);
  await move(77, 'active', 'spam');
  await move(77, 'spam', 'active');
  check('an entry a person rescued is never challenged', before && !(await needs('challenge')).includes(back.id));
  check('a rescued lead that Claude calls junk is not challenged', (await call('PATCH', `/v1/entries/${spamRow.id}`, { token: REVIEW, body: { verdict: 'junk', by: 'test', override: true } })).status === 200 && !(await needs('challenge')).includes(spamRow.id));
  await call('PATCH', `/v1/entries/${spamRow.id}`, { token: REVIEW, body: { verdict: 'lead', by: 'test', override: true } });
  await move(1, 'active', 'spam');
  check('lead back in spam asks a person', (await needs('rescue')).includes(spamRow.id));
  await settle(spamRow.id, { status: 'spam', by: 'a@example.com' });
  check('left in spam: no longer asked', !(await needs('rescue')).includes(spamRow.id));
  await signed('/v1/ingest', KEY, { site: SITE, entry: entry(1, 'spam', 'lead@gmail.com') });
  check('re-sending the entry keeps the decision', !(await needs('rescue')).includes(spamRow.id));
}

// 4c. Only what's needed is kept, even from an older plugin, and a deleted entry is erased
{
  const old = { ...entry(80, 'spam', 'trim@gmail.com'), source_url: `https://${SITE}/contact/?utm_source=x&gclid=CLICKID#top`, user_agent: 'UA-STRING' };
  old.fields = [...old.fields, { label: 'gclid', type: 'hidden', value: 'CLICKID' }, { label: 'Plan', type: 'fileupload', value: 'https://x/plan.pdf' },
    { label: 'Address', type: 'address', value: '1 Elm, Webster', place: { street: 'yes', town: 'Webster', state: 'NY', extra: 'x' } }];
  old.notes = [{ type: 'notification', text: 'Sent to owner@client.test', by: 'GF', date: '' }, { type: 'user', text: 'Flagged', by: 'Filter', date: '' }];
  const get = async () => (await call('GET', `/v1/entries?site=${SITE}&limit=200`, { token: REVIEW })).data.entries.find((e) => e.entry_id === 80);
  await signed('/v1/ingest', KEY, { site: SITE, entry: old });
  let e = await get();
  check('extras are dropped', !/CLICKID|UA-STRING|plan\.pdf|owner@client|utm_/.test(JSON.stringify(e)), JSON.stringify(e));
  check('what matters is kept', e.source_url === `https://${SITE}/contact/` && e.from_ad === 1 && e.notes.length === 1 && e.fields.length === 4 && !!e.ip);
  check('address parts are stored cleanly', JSON.stringify(e.fields[3].place) === JSON.stringify({ street: true, town: 'Webster', state: 'NY', country: null }), JSON.stringify(e.fields[3]));
  await call('PATCH', `/v1/entries/${e.id}`, { token: REVIEW, body: { verdict: 'lead', reason: 'Wants a deck', by: 'test' } });
  await signed('/v1/status', KEY, { site: SITE, entry_id: 80, status: 'deleted', previous_status: 'spam' });
  e = await get();
  const gone = (x) => !x.fields.length && !x.notes.length && !x.ip && !x.source_url && !x.email_domain && !x.verdict_reason;
  check('deleting erases the contents, keeps the verdict', gone(e) && e.gf_status === 'deleted' && e.verdict === 'lead' && !!e.submitted_at, JSON.stringify(e));
  const late = await signed('/v1/ingest', KEY, { site: SITE, entry: old });
  await signed('/v1/status', KEY, { site: SITE, entry_id: 80, status: 'active', previous_status: 'spam' });
  e = await get();
  check('a late resend cannot bring it back', late.status === 200 && gone(e) && e.gf_status === 'deleted', JSON.stringify(e));
}

// Moved login page: comes with the site's entries, only if it's on the site itself
for (const [url, want] of [[`https://www.${SITE}/hidden/`, `https://www.${SITE}/hidden/`], ['https://evil.example/x', null], ['javascript:alert(1)', null], [undefined, null]]) {
  await signed('/v1/heartbeat', KEY, { site: SITE, gf_version: '3.2.3.1', login_url: url });
  r = await call('GET', `/v1/entries?site=${SITE}`, { token: REVIEW });
  check(`login page ${url} is kept as ${want}`, r.data?.entries?.length && r.data.entries.every((e) => e.login_url === want), JSON.stringify(r.data?.entries?.[0]?.login_url));
}
check('sites list leaves the login page out', !JSON.stringify((await call('GET', '/v1/sites', { token: REVIEW })).data).includes('login_url'));

r = await call('POST', '/v1/insights/dismiss', { token: REVIEW, body: { key: 'x' } });
check('only a real suggestion can be dismissed', r.status === 404 && (await call('POST', '/v1/insights/dismiss', { body: { key: 'x' } })).status === 401, JSON.stringify(r.data));
check('dismissed suggestions can be brought back', (await call('POST', '/v1/insights/restore', { token: REVIEW })).status === 200);

// 5. Sites and revocation
r = await call('GET', '/v1/sites', { token: REVIEW });
const s = r.data?.sites?.find((x) => x.site === SITE);
check('site listed with key and heartbeat', s?.has_key && s?.gf_version === '3.2.3.1' && s?.stale === false, JSON.stringify(s));
r = await call('POST', `/v1/admin/sites/${SITE}/revoke`, { token: ADMIN });
check('site revoked', r.status === 200, JSON.stringify(r.data));
r = await signed('/v1/heartbeat', KEY, { site: SITE });
check('revoked site gets 403 site_revoked', r.status === 403 && r.data?.error === 'site_revoked', JSON.stringify(r.data));

// 6. Removal: everything about one site goes, and nothing about another
const count = async (site) => (await call('GET', `/v1/entries?site=${site}`, { token: REVIEW })).data?.entries?.length;
const listed = async (site) => (await call('GET', '/v1/sites', { token: REVIEW })).data?.sites?.some((x) => x.site === site);
const OTHER = `other-${SITE}`;
const otherKey = (await call('POST', `/v1/admin/sites/${OTHER}/key`, { token: ADMIN })).data?.key;
check('site has entries before removal', (await count(SITE)) > 0);
r = await call('POST', `/v1/admin/sites/${SITE}/remove`, { token: REVIEW });
check('removal needs the admin token', r.status === 401 && (await count(SITE)) > 0, JSON.stringify(r.data));
r = await call('POST', `/v1/admin/sites/${SITE}/remove`, { token: ADMIN });
check('site removed', r.status === 200 && r.data?.ok, JSON.stringify(r.data));
check('its entries and record are gone', (await count(SITE)) === 0 && (await listed(SITE)) === false);
check('the other site is untouched', (await listed(OTHER)) === true && (await signed('/v1/heartbeat', otherKey, { site: OTHER }, { site: OTHER })).status === 200);
r = await signed('/v1/heartbeat', KEY, { site: SITE });
check('removed site is refused', r.status === 401 && r.data?.error === 'unknown_site', JSON.stringify(r.data));
r = await call('POST', `/v1/admin/sites/${SITE}/remove`, { token: ADMIN });
check('removing it again gives 404', r.status === 404, JSON.stringify(r.data));
await call('POST', `/v1/admin/sites/${OTHER}/remove`, { token: ADMIN });
r = await call('GET', '/v1/summary', { token: REVIEW });
check('summary responds', r.status === 200 && r.data?.by_verdict, JSON.stringify(r.data));

console.log(failures ? `\n${failures} check(s) failed` : '\nAll checks passed');
process.exit(failures ? 1 : 0);
