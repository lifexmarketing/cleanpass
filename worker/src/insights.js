/**
 * Insights: how well the spam filters sort real leads from junk, over the entries CleanPass still holds.
 * Sites often run several filters at once, so what got through can only be judged per combination ("setup").
 * What was caught can be credited to a filter, because filters sign the entry's notes.
 */
const KNOWN = { cleantalk: 'CleanTalk', breakwater: 'Breakwater', akismet: 'Akismet', honeypot: 'Gravity Forms honeypot', recaptcha: 'reCAPTCHA', turnstile: 'Turnstile', 'zero spam': 'Zero Spam' };

/** The filters whose notes say they flagged the entry, as a JSON list, or null. Kept when the notes are erased. */
export function caughtBy(notes) {
  const names = notes
    .filter((n) => /\b(flagged|marked) as spam\b/i.test(n.text || ''))
    .map((n) => {
      const by = String(n.by || '').trim();
      const name = by.replace(/ spam filter$/i, '');
      return KNOWN[name.toLowerCase()] || (name !== by ? name : null); // anything else is a person's note
    })
    .filter(Boolean);
  return names.length ? JSON.stringify([...new Set(names)].sort()) : null;
}

const FLAGGED = "(initial_status = 'spam' OR caught_by IS NOT NULL)";
// A person's decision counts first, then Claude's verdict. Unsure and unreviewed entries count for neither side.
const BY_PERSON = `CASE
  WHEN gf_status = 'spam' AND (NOT ${FLAGGED} OR rescued_at IS NOT NULL OR settled_status = 'spam') THEN 'junk'
  WHEN gf_status = 'active' AND (${FLAGGED} OR rescued_at IS NOT NULL OR settled_status = 'active') THEN 'lead' END`;
const JUDGED = `SELECT *, ${FLAGGED} AS flagged, ${BY_PERSON} AS person,
  COALESCE(${BY_PERSON}, CASE WHEN verdict IN ('lead', 'junk') THEN verdict END) AS truth FROM entries`;

const parse = (s) => { try { const v = JSON.parse(s); return Array.isArray(v) ? v : []; } catch { return []; } };

export async function insights(env) {
  const [groups, wrong] = await env.DB.batch([
    env.DB.prepare(`SELECT site, spam_tools, caught_by, flagged, truth, COUNT(*) AS n FROM (${JUDGED}) GROUP BY 1, 2, 3, 4, 5`),
    env.DB.prepare(
      `SELECT id, site, form_title, submitted_at, caught_by, truth, person IS NOT NULL AS by_person FROM (${JUDGED})
       WHERE gf_status != 'deleted' AND ((flagged AND truth = 'lead') OR (NOT flagged AND truth = 'junk'))
       ORDER BY submitted_at DESC LIMIT 30`),
  ]);
  const setups = new Map();
  const filters = new Map();
  const at = (map, key, start) => map.get(key) || map.set(key, start).get(key);
  for (const g of groups.results) {
    // The add-on and the plugin are both Akismet.
    const tools = [...new Set(parse(g.spam_tools).map((t) => (t === 'gf-akismet-addon' ? 'akismet' : t)))].sort();
    const s = at(setups, tools.join(), { tools, sites: new Set(), leads: 0, leads_caught: 0, junk: 0, junk_caught: 0, undecided: 0 });
    s.sites.add(g.site);
    if (!g.truth) s.undecided += g.n;
    else {
      const kind = g.truth === 'lead' ? 'leads' : 'junk';
      s[kind] += g.n;
      if (g.flagged) s[`${kind}_caught`] += g.n;
    }
    for (const name of parse(g.caught_by)) {
      const f = at(filters, name, { name, sites: new Set(), leads: 0, junk: 0, undecided: 0 });
      f.sites.add(g.site);
      f[g.truth === 'lead' ? 'leads' : g.truth || 'undecided'] += g.n;
    }
  }
  const list = (map, size) => [...map.values()].map((x) => ({ ...x, sites: [...x.sites].sort() })).sort((a, b) => size(b) - size(a));
  return {
    days: Number(env.RETENTION_DAYS || 45),
    setups: list(setups, (s) => s.leads + s.junk),
    filters: list(filters, (f) => f.leads + f.junk + f.undecided),
    wrong: wrong.results.map((w) => ({ ...w, caught_by: parse(w.caught_by), by_person: !!w.by_person })),
  };
}
