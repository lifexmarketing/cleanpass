/**
 * Data minimization. WordPress keeps every entry in full, so CleanPass stores only what helps judge an entry
 * and recognize it, and Claude gets facts about the contact details instead of the details themselves.
 */

// Never stored, whatever an older plugin sends: ad tracking, uploads, signatures, and anything secret.
const DROP_FIELDS = ['hidden', 'fileupload', 'post_image', 'signature', 'password', 'creditcard', 'stripe_creditcard',
  'square_creditcard', 'paypal_creditcard', 'captcha', 'honeypot', 'html', 'section', 'page'];
const DROP_NOTES = ['notification']; // these only list who was emailed
const AD_CLICK = /^(gclid|gbraid|wbraid|msclkid)$/i;
const AD_CLICK_URL = /[?&](gclid|gbraid|wbraid|msclkid)=[^&#]/i;

export const keepField = (f) => !DROP_FIELDS.includes(f.type) && !AD_CLICK.test(f.label.trim());
export const keepNote = (n) => !DROP_NOTES.includes(n.type);
/** The page without its query string, which is mostly ad and email tracking. */
export const pageOnly = (url) => (url == null ? url : String(url).split(/[?#]/)[0]);
/** Whether an ad click brought them. Newer plugins say so; for older ones, look before the evidence is dropped. */
export function fromAd(e, fields) {
  return e.from_ad === true || AD_CLICK_URL.test(String(e.source_url || ''))
    || fields.some((f) => AD_CLICK.test(f.label.trim()) && f.value.trim() !== '');
}

/* ----------------------------------------------------------- what Claude sees */

const EMAIL = /[^\s@<>()[\]",;:/]+@[^\s@<>()[\]",;:]+\.[a-z]{2,}/gi;
const PHONE = /(?<![\w$])(?:(?:\+?1[ \u00a0.-]?)?\(?\d{3}\)?[ \u00a0.-]{0,2}\d{3}[ \u00a0.-]?\d{4}|\+\d[\d \u00a0().-]{7,}\d)(?!\w)/g;
const IP = /\b\d{1,3}(?:\.\d{1,3}){3}\b|\b(?:[0-9a-f]{1,4}:){4,7}[0-9a-f]{1,4}\b/gi;
const LINK = /((?:https?:\/\/|www\.)[^\s<>"]+)/i;

/** Hides contact details inside free text. Links stay, because where they point says a lot, minus their tracking. */
export function mask(text) {
  return String(text ?? '').split(LINK).map((part, i) => (i % 2
    ? pageOnly(part).replace(EMAIL, '[email]')
    : part.replace(EMAIL, '[email]').replace(IP, '[network address]').replace(PHONE, '[phone]'))).join('');
}

const letters = (s) => s.normalize('NFD').toLowerCase().replace(/[^a-z]/g, '');

export function emailFacts(value, name) {
  const m = String(value).trim().match(/^([^\s@]+)@([^\s@,]+\.[^\s@,]+)/);
  if (!m) return { valid: false };
  const local = m[1].split('+')[0];
  const plain = letters(local);
  const words = String(name || '').split(/[\s,.-]+/).map(letters).filter(Boolean);
  const first = words[0] || '';
  const last = words.length > 1 ? words[words.length - 1] : '';
  const matches = words.some((w) => w.length >= 3 && plain.includes(w))
    || (!!last && (plain === first[0] + last[0] || plain === first + last[0]));
  // No vowels to speak of, a long run of consonants, or letters and digits shuffled together.
  const random = (plain.length >= 6 && (plain.match(/[aeiouy]/g) || []).length / plain.length < 0.17)
    || /[^aeiouy]{6,}/.test(plain)
    || (local.match(/[a-z]\d|\d[a-z]/gi) || []).length >= 4;
  return { valid: true, domain: m[2].toLowerCase(), matches_name: words.length ? matches : null, looks_random: random && !matches };
}

export function phoneFacts(value) {
  const text = String(value).trim();
  let d = text.replace(/\D/g, '');
  if (text.startsWith('+') && d[0] !== '1') {
    const code = d.match(/^(7|2[07]|3[0-469]|4[013-9]|5[1-8]|6[0-6]|8[1246]|9[0-58]|\d{3})/);
    return { plausible: d.length >= 8 && d.length <= 15, country_code: code ? `+${code[1]}` : null };
  }
  if (d.length === 11 && d[0] === '1') d = d.slice(1);
  if (d.length !== 10) return { plausible: false, note: `${d.length} digits, not a US or Canada number` };
  const real = /^[2-9](?!11)\d{2}[2-9]\d{6}$/.test(d) && !/^(\d)\1{9}$/.test(d) && !/^\d{3}55501/.test(d);
  return { plausible: real, country_code: '+1', area_code: d.slice(0, 3) };
}

/** Which kind of contact detail a field holds. Some forms ask for these in plain text fields. */
function kind(f) {
  if (['email', 'phone', 'address', 'name'].includes(f.type)) return f.type;
  if (f.type !== 'text') return '';
  if (/e-?mail/i.test(f.label)) return 'email';
  if (/\b(phone|mobile|cell|telephone)\b/i.test(f.label)) return 'phone';
  if (/\b(address|street)\b/i.test(f.label)) return 'address';
  return '';
}

export function fieldsForClaude(fields) {
  const name = fields.filter((f) => f.type === 'name' || (f.type === 'text' && /\bname\b/i.test(f.label) && !/company|business/i.test(f.label)))
    .map((f) => f.value).join(' ');
  return fields.map((f) => {
    const out = { label: f.label, type: f.type };
    switch (kind(f)) {
      case 'email': return { ...out, summary: emailFacts(f.value, name) };
      case 'phone': return { ...out, summary: phoneFacts(f.value) };
      case 'address': {
        const p = f.place || {};
        return { ...out, summary: f.place
          ? { town: p.town || null, state: p.state || null, country: p.country || null, street_address_given: !!p.street }
          : { given: true } };
      }
      default: return { ...out, value: mask(f.value) };
    }
  });
}
