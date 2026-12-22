/**
 * A test of Claude's judgement on past entries. Sites send a sample, Claude reviews it with nothing that shows
 * what a person decided, and a person answers each entry before seeing the verdict. It lives in its own tables,
 * so nothing here reaches the dashboard's lists or the daily report.
 */
import { pageOnly, fromAd } from './trim.js';

const DAY = 86400 * 1000;
const NOTE_WINDOW = 10 * 60 * 1000; // filters write their notes while the form is being submitted
const now = () => new Date().toISOString();
export const reviewModel = (env) => env.REVIEW_MODEL || 'claude-haiku-5-5';

// Mixed up but the same every time, so the order gives nothing away and a person can stop and come back.
const SHUFFLED = '(t.id * 7919) % 1009, t.id';
// ?1 is the model.
const WITH_VERDICT = `SELECT t.*, v.verdict, v.reason AS verdict_reason, v.at AS verdict_at, COALESCE(v.attempts, 0) AS attempts
  FROM test_entries t LEFT JOIN test_verdicts v ON v.test_id = t.id AND v.model = ?1`;

const parse = (s) => { try { return JSON.parse(s) ?? []; } catch { return []; } };
function hydrate({ fields_json, notes_json, later_notes_json, spam_tools, ...row }) {
  return { ...row, fields: parse(fields_json), notes: parse(notes_json), later_notes: parse(later_notes_json), spam_tools: parse(spam_tools) };
}

/** Whether a note was written by the site itself during submission. Anything else could reveal a person's decision. */
function fromSubmission(note, submittedAt) {
  const gap = Date.parse(`${String(note?.date || '').replace(' ', 'T')}Z`) - Date.parse(submittedAt);
  return !note?.person && gap >= -60_000 && gap <= NOTE_WINDOW;
}

export async function addTestEntries({ site, body }, env, cleanEntry) {
  const rows = (Array.isArray(body.entries) ? body.entries : []).slice(0, 20).map((raw) => {
    const notes = Array.isArray(raw?.notes) ? raw.notes : [];
    const early = cleanEntry({ ...raw, notes: notes.filter((n) => fromSubmission(n, raw.submitted_at)) });
    const later = cleanEntry({ ...raw, notes: notes.filter((n) => !fromSubmission(n, raw.submitted_at)) }).notes;
    const { e } = early;
    const text = (v, max) => (v == null ? null : String(v).slice(0, max));
    // Sending the sample again updates where entries ended up and keeps verdicts and answers.
    return env.DB.prepare(
      `INSERT INTO test_entries (site, entry_id, form_id, form_title, submitted_at, received_at, source_url, from_ad, ip,
         fields_json, notes_json, later_notes_json, spam_tools, admin_url, initial_status, gf_status)
       VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8, ?9, ?10, ?11, ?12, ?13, ?14, ?15, ?16)
       ON CONFLICT (site, entry_id) DO UPDATE SET gf_status = excluded.gf_status, later_notes_json = excluded.later_notes_json`
    ).bind(site, early.entryId, early.formId, text(e.form_title, 300), text(e.submitted_at, 40), now(), text(pageOnly(e.source_url), 2000),
      fromAd(e, early.sent) ? 1 : 0, text(e.ip, 64), JSON.stringify(early.fields), JSON.stringify(early.notes), JSON.stringify(later),
      JSON.stringify(early.tools), text(e.admin_url, 1000), early.known ? early.initial : null, early.status);
  });
  if (rows.length) await env.DB.batch(rows);
  return { ok: true, stored: rows.length };
}

/* ------------------------------------------------------------ Claude's side */

export async function waitingTests(env, limit) {
  const { results } = await env.DB.prepare(`${WITH_VERDICT} WHERE v.verdict IS NULL ORDER BY attempts, ${SHUFFLED} LIMIT ?2`)
    .bind(reviewModel(env), limit).all();
  // Only what may be shown to Claude goes on from here.
  return results.map(hydrate).map(({ id, site, form_title, source_url, from_ad, submitted_at, initial_status, ip, fields, notes, spam_tools }) =>
    ({ id, site, form_title, source_url, from_ad, submitted_at, initial_status, ip, fields, notes, spam_tools }));
}

/** How often the address had been seen by then, within the sample. */
export async function testRepeats(env, e) {
  const at = Date.parse(e.submitted_at);
  if (!e.ip || !at) return {};
  return env.DB.prepare('SELECT COUNT(*) AS entries, COUNT(DISTINCT site) AS sites FROM test_entries WHERE ip = ?1 AND submitted_at >= ?2 AND submitted_at <= ?3')
    .bind(e.ip, new Date(at - 7 * DAY).toISOString(), e.submitted_at).first();
}

export function saveTestVerdict(env, id, r) {
  return env.DB.prepare(
    `INSERT INTO test_verdicts (test_id, model, verdict, reason, at) SELECT id, ?2, ?3, ?4, ?5 FROM test_entries WHERE id = ?1
     ON CONFLICT (test_id, model) DO UPDATE SET verdict = excluded.verdict, reason = excluded.reason, at = excluded.at
       WHERE test_verdicts.verdict IS NULL` // the first verdict stands if the timer and the page overlap
  ).bind(id, r.model, r.verdict, r.reason, now()).run();
}

export function countTestAttempt(env, id, max) {
  return env.DB.prepare(
    `INSERT INTO test_verdicts (test_id, model, attempts) SELECT id, ?2, 1 FROM test_entries WHERE id = ?1
     ON CONFLICT (test_id, model) DO UPDATE SET attempts = attempts + 1,
       verdict = CASE WHEN attempts + 1 >= ?3 THEN 'unsure' ELSE verdict END,
       reason = CASE WHEN attempts + 1 >= ?3 THEN 'Claude could not review this one.' ELSE reason END`
  ).bind(id, reviewModel(env), max).run();
}

/* ---------------------------------------------------------- the person's side */

/** Before answering, only the entry itself: no verdict, no filter decision, no sign of what anyone did with it. */
function blind(row) {
  const { id, site, form_title, source_url, submitted_at, from_ad, fields } = row;
  return { id, site, form_title, source_url, submitted_at, from_ad, fields, answer: null };
}

export async function progress(env) {
  const r = await env.DB.prepare(
    `SELECT COUNT(*) AS total, COUNT(v.verdict) AS reviewed, COUNT(t.answer) AS answered
     FROM test_entries t LEFT JOIN test_verdicts v ON v.test_id = t.id AND v.model = ?1`
  ).bind(reviewModel(env)).first();
  return { ...r, model: reviewModel(env) };
}

export async function nextTest(env) {
  const row = await env.DB.prepare(`${WITH_VERDICT} WHERE v.verdict IS NOT NULL AND t.answer IS NULL ORDER BY ${SHUFFLED} LIMIT 1`)
    .bind(reviewModel(env)).first();
  return { entry: row ? blind(hydrate(row)) : null, progress: await progress(env) };
}

export async function getTest(id, env) {
  const row = await env.DB.prepare(`${WITH_VERDICT} WHERE t.id = ?2`).bind(reviewModel(env), id).first();
  if (!row) return null;
  const e = hydrate(row);
  return { entry: e.answer ? e : blind(e), progress: await progress(env) };
}

export async function answerTest(id, answer, by, env) {
  await env.DB.prepare('UPDATE test_entries SET answer = ?2, answered_by = ?3, answered_at = ?4 WHERE id = ?1').bind(id, answer, by, now()).run();
  return getTest(id, env);
}

/** The scorecard: answers against verdicts, and every entry where they differ. */
export async function testSummary(env) {
  const model = reviewModel(env);
  const [p, sites, grid, differ] = await Promise.all([
    progress(env),
    env.DB.prepare('SELECT site, COUNT(*) AS total, COUNT(answer) AS answered FROM test_entries GROUP BY site ORDER BY site').all(),
    env.DB.prepare(`SELECT t.answer, v.verdict, COUNT(*) AS n FROM test_entries t JOIN test_verdicts v ON v.test_id = t.id AND v.model = ?1
       WHERE t.answer IS NOT NULL AND v.verdict IS NOT NULL GROUP BY t.answer, v.verdict`).bind(model).all(),
    env.DB.prepare(`${WITH_VERDICT} WHERE t.answer IS NOT NULL AND v.verdict IS NOT NULL AND t.answer != v.verdict
       ORDER BY CASE WHEN t.answer = 'lead' AND v.verdict = 'junk' THEN 0 WHEN t.answer = 'junk' AND v.verdict = 'lead' THEN 1 ELSE 2 END, t.id`).bind(model).all(),
  ]);
  return { progress: p, sites: sites.results, grid: grid.results, differ: differ.results.map(hydrate) };
}

export async function clearTest(env) {
  await env.DB.batch([env.DB.prepare('DELETE FROM test_verdicts'), env.DB.prepare('DELETE FROM test_entries')]);
  return { ok: true };
}

/** Removes matching test entries with their verdicts. `where` is always written in this code, never taken from a request. */
export async function purgeTest(env, where, values) {
  await env.DB.batch([
    env.DB.prepare(`DELETE FROM test_verdicts WHERE test_id IN (SELECT id FROM test_entries WHERE ${where})`).bind(...values),
    env.DB.prepare(`DELETE FROM test_entries WHERE ${where}`).bind(...values),
  ]);
}
