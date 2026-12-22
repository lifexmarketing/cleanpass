#!/usr/bin/env node
// Tests Claude's review against a stand-in for the Claude API. Costs nothing and needs no real key.
// Local only. Start the Worker first, with a new empty database (see README):
//   npx wrangler dev --test-scheduled --var ANTHROPIC_API_KEY:fake --var ANTHROPIC_BASE_URL:http://127.0.0.1:8899
// Then: BASE=http://127.0.0.1:8787 ADMIN_TOKEN=... REVIEW_TOKEN=... node scripts/review-test.mjs
import { createServer } from 'node:http';
import { createHmac } from 'node:crypto';

const BASE = (process.env.BASE || 'http://127.0.0.1:8787').replace(/\/$/, '');
if (!/^http:\/\/(127\.0\.0\.1|localhost)(:|$)/.test(BASE)) throw new Error('Local Workers only.');
const { ADMIN_TOKEN: ADMIN, REVIEW_TOKEN: REVIEW } = process.env;
const SITE = `review-${Date.now()}.test`;
let failures = 0;
const check = (name, ok, detail) => { console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${ok ? '' : '  ' + JSON.stringify(detail)}`); if (!ok) failures++; };

let mode = 'normal';
const seen = [];
const server = createServer((req, res) => {
  let raw = '';
  req.on('data', (c) => (raw += c));
  req.on('end', () => {
    const body = JSON.parse(raw);
    const text = body.messages[0].content;
    seen.push({ body, text, key: req.headers.authorization });
    const send = (code, data) => { res.writeHead(code, { 'Content-Type': 'application/json' }); res.end(JSON.stringify(data)); };
    const fail = (code, type) => send(code, { type: 'error', error: { type, message: type } });
    const reply = (out, stop = 'end_turn') => send(200, {
      id: 'msg_1', type: 'message', role: 'assistant', model: body.model, stop_reason: stop, stop_sequence: null,
      content: [{ type: 'thinking', thinking: '', signature: 'x' }, { type: 'text', text: out }], usage: { input_tokens: 1, output_tokens: 1 },
    });
    if (mode === 'badkey') return fail(401, 'authentication_error');
    if (mode === 'nocredit') return fail(400, 'invalid_request_error');
    if (mode === 'down') return fail(529, 'overloaded_error');
    if (text.includes('CASE-refusal')) return reply('', 'refusal');
    if (text.includes('CASE-garbled')) return reply('{"verdict":"le');
    if (text.includes('CASE-badverdict')) return reply('{"verdict":"rescue","reason":"x"}');
    if (text.includes('CASE-400')) return fail(400, 'invalid_request_error');
    return reply(JSON.stringify({ verdict: text.includes('CASE-junk') ? 'junk' : 'lead', reason: 'Because of the message.' }));
  });
}).listen(8899, '127.0.0.1');

const call = async (method, path, token, body) => {
  const r = await fetch(BASE + path, { method, headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${token}` }, body: body && JSON.stringify(body) });
  return { status: r.status, data: await r.json().catch(() => null) };
};
const KEY = (await call('POST', `/v1/admin/sites/${SITE}/key`, ADMIN)).data.key;
const signed = async (path, data) => {
  const body = JSON.stringify(data), ts = String(Math.floor(Date.now() / 1000));
  const r = await fetch(BASE + path, { method: 'POST', body, headers: { 'Content-Type': 'application/json', 'X-CleanPass-Site': SITE, 'X-CleanPass-Timestamp': ts, 'X-CleanPass-Signature': createHmac('sha256', KEY).update(`${ts}.${body}`).digest('hex') } });
  if (!r.ok) throw new Error(`${path} ${r.status}`);
};
const add = (id, message, status = 'spam') => signed('/v1/ingest', { site: SITE, entry: {
  entry_id: id, form_id: 1, form_title: 'Contact', status, submitted_at: new Date().toISOString(), source_url: `https://${SITE}/`, ip: '203.0.113.9',
  fields: [{ label: 'Name', type: 'name', value: 'Dana Whitfield' }, { label: 'Email', type: 'email', value: 'dana@private.test' }, { label: 'Phone', type: 'phone', value: '585-234-5678' }, { label: 'Message', type: 'textarea', value: message }],
  notes: [{ type: 'user', text: 'Reason: headless browser', by: 'Filter', date: '2026-01-01 00:00:00' }, { type: 'notification', text: 'Sent to owner@client.test', by: 'GF', date: '2026-01-01 00:00:00' }] } });
const run = async () => { await fetch(`${BASE}/__scheduled?cron=*/5+*+*+*+*`); };
const summary = async () => (await call('GET', '/v1/summary', REVIEW)).data;
// The timer's work can finish shortly after its request returns.
const runAndWait = async () => {
  const before = (await summary()).review.last_run_at;
  await run();
  for (let i = 0; i < 100; i++) { const s = await summary(); if (s.review.last_run_at !== before) return s; await new Promise((r) => setTimeout(r, 100)); }
  throw new Error('the review did not finish');
};
const rows = async () => Object.fromEntries((await call('GET', `/v1/entries?site=${SITE}&limit=200`, REVIEW)).data.entries.map((e) => [e.entry_id, e]));

if ((await summary()).waiting) throw new Error('Use a new empty database: other entries are waiting.');

for (const [m, code] of [['badkey', 'api_key_rejected'], ['nocredit', 'request_rejected'], ['down', 'api_error_529']]) {
  if (m === 'badkey') await add(1, 'Quote for a deck please');
  mode = m;
  const s = await runAndWait();
  const e = (await rows())[1];
  check(`${m}: reported, entry keeps waiting, no attempt counted`, s.review.last_error === code && s.waiting === 1 && e.verdict === 'pending' && e.review_attempts === 0, [s.review, e]);
}

mode = 'normal';
await add(2, 'CASE-junk buy links', 'active');
await add(3, 'CASE-refusal');
await add(4, 'CASE-garbled');
await add(5, 'CASE-badverdict');
await add(6, 'CASE-400');
await add(7, 'Deleted before review');
await signed('/v1/status', { site: SITE, entry_id: 7, status: 'deleted', previous_status: 'spam' });
check('deleted entries are not waiting', (await call('GET', '/v1/entries?verdict=pending', REVIEW)).data.total === 6 && (await summary()).waiting === 6);
seen.length = 0;
let s = await runAndWait();
let r = await rows();
check('lead and junk recorded with reason and model', r[1].verdict === 'lead' && r[2].verdict === 'junk' && r[1].verdict_reason === 'Because of the message.' && r[1].verdict_by === 'claude-haiku-5-5' && !!r[1].verdict_at, r[1]);
check('error cleared once it works', s.review.last_error === null, s.review);
check('unusable answers count an attempt and stay waiting', [3, 4, 5, 6].every((i) => r[i].verdict === 'pending' && r[i].review_attempts === 1), r);
check('deleted entry was never sent', !seen.some((x) => x.text.includes('Deleted before review')));
const sent = seen.find((x) => x.text.includes('Quote for a deck'));
check('sends the filter note, not the IP or the emailed address', sent.text.includes('headless browser') && !sent.text.includes('203.0.113.9') && !sent.text.includes('owner@client.test'), sent.text);
check('sends facts about contact details, not the details', !sent.text.includes('dana@') && !sent.text.includes('234-5678') && sent.text.includes('private.test') && sent.text.includes('"area_code": "585"') && sent.text.includes('Dana Whitfield'), sent.text);
check('tells Claude what was withheld', JSON.stringify(sent.body.system).includes('What was withheld'));
check('sends how often the address repeats, not counting the deleted entry', /"entries": 6/.test(sent.text), sent.text);
check('uses structured output and the key', sent.body.output_config.format.type === 'json_schema' && sent.key === 'Bearer fake');

for (const id of [8, 9]) { await add(id, 'Another real question'); await runAndWait(); }
r = await rows();
check('after three tries a person is asked', [3, 4, 5, 6].every((i) => r[i].verdict === 'unsure' && r[i].verdict_by === 'review-failed'), [r[3], r[6]]);
seen.length = 0;
await runAndWait();
check('nothing is reviewed twice', seen.length === 0, seen.length);
for (let i = 20; i < 32; i++) await add(i, 'Bulk question');
await runAndWait();
check('a run is limited to 10 entries', seen.length === 10, seen.length);
await signed('/v1/ingest', { site: SITE, entry: { entry_id: 1, form_id: 1, form_title: 'Contact', status: 'spam', fields: [], notes: [] } });
check('a resent entry keeps its verdict', (await rows())[1].verdict === 'lead');

// The test set: reviewed blind, in its own tables
{
  const at = '2026-03-01T12:00:00Z';
  const past = (entry_id, message, extra) => ({ entry_id, form_id: 1, form_title: 'Contact', submitted_at: at, source_url: `https://${SITE}/`, ip: '203.0.113.50', status: 'active', notes: [],
    fields: [{ label: 'Name', type: 'name', value: 'Lee Park' }, { label: 'Message', type: 'textarea', value: message }], ...extra });
  const T = (method, path, body) => call(method, `/v1/test/${path}`, REVIEW, body);
  const liveBefore = (await call('GET', '/v1/entries?limit=1', REVIEW)).data.total;
  await signed('/v1/test-entries', { site: SITE, entries: [
    past(500, 'BLIND-A quote please', { status: 'spam', notes: [
      { type: 'user', by: 'Akismet', date: '2026-03-01 12:00:03', text: 'FILTER-NOTE' }, { type: 'user', by: 'Jo', date: '2026-03-01 12:01:00', text: 'HUMAN-EARLY', person: true },
      { type: 'user', by: 'Akismet', date: '2026-03-02 09:00:00', text: 'HUMAN-LATER marked as spam' }] }),
    past(501, 'BLIND-B CASE-junk', { initial_status: 'active', status: 'spam' }),
    past(502, 'BLIND-C CASE-garbled', { initial_status: 'spam', status: 'spam' }),
  ] });
  let n = await T('GET', 'next');
  check('test: nothing to answer until Claude has reviewed', n.data.entry === null && n.data.progress.total === 3 && n.data.progress.reviewed === 0, n.data);
  seen.length = 0;
  while ((await summary()).waiting) await runAndWait(); // live entries come first
  await runAndWait(); await runAndWait(); await runAndWait();
  const a = seen.find((x) => x.text.includes('BLIND-A')).text, b = seen.find((x) => x.text.includes('BLIND-B')).text;
  check('test: Claude sees the filter note but no sign of a person', a.includes('FILTER-NOTE') && !/HUMAN/.test(a) && a.includes('"decision": "not known"'), a);
  check('test: a later move to spam is not shown', b.includes('let it through') && !b.includes('marked it spam') && !/gf_status|"status"/.test(b), b);
  check('test: each reviewed once, unusable ones given up after three', seen.filter((x) => x.text.includes('BLIND-A')).length === 1 && seen.filter((x) => x.text.includes('BLIND-C')).length === 3, seen.length);
  n = await T('GET', 'next');
  check('test: the question gives nothing away', n.data.entry && n.data.progress.reviewed === 3 && !/verdict|gf_status|initial_status|notes|HUMAN|FILTER|admin_url/.test(JSON.stringify(n.data.entry)), n.data);
  const order = [];
  for (const wanted of ['lead', 'lead', 'lead']) {
    const q = (await T('GET', 'next')).data.entry;
    const peek = (await T('GET', `entries/${q.id}`)).data.entry;
    const r2 = (await T('POST', `entries/${q.id}/answer`, { answer: wanted, by: 'a@example.com' })).data.entry;
    order.push([peek.verdict, r2.verdict, r2.gf_status, r2.later_notes?.length, r2.answered_by]);
  }
  check('test: answering reveals the verdict and what happened', order.every((o) => o[0] === undefined && o[1] && o[2] === 'spam' && o[4] === 'a@example.com') && order.some((o) => o[3] === 2), order);
  const score = (await T('GET', 'summary')).data;
  const cell = (x, y) => score.grid.find((g) => g.answer === x && g.verdict === y)?.n || 0;
  check('test: scorecard counts and lists the missed lead first', cell('lead', 'lead') === 1 && cell('lead', 'junk') === 1 && cell('lead', 'unsure') === 1 && score.differ.length === 2 && score.differ[0].verdict === 'junk', score.grid);
  await signed('/v1/test-entries', { site: SITE, entries: [past(501, 'x', { initial_status: 'active', status: 'trash' })] });
  const again = (await T('GET', `entries/${score.differ[0].id}`)).data.entry;
  check('test: sending again keeps verdict and answer', again.answer === 'lead' && again.verdict === 'junk' && again.gf_status === 'trash', again);
  check('test: bad answers and missing entries refused', (await T('POST', `entries/${again.id}/answer`, { answer: 'x' })).status === 400 && (await T('POST', 'entries/99999/answer', { answer: 'lead' })).status === 404 && (await call('GET', '/v1/test/next', 'wrong')).status === 401);
  const f = (await call('GET', '/v1/findings?hours=24', REVIEW)).data;
  check('test: stays off the dashboard and the report', (await call('GET', '/v1/entries?limit=1', REVIEW)).data.total === liveBefore && !JSON.stringify(f).includes('BLIND'));
  await signed('/v1/status', { site: SITE, entry_id: 500, status: 'deleted', previous_status: 'spam' }).catch(() => {});
  check('test: deleting on the site removes it here', (await T('GET', 'summary')).data.progress.total === 2);
  // Asked for by the page: rounds of 10 until none are left, without the timer
  await T('POST', 'clear');
  for (let i = 0; i < 3; i++) await signed('/v1/test-entries', { site: SITE, entries: Array.from({ length: i < 2 ? 10 : 5 }, (_, k) => past(600 + i * 10 + k, `ROUND ${i}-${k}`)) });
  seen.length = 0;
  const timer = (await summary()).review.last_run_at;
  const counts = [];
  for (let i = 0; i < 4; i++) counts.push((await T('POST', 'run')).data);
  check('test: rounds review everything, each once', counts.map((c) => c.progress.reviewed).join() === '10,20,25,25' && seen.length === 25 && counts.every((c) => !c.outage), counts);
  check('test: rounds leave the timer and live entries alone', (await summary()).review.last_run_at === timer);
  await signed('/v1/test-entries', { site: SITE, entries: [past(700, 'ROUND again')] });
  mode = 'badkey';
  const bad = (await T('POST', 'run')).data;
  mode = 'normal';
  check('test: a round says what stopped it', bad.outage === 'api_key_rejected' && bad.progress.reviewed === 25, bad);
  const pair = await Promise.all([T('POST', 'run'), T('POST', 'run')]);
  check('test: overlapping rounds are harmless', pair.every((x) => x.status === 200) && (await T('GET', 'summary')).data.progress.reviewed === 26, pair.map((x) => x.data));
  await T('POST', 'clear');
  check('test: clearing removes everything', (await T('GET', 'summary')).data.progress.total === 0 && (await call('GET', '/v1/entries?limit=1', REVIEW)).data.total === liveBefore);
}

const before = (await summary()).by_verdict;
const t = await call('POST', '/v1/review/test', REVIEW, { entry: { site: 'x.test', fields: [{ label: 'Message', type: 'textarea', value: 'CASE-junk' }] } });
check('test endpoint answers and stores nothing', t.status === 200 && t.data.verdict === 'junk' && JSON.stringify((await summary()).by_verdict) === JSON.stringify(before), t);
check('test endpoint needs the token', (await call('POST', '/v1/review/test', 'wrong', {})).status === 401);
await call('POST', `/v1/admin/sites/${SITE}/revoke`, ADMIN);
server.close();
console.log(failures ? `\n${failures} failed` : '\nAll checks passed');
process.exit(failures ? 1 : 0);
