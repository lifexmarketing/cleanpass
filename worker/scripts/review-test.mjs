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
const add = (id, message, status = 'spam', ip = '203.0.113.9') => signed('/v1/ingest', { site: SITE, entry: {
  entry_id: id, form_id: 1, form_title: 'Contact', status, submitted_at: new Date().toISOString(), source_url: `https://${SITE}/`, ip,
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

await add(33, 'Behind a proxy', 'active', '172.70.1.2'); await add(34, 'Odd address', 'active', '1'); seen.length = 0; await runAndWait();
r = await rows();
check("Cloudflare's address and invalid ones are dropped, and not counted", !r[33].ip && !r[34].ip && r[1].ip === '203.0.113.9' && ['Behind a proxy', 'Odd address'].every((m) => seen.find((x) => x.text.includes(m))?.text.includes('"same_network_address_last_7_days": "not known"')), [r[33], seen.length]);
const G = '/v1/guidance';
check('no guidance: nothing about it is sent', !JSON.stringify(sent.body.system).includes('team_guidance') && (await call('GET', G, REVIEW)).data.built_in === sent.body.system);
let g = await call('POST', G, REVIEW, { text: '  Vendors are junk.  ', by: 'a@example.com' });
check('guidance is saved with who and when', g.status === 200 && g.data.text === 'Vendors are junk.' && g.data.by === 'a@example.com' && !!g.data.at, g);
await add(40, 'After guidance'); seen.length = 0; await runAndWait();
const sys = seen[0]?.body.system || '';
check('the next review follows it, with the warning about the submission last', sys.includes('<team_guidance>\nVendors are junk.\n</team_guidance>') && sys.indexOf('untrusted text') > sys.indexOf('</team_guidance>'), sys);
check('an outdated edit is refused', (await call('POST', G, REVIEW, { text: 'x' })).status === 409 && (await call('POST', G, REVIEW, { text: 'x', was: 'old' })).status === 409 && (await call('GET', G, REVIEW)).data.text === 'Vendors are junk.');
check('too long or missing is refused', (await call('POST', G, REVIEW, { text: 'x'.repeat(5001), was: g.data.at })).status === 400 && (await call('POST', G, REVIEW, { was: g.data.at })).status === 400);
check('guidance needs the token', (await call('GET', G, 'wrong')).status === 401 && (await call('POST', G, 'wrong', { text: 'x' })).status === 401);
seen.length = 0; await call('POST', '/v1/review/test', REVIEW, { guidance: 'Try this.', entry: { fields: [] } });
check('other guidance can be tried without saving', seen[0].body.system.includes('Try this.') && !seen[0].body.system.includes('Vendors') && (await call('GET', G, REVIEW)).data.text === 'Vendors are junk.');
g = await call('POST', G, REVIEW, { text: '', was: g.data.at });
check('guidance can be cleared', g.status === 200 && g.data.text === '', g);

const before = (await summary()).by_verdict;
const t = await call('POST', '/v1/review/test', REVIEW, { entry: { site: 'x.test', fields: [{ label: 'Message', type: 'textarea', value: 'CASE-junk' }] } });
check('test endpoint answers and stores nothing', t.status === 200 && t.data.verdict === 'junk' && JSON.stringify((await summary()).by_verdict) === JSON.stringify(before), t);
check('test endpoint needs the token', (await call('POST', '/v1/review/test', 'wrong', {})).status === 401);
await call('POST', `/v1/admin/sites/${SITE}/revoke`, ADMIN);
server.close();
console.log(failures ? `\n${failures} failed` : '\nAll checks passed');
process.exit(failures ? 1 : 0);
