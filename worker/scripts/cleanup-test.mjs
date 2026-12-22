/** Checks the daily cleanup on an in-memory database; needs nothing running. Run: node scripts/cleanup-test.mjs */
import { DatabaseSync } from 'node:sqlite';
import { readFileSync } from 'node:fs';
import { cleanUp } from '../src/cleanup.js';

const db = new DatabaseSync(':memory:');
db.exec(readFileSync(new URL('../schema.sql', import.meta.url), 'utf8'));
// The part of D1's interface the cleanup uses.
const prepare = (sql) => ({ values: [], bind(...v) { return { ...this, values: v }; }, async run() { return { meta: { changes: Number(db.prepare(sql).run(Object.fromEntries(this.values.map((v, i) => [`?${i + 1}`, v]))).changes) } }; } });
const env = { DB: { prepare, async batch(list) { for (const s of list) await s.run(); } } };

const NOW = Date.parse('2026-06-30T07:17:00Z');
const ago = (days) => new Date(NOW - days * 86400e3).toISOString();
let id = 0;
/** [filter, status, verdict, days since received, and anything else] */
function add(initial, gf, verdict, days, more = {}) {
  const row = { site: 'a.test', entry_id: ++id, form_id: 1, form_title: 'Contact', submitted_at: ago(days), received_at: ago(days), updated_at: ago(days),
    source_url: 'https://a.test/', ip: '203.0.113.9', email_domain: 'x.test', fields_json: '[{"label":"Name","type":"name","value":"Pat"}]', notes_json: '[{"text":"n"}]',
    admin_url: 'https://a.test/wp-admin/', initial_status: initial, gf_status: gf, verdict, verdict_reason: verdict === 'pending' ? null : 'Because',
    verdict_at: verdict === 'pending' ? null : ago(days), ...more };
  db.prepare(`INSERT INTO entries (${Object.keys(row)}) VALUES (${Object.keys(row).map(() => '?')})`).run(...Object.values(row));
  return id;
}
const cases = [
  // name, expected (kept | erased | gone), entry
  ['agreed: real lead that got through', 'erased', add('active', 'active', 'lead', 8)],
  ['agreed: junk kept in spam', 'erased', add('spam', 'spam', 'junk', 8)],
  ['agreed, but only 6 days old', 'kept', add('active', 'active', 'lead', 6)],
  ['not reviewed yet', 'kept', add('active', 'active', 'pending', 30)],
  ['possible lead in spam, undecided', 'kept', add('spam', 'spam', 'lead', 30)],
  ['unsure in spam, undecided', 'kept', add('spam', 'spam', 'unsure', 30)],
  ['possible junk let through, undecided', 'kept', add('active', 'active', 'junk', 30)],
  ['unsure but active, so nobody is asked', 'erased', add('active', 'active', 'unsure', 8)],
  ['left in spam 8 days ago', 'erased', add('spam', 'spam', 'lead', 30, { settled_status: 'spam', settled_at: ago(8) })],
  ['left in spam yesterday', 'kept', add('spam', 'spam', 'lead', 30, { settled_status: 'spam', settled_at: ago(1) })],
  ['kept 8 days ago', 'erased', add('active', 'active', 'junk', 30, { settled_status: 'active', settled_at: ago(8) })],
  ['decision undone by a later change', 'kept', add('spam', 'spam', 'lead', 30, { settled_status: 'active', settled_at: ago(20) })],
  ['rescued 8 days ago', 'erased', add('spam', 'active', 'lead', 30, { rescued_at: ago(8), updated_at: ago(8) })],
  ['rescued yesterday', 'kept', add('spam', 'active', 'lead', 30, { rescued_at: ago(1), updated_at: ago(1) })],
  ['rescued although Claude says junk', 'erased', add('spam', 'active', 'junk', 30, { rescued_at: ago(9), updated_at: ago(9) })],
  ['in the trash', 'erased', add('active', 'trash', 'lead', 8)],
  ['reviewed late', 'kept', add('active', 'active', 'lead', 20, { verdict_at: ago(2) })],
  ['undecided for 46 days', 'gone', add('spam', 'spam', 'lead', 46)],
  ['undecided for 44 days', 'kept', add('spam', 'spam', 'lead', 44)],
];
const T = db.prepare("INSERT INTO test_entries (site, entry_id, form_id, received_at, ip, fields_json, gf_status) VALUES ('a.test', ?, 1, ?, '203.0.113.9', '[1]', 'spam')");
T.run(1, ago(8)); T.run(2, ago(46)); T.run(3, ago(2));
db.exec("INSERT INTO test_verdicts (test_id, model, verdict) VALUES (2, 'm', 'lead')");

let failures = 0;
const check = (name, ok, got) => { console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${ok ? '' : ` ${JSON.stringify(got)}`}`); if (!ok) failures++; };
const all = () => db.prepare('SELECT * FROM entries').all();
const before = new Map(all().map((r) => [r.entry_id, r]));
await cleanUp(env, NOW);
for (const [name, want, n] of cases) {
  const r = db.prepare('SELECT * FROM entries WHERE entry_id = ?').get(n);
  const was = before.get(n);
  const empty = r && r.fields_json === '[]' && r.notes_json === '[]' && r.source_url === null && r.email_domain === null && r.verdict_reason === null && r.ip === null;
  const full = r && r.fields_json !== '[]' && r.notes_json !== '[]' && r.verdict_reason === was.verdict_reason;
  check(`${want}: ${name}`, want === 'gone' ? !r : want === 'erased' ? empty : full, r);
  if (r) {
    const kept = ['site', 'form_title', 'submitted_at', 'verdict', 'initial_status', 'gf_status', 'admin_url', 'updated_at'];
    if (kept.some((k) => r[k] !== was[k])) check(`counts and the WordPress link survive: ${name}`, false, r);
    if ((r.ip === null) !== (was.received_at < ago(7))) check(`address erased after 7 days: ${name}`, false, r);
  }
}
const tests = db.prepare('SELECT entry_id, ip, fields_json FROM test_entries ORDER BY entry_id').all();
check('test entries: addresses go after 7 days, the rest after 45', tests.length === 2 && tests[0].ip === null && tests[0].fields_json === '[1]' && tests[1].ip !== null && !db.prepare('SELECT * FROM test_verdicts').get(), tests);
const once = JSON.stringify(all());
await cleanUp(env, NOW);
check('running it again changes nothing', JSON.stringify(all()) === once);
console.log(failures ? `\n${failures} failed` : '\nAll checks passed');
process.exit(failures ? 1 : 0);
