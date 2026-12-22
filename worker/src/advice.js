/**
 * Site-specific suggestions for the Insights page: one change worth making, only when the entries clearly show it.
 * Only entries made under the site's current filters count, so a suggestion goes away once its filters change.
 */
const READS_MESSAGES = ['akismet', 'breakwater', 'cleantalk']; // the rest only tell people from bots
const FREE_MAIL = /^(gmail|googlemail|yahoo|ymail|rocketmail|hotmail|outlook|live|msn|aol|icloud|me|mac|proton|protonmail|pm|gmx|zoho|mail|comcast|verizon|att|sbcglobal|bellsouth|cox|charter|frontier|frontiernet|windstream|earthlink|juno|ptd|epix|dejazzd)\.[a-z.]+$/;
const MISSED = 5; // junk let through before a site's filters are called too weak
const LOST = 3; // real leads one filter caught before it's called too strict

const list = (s) => { try { const v = JSON.parse(s); return Array.isArray(v) ? v : []; } catch { return []; } };
/** The add-on and the plugin are both Akismet. */
export const toolsOf = (s) => [...new Set(list(s).map((t) => (t === 'gf-akismet-addon' ? 'akismet' : t)))].sort();

/** entries: judged ones, newest first. Returns every suggestion the numbers support, the most useful first for each site. */
export function advise(sites, entries) {
  const found = [];
  for (const { site, spam_tools } of sites) {
    const tools = toolsOf(spam_tools);
    const mine = entries.filter((e) => e.site === site && toolsOf(e.spam_tools).join() === tools.join());
    const junk = mine.filter((e) => e.truth === 'junk');
    const missed = junk.filter((e) => !e.flagged);
    const lost = mine.filter((e) => e.truth === 'lead' && e.flagged);
    const suggest = (kind, why, of, more = {}) => found.push({
      key: [kind, site, more.filter || more.domain || tools.join()].join('|'),
      kind, site, tools, n: why.length, of, ids: why.slice(0, 3).map((e) => ({ id: e.id, at: e.submitted_at })), ...more,
    });
    // Companies that wrote in on more than one day. The opposite kind of entry from the same company rules it out.
    const repeats = (from, against) => [...new Set(from.map((e) => e.email_domain))].filter((d) => d && !FREE_MAIL.test(d) && d !== site
      && !against.some((e) => e.email_domain === d) && new Set(from.filter((e) => e.email_domain === d).map((e) => String(e.submitted_at).slice(0, 10))).size > 1);

    // A lost lead costs more than junk in an inbox, so filters that are too strict come first.
    for (const filter of new Set(lost.flatMap((e) => list(e.caught_by)))) {
      const by = (e) => list(e.caught_by).includes(filter);
      const wrong = lost.filter(by);
      const all = wrong.length + junk.filter(by).length;
      if (wrong.length < LOST || wrong.length / all < 0.2) continue;
      const forms = [...new Set(wrong.map((e) => e.form_title))];
      suggest('loosen', wrong, all, { filter, form: forms.length === 1 ? forms[0] : null });
    }
    if (tools.includes('cleantalk')) {
      const caught = lost.filter((e) => list(e.caught_by).includes('CleanTalk'));
      for (const domain of repeats(caught, junk)) suggest('allow', caught.filter((e) => e.email_domain === domain), null, { domain });
    }
    if (missed.length >= MISSED && missed.length / junk.length >= 0.5) {
      suggest(tools.some((t) => READS_MESSAGES.includes(t)) ? 'tighten' : 'add_filter', missed, junk.length);
    }
    if (tools.includes('cleantalk')) {
      for (const domain of repeats(missed, mine.filter((e) => e.truth === 'lead'))) suggest('block', missed.filter((e) => e.email_domain === domain), null, { domain });
    }
  }
  return found;
}

/** One per site. A dismissed one stays away until there's twice as much behind it. */
export function choose(found, dismissed) {
  const at = new Map(dismissed.map((d) => [d.key, d.n]));
  const hidden = found.filter((s) => at.has(s.key) && s.n < at.get(s.key) * 2);
  const shown = new Map();
  for (const s of found) if (!hidden.includes(s) && !shown.has(s.site)) shown.set(s.site, s);
  return { suggestions: [...shown.values()].sort((a, b) => b.n - a.n), dismissed: hidden.length };
}
