/** Checks the trimming rules on their own; needs nothing running. Run: node scripts/trim-test.mjs */
import { mask, emailFacts, phoneFacts, fieldsForClaude, fromAd, pageOnly } from '../src/trim.js';

let failures = 0;
const check = (name, ok, got) => { console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${ok ? '' : ` ${JSON.stringify(got)}`}`); if (!ok) failures++; };
const is = (name, got, want) => check(name, JSON.stringify(got) === JSON.stringify(want), got);

is('masks an email', mask('Write to jo.lee+x@mail.example.com, thanks'), 'Write to [email], thanks');
for (const p of ['585-555-1234', '(585) 555-1234', '585.555.1234', '5855551234', '+1 585 555 1234', '1-585-555-1234', '+44 20 7946 0958'])
  is(`masks ${p}`, mask(`Call ${p} please`), 'Call [phone] please');
for (const t of ['Budget is $10000 - 15000', 'A 12x16 deck, 200-1000 sq ft', 'On 2026-12-22 at 10:00', 'Zip 14580-1234', 'Built in 1985, 2 floors', '$5855551234'])
  is(`leaves "${t}"`, mask(t), t);
is('keeps links, drops tracking', mask('See https://spam.example/buy/12345678901?id=9&e=a@b.com now'), 'See https://spam.example/buy/12345678901 now');
is('masks an email inside a link', mask('www.x.example/u/jo@mail.example'), 'www.x.example/u/[email]');
is('masks addresses in filter notes', mask('Blocked 203.0.113.9 and 2001:db8:1:2:3:4:5:6'), 'Blocked [network address] and [network address]');
is('page loses its query', pageOnly('https://a.test/contact/?gclid=x#top'), 'https://a.test/contact/');

const m = (e, n) => { const f = emailFacts(e, n); return [f.matches_name, f.looks_random]; };
is('email: domain and match', emailFacts('Dana.Whitfield@Gmail.com', 'Dana Whitfield'), { valid: true, domain: 'gmail.com', matches_name: true, looks_random: false });
is('email: initial and surname', m('dwhitfield@x.test', 'Dana Whitfield'), [true, false]);
is('email: initials', m('dw@x.test', 'Dana Whitfield'), [true, false]);
is('email: accents', m('jose@x.test', 'José Núñez'), [true, false]);
is('email: ordinary mismatch', m('deckfan@x.test', 'Dana Whitfield'), [false, false]);
is('email: random', m('xkqzvbtrw@x.test', 'Dana Whitfield'), [false, true]);
is('email: shuffled digits', m('a8f3k2p9d@x.test', 'Dana Whitfield'), [false, true]);
is('email: hard-to-spell real name', m('schwartzkpf@x.test', 'Al Schwartzkpf'), [true, false]);
is('email: no name to compare', m('dana@x.test', ''), [null, false]);
is('email: not an address', emailFacts('none', 'Dana'), { valid: false });

is('phone: US', phoneFacts('(585) 234-5678'), { plausible: true, country_code: '+1', area_code: '585' });
is('phone: US with country code', phoneFacts('+1 585 234 5678'), { plausible: true, country_code: '+1', area_code: '585' });
is('phone: impossible area code', phoneFacts('1234567890').plausible, false);
is('phone: made-up 555-01xx', phoneFacts('585-555-0100').plausible, false);
is('phone: one digit repeated', phoneFacts('8888888888').plausible, false);
is('phone: foreign', phoneFacts('+44 20 7946 0958'), { plausible: true, country_code: '+44' });
is('phone: three-digit country', phoneFacts('+380 44 123 4567').country_code, '+380');
is('phone: too short', phoneFacts('12345').plausible, false);

const F = (label, type, value, more) => ({ label, type, value, ...more });
const out = JSON.stringify(fieldsForClaude([
  F('Name', 'name', 'Dana Whitfield'), F('Email', 'email', 'dana@x.test'), F('Phone', 'phone', '585-234-5678'),
  F('Address', 'address', '12 Elm St, Webster, NY, 14580', { place: { street: true, town: 'Webster', state: 'NY', country: '' } }),
  F('Old address', 'address', '9 Oak Ave, Webster'), F('Your e-mail', 'text', 'dana@x.test'), F('Cell phone', 'text', '585-234-5678'),
  F('Street address', 'text', '7 Pine Rd'), F('Message', 'textarea', 'A deck please, dana@x.test'), F('Budget', 'number', '5000'),
]));
check('no contact detail gets through', !/dana@|234|Elm|Oak|Pine|14580/.test(out), out);
check('name, message, town and other answers do', ['Dana Whitfield', 'A deck please, [email]', 'Webster', '"street_address_given":true', '5000'].every((x) => out.includes(x)), out);

check('ad: from the page address', fromAd({ source_url: 'https://a.test/?utm_source=x&gclid=abc' }, []));
check('ad: from a field', fromAd({}, [F('gclid', 'hidden', 'abc')]));
check('ad: an empty field is not an ad', !fromAd({ source_url: 'https://a.test/?gclid=' }, [F('gclid', 'hidden', '')]));

console.log(failures ? `\n${failures} failed` : '\nAll checks passed');
process.exit(failures ? 1 : 0);
