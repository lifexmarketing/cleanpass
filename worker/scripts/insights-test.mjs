/** Checks the Insights numbers on an in-memory database; needs nothing running. Run: node scripts/insights-test.mjs */
import { DatabaseSync } from 'node:sqlite';
import { readFileSync } from 'node:fs';
import { insights, dismiss, caughtBy } from '../src/insights.js';

const read = (f) => readFileSync(new URL(`../${f}`, import.meta.url), 'utf8');
const db = new DatabaseSync(':memory:');
db.exec(read('schema.sql'));
const env = { DB: { prepare: (sql) => ({ sql, bind: (...v) => ({ run: async () => db.prepare(sql.replace(/\?\d/g, (m) => `:p${m[1]}`)).run(Object.fromEntries(v.map((x, i) => [`p${i + 1}`, x]))) }) }), batch: async (l) => l.map(({ sql }) => ({ results: db.prepare(sql).all() })) } };
let failures = 0;
const check = (name, ok, got) => { console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${ok ? '' : ` ${JSON.stringify(got)}`}`); if (!ok) failures++; };

const note = (by, text = 'This entry has been marked as spam.') => ({ by, text });
check('a filter is read from its note', caughtBy([note('CleanTalk')]) === '["CleanTalk"]');
check('two filters, each once', caughtBy([note('Honeypot Spam Filter', 'This entry has been flagged as spam. Reason: x'), note('CleanTalk'), note('CleanTalk')]) === '["CleanTalk","Gravity Forms honeypot"]');
check('an unfamiliar Gravity Forms filter keeps its name', caughtBy([note('Acme Spam Filter')]) === '["Acme"]');
check("a person's note is not a filter", caughtBy([note('Pat')]) === null);
check('other notes from a filter are ignored', caughtBy([note('CleanTalk', 'Checked')]) === null && caughtBy([]) === null);

let id = 0;
function add(site, tools, initial, gf, verdict, more = {}) {
  const row = { site, entry_id: ++id, form_id: 1, submitted_at: `2026-01-01T00:00:${String(id).padStart(2, '0')}Z`, received_at: 'x', updated_at: 'x', spam_tools: JSON.stringify(tools), initial_status: initial, gf_status: gf, verdict, ...more };
  db.prepare(`INSERT INTO entries (${Object.keys(row)}) VALUES (${Object.keys(row).map(() => '?')})`).run(...Object.values(row));
  return id;
}
const CT = { caught_by: '["CleanTalk"]' };
const A = ['akismet', 'gf-akismet-addon'];
add('a.test', A, 'active', 'active', 'lead');
add('b.test', ['akismet'], 'spam', 'spam', 'junk', { caught_by: '["Akismet"]' });          // same setup as a.test
const both = ['cleantalk', 'breakwater'];
const rescued = add('c.test', both, 'spam', 'active', 'junk', { ...CT, rescued_at: 'x' }); // a person beats Claude
const marked = add('c.test', both, 'active', 'spam', 'lead');                              // so does marking it spam
const guessed = add('c.test', ['breakwater', 'cleantalk'], 'active', 'active', 'lead', CT); // its note says it was caught
add('c.test', both, 'spam', 'spam', 'lead', { ...CT, settled_status: 'spam' });            // left in spam: junk
const claude = add('c.test', both, 'spam', 'spam', 'lead', CT);                            // nobody decided: Claude's word
add('c.test', both, 'active', 'active', 'junk', { settled_status: 'active' });             // kept: a lead
add('c.test', both, 'active', 'active', 'unsure');
add('c.test', both, 'active', 'active', 'pending');
add('c.test', both, 'spam', 'deleted', 'lead', CT);                                        // counted, not listed
const r = await insights(env);
const S = (t) => r.setups.find((s) => s.tools.join() === t);
check('Akismet and its add-on are one setup', r.setups.length === 2 && S('akismet')?.sites.join() === 'a.test,b.test' && S('akismet').leads === 1 && S('akismet').junk_caught === 1, r.setups);
const c = S('breakwater,cleantalk');
check('leads: a person first, then Claude', c.leads === 5 && c.leads_caught === 4, c);
check('junk: a person first, then Claude', c.junk === 2 && c.junk_caught === 1, c);
check('unsure and unreviewed count for neither', c.undecided === 2, c);
const f = r.filters.find((x) => x.name === 'CleanTalk');
check('catches are credited to the filter', f.leads === 4 && f.junk === 1 && f.undecided === 0 && f.sites.join() === 'c.test', f);
check('mistakes are listed newest first, without deleted ones', r.wrong.map((w) => w.id).join() === [claude, guessed, marked, rescued].join(), r.wrong);
check('and say who decided', !r.wrong[0].by_person && r.wrong[3].by_person && r.wrong[3].caught_by.join() === 'CleanTalk', r.wrong);
db.exec('DELETE FROM entries');
const none = await insights(env);
check('no entries, no numbers', !none.setups.length && !none.filters.length && !none.wrong.length);

// Suggestions: only with clear evidence, one per site, under the current filters
const site = (name, tools) => db.prepare("INSERT OR REPLACE INTO sites (site, spam_tools) VALUES (?, ?)").run(name, JSON.stringify(tools));
const many = (n, ...a) => { for (let i = 0; i < n; i++) add(...a); };
const on = (day, domain, more = {}) => ({ submitted_at: `2026-01-${day}T00:00:00Z`, email_domain: domain, ...more });
const ask = async () => (await insights(env)).suggestions.map((s) => `${s.key} ${s.n}/${s.of}`).join('; ');
const reset = () => db.exec('DELETE FROM entries; DELETE FROM sites; DELETE FROM dismissed');
const WA = ['wp-armour'];
site('w.test', WA); many(4, 'w.test', WA, 'active', 'spam', 'junk');
check('four missed: nothing yet', (await ask()) === '', await ask());
add('w.test', WA, 'active', 'active', 'junk');
check('five missed by a bot trap: add a filter', (await ask()) === 'add_filter|w.test|wp-armour 5/5', await ask());
many(6, 'w.test', WA, 'spam', 'spam', 'junk');
check('most junk is caught: no suggestion', (await ask()) === '', await ask());
db.exec("DELETE FROM entries WHERE initial_status = 'spam'"); site('w.test', [...WA, 'cleantalk']);
check('filters changed: old entries stop counting', (await ask()) === '', await ask());
many(5, 'w.test', ['cleantalk', 'wp-armour'], 'active', 'spam', 'junk');
check('missed by a filter that reads messages: tighten it', (await ask()) === 'tighten|w.test|cleantalk,wp-armour 5/5', await ask());
db.exec("UPDATE sites SET revoked_at = 'x'"); check('sites turned off get none', (await ask()) === '');
reset(); site('l.test', both);
many(2, 'l.test', both, 'spam', 'active', 'lead', { ...CT, rescued_at: 'x', form_title: 'Quote' }); check('two lost leads: nothing yet', (await ask()) === '');
add('l.test', both, 'spam', 'active', 'lead', { ...CT, rescued_at: 'x', form_title: 'Quote' }); many(5, 'l.test', both, 'active', 'spam', 'junk');
check('three lost leads come before missed junk', (await ask()) === 'loosen|l.test|CleanTalk 3/3' && (await insights(env)).suggestions[0].form === 'Quote', await ask());
check('unknown suggestions cannot be dismissed', (await dismiss(env, 'loosen|l.test|Akismet', 'a')) === false);
check('dismissed: the next one shows', (await dismiss(env, 'loosen|l.test|CleanTalk', 'a')) && (await ask()) === 'tighten|l.test|breakwater,cleantalk 5/5' && (await insights(env)).dismissed === 1, await ask());
many(2, 'l.test', both, 'spam', 'active', 'lead', { ...CT, rescued_at: 'x' }); check('a little more: still hidden', (await ask()).startsWith('tighten'));
add('l.test', both, 'spam', 'active', 'lead', { ...CT, rescued_at: 'x' }); check('twice as much: back again', (await ask()) === 'loosen|l.test|CleanTalk 6/6', await ask());
many(30, 'l.test', both, 'spam', 'spam', 'junk', CT); check('a filter that is mostly right is left alone', !(await ask()).includes('loosen'), await ask());
reset(); site('s.test', both);
add('s.test', both, 'active', 'spam', 'junk', on('02', 'pitch.example')); add('s.test', both, 'active', 'spam', 'junk', on('02', 'pitch.example'));
check('same company, same day: nothing yet', (await ask()) === '');
add('s.test', both, 'active', 'spam', 'junk', on('05', 'pitch.example')); check('on another day: block it', (await ask()) === 'block|s.test|pitch.example 3/null', await ask());
add('s.test', both, 'active', 'active', 'lead', on('06', 'pitch.example')); check('unless a real lead came from there', (await ask()) === '');
reset(); site('s.test', both);
for (const d of ['02', '05']) { add('s.test', both, 'active', 'spam', 'junk', on(d, 'gmail.com')); add('s.test', both, 'active', 'spam', 'junk', on(d, 's.test')); }
check('never block a mail provider or the site itself', (await ask()) === '', await ask());
for (const d of ['02', '05']) add('s.test', both, 'spam', 'active', 'lead', on(d, 'customer.example', { ...CT, rescued_at: 'x' }));
check('a caught customer who keeps writing: allow them', (await ask()) === 'allow|s.test|customer.example 2/null', await ask());

// The one-time change gives stored entries the same answer as new ones.
const old = new DatabaseSync(':memory:');
old.exec(read('schema.sql').replace(/^\s*caught_by .*\n/m, ''));
const lists = [[note('CleanTalk'), note('Honeypot Spam Filter', 'This entry has been flagged as spam. Reason: x')], [note('Breakwater', 'This entry has been flagged as spam. Reason: 1 link')], [note('Pat')], [note('Zapier', 'ok')], []];
lists.forEach((l, i) => old.prepare("INSERT INTO entries (site, entry_id, form_id, submitted_at, received_at, updated_at, initial_status, gf_status, notes_json) VALUES ('a', ?, 1, 'x', 'x', 'x', 'spam', 'spam', ?)").run(i + 1, JSON.stringify(l)));
old.exec(read('add-caught-by.sql'));
const got = old.prepare('SELECT caught_by FROM entries ORDER BY entry_id').all().map((x) => x.caught_by);
check('stored entries get the same answer', JSON.stringify(got) === JSON.stringify(lists.map(caughtBy)), got);
console.log(failures ? `\n${failures} failed` : '\nAll checks passed');
process.exit(failures ? 1 : 0);
