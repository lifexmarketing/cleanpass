/**
 * The daily cleanup. WordPress keeps every entry in full, so CleanPass keeps the contents only while somebody
 * may still need them here. What's left of an erased entry is good for counting and for opening the original.
 */
import { purgeTest } from './test-set.js';

// Where Claude disagrees with the site and nobody has decided yet:
//   rescue     in spam, but Claude thinks it could be real
//   challenge  let through by the filter, but Claude thinks it's junk. One a person rescued is never challenged.
const UNSETTLED = "COALESCE(settled_status, '') != gf_status";
export const NEEDS = {
  rescue: `gf_status = 'spam' AND verdict IN ('lead','unsure') AND ${UNSETTLED}`,
  challenge: `gf_status = 'active' AND initial_status = 'active' AND rescued_at IS NULL AND verdict = 'junk' AND ${UNSETTLED}`,
};

export const ERASE = `fields_json = '[]', notes_json = '[]', source_url = NULL, ip = NULL, user_agent = NULL,
  email_domain = NULL, verdict_reason = NULL`;

export async function cleanUp(env, now = Date.now()) {
  const before = (days) => new Date(now - days * 86400 * 1000).toISOString();
  const settled = before(Number(env.SETTLED_DAYS || 7));
  const old = before(Number(env.RETENTION_DAYS || 45));

  const removed = await env.DB.prepare('DELETE FROM entries WHERE received_at < ?1').bind(old).run();
  await purgeTest(env, 'received_at < ?1', [old]);

  // Settled: reviewed, and not waiting for a person. The days count from the last thing that happened to it.
  const erased = await env.DB.prepare(
    `UPDATE entries SET ${ERASE}
     WHERE verdict != 'pending' AND NOT (${NEEDS.rescue}) AND NOT (${NEEDS.challenge})
       AND max(received_at, updated_at, COALESCE(verdict_at, ''), COALESCE(settled_at, '')) < ?1
       AND (fields_json != '[]' OR notes_json != '[]' OR source_url IS NOT NULL OR verdict_reason IS NOT NULL)`
  ).bind(settled).run();

  // Addresses are only compared over the last 7 days, so older ones go even while an entry is undecided.
  for (const table of ['entries', 'test_entries']) {
    await env.DB.prepare(`UPDATE ${table} SET ip = NULL WHERE ip IS NOT NULL AND received_at < ?1`).bind(before(7)).run();
  }
  console.log(`Cleanup: deleted ${removed.meta?.changes ?? '?'}, erased the contents of ${erased.meta?.changes ?? '?'}`);
}
