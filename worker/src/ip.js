/**
 * The visitor's address, or null when a site sent something else. Behind Cloudflare, a site without plugin 2.8.0
 * records Cloudflare's own address, which thousands of visitors share, so it would make strangers look like one sender.
 * Ranges: https://www.cloudflare.com/ips/ (also in the plugin). A few privacy services use them too; those are shared as well.
 */
const V4 = ['173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
  '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
  '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22'];
const V6 = /^(2400:cb00|2606:4700|2803:f800|2405:b500|2405:8100|2a06:98c[0-7]|2c0f:f248):/i;

const toInt = (ip) => ip.split('.').reduce((n, part) => n * 256 + Number(part), 0);
const RANGES = V4.map((r) => { const [base, bits] = r.split('/'); return [toInt(base), 2 ** (32 - bits)]; });

export function visitorIp(value) {
  const ip = String(value ?? '').trim();
  if (/^(25[0-5]|2[0-4]\d|1?\d?\d)(\.(25[0-5]|2[0-4]\d|1?\d?\d)){3}$/.test(ip)) {
    const n = toInt(ip);
    return n === 0 || RANGES.some(([base, size]) => n >= base && n < base + size) ? null : ip;
  }
  return /^[0-9a-f:.]*:[0-9a-f:.]*$/i.test(ip) && URL.canParse(`http://[${ip}]/`) && !V6.test(ip) ? ip : null;
}
