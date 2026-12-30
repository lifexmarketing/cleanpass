#!/usr/bin/env node
// Tests which addresses count as a visitor's. Needs no Worker: node scripts/ip-test.mjs
import { visitorIp } from '../src/ip.js';
let failures = 0;
const check = (name, ok) => { console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}`); if (!ok) failures++; };
for (const ip of ['203.0.113.9', '104.15.255.255', '104.28.0.0', '172.63.255.255', '172.72.0.0', '2001:db8::1', '2a06:98c8::1', '2606:4701::1']) check(`${ip} is a visitor`, visitorIp(` ${ip} `) === ip);
for (const ip of ['104.16.0.0', '104.27.255.255', '172.64.0.1', '172.71.255.255', '162.158.1.1', '162.159.255.255', '2606:4700::1111', '2A06:98C7::1', '2400:cb00:1::']) check(`${ip} is Cloudflare`, visitorIp(ip) === null);
for (const ip of ['1', '', null, undefined, '0.0.0.0', '256.1.1.1', '1.2.3', 'abc:def', '::1]/x', '203.0.113.9, 10.0.0.1']) check(`${JSON.stringify(ip)} isn't an address`, visitorIp(ip) === null);
console.log(failures ? `\n${failures} failed` : '\nAll checks passed');
process.exit(failures ? 1 : 0);
