#!/usr/bin/env node
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The load script's people (scripts/stress/load.sh): sellers who sign in, then sell in a loop without a pause: find the
// customer and the article, see what the invoice comes to, draft it, issue it, read it, take its payment, and every few
// sales look at the home page, the lists, the stock and a printed invoice. Every answer is a line of the answers' file:
//
//   phase <tab> route <tab> code <tab> milliseconds <tab> when it was asked (ms since the epoch)
//
// scripts/stress/load-judge.py holds those lines to what is promised; this one only asks and writes.
//
//   load.mjs sell  <phase> <seconds> <sellers> <who>        who: `carthage`, everyone in the one large company, or
//                                                           `commerce`, each in a small company of their own
//   load.mjs flood <phase> <seconds|0> <at once> <attempts> sign-ins that all fail, each from another address at an
//                                                           account of its own, so none is refused before its password
//                                                           is hashed; 0 seconds: until <attempts> are made
import { appendFileSync, writeFileSync } from 'node:fs';
import { randomBytes, randomUUID } from 'node:crypto';
import http from 'node:http';

const HOST = process.env.LOAD_API_HOST ?? 'api';
const OUT = process.env.LOAD_OUT ?? '/out';
const PASSWORD = 'twes-role-test-2026';
const ANSWERS = `${OUT}/answers.tsv`;

const lines = [];
const flush = () => {
  if (lines.length > 0) appendFileSync(ANSWERS, lines.splice(0).join(''));
};

/** One browser: its cookies, its anti-forgery token, one connection kept open per request at once. */
class Browser {
  constructor(phase, address = null) {
    this.phase = phase;
    this.address = address;
    this.cookies = new Map();
    this.csrf = randomBytes(16).toString('hex');
    this.agent = new http.Agent({ keepAlive: true });
  }

  /** Asks, writes the answer's line under the route's name, and answers { code, body }: code 0 when nothing answered. */
  ask(route, method, path, body, key) {
    const started = Date.now();
    const clock = process.hrtime.bigint();
    const payload = body === undefined ? null : JSON.stringify(body);
    // The api is asked for as localhost and reached at its container: the session cookie is Secure, and the origin is
    // held to the address the request was sent to.
    // A paged list is asked for as the web asks for it, in JSON-LD: the only format giving its total.
    const accept = path.includes('page=') ? 'application/ld+json' : 'application/json';
    const headers = { Host: 'localhost', Origin: 'http://localhost', 'csrf-token': this.csrf, Accept: accept };
    if (this.cookies.size > 0) headers.Cookie = [...this.cookies].map(([name, value]) => `${name}=${value}`).join('; ');
    if (this.address !== null) headers['X-Forwarded-For'] = this.address;
    if (key !== undefined) headers['Idempotency-Key'] = key;
    if (payload !== null) {
      headers['Content-Type'] = 'application/json';
      headers['Content-Length'] = Buffer.byteLength(payload);
    }
    return new Promise((resolve) => {
      let over = false;
      const done = (code, text) => {
        if (over) return;
        over = true;
        const took = Number(process.hrtime.bigint() - clock) / 1e6;
        lines.push(`${this.phase}\t${route}\t${code}\t${took.toFixed(1)}\t${started}\n`);
        resolve({ code, text });
      };
      const request = http.request({ host: HOST, port: 80, method, path, headers, agent: this.agent, timeout: 30_000 }, (response) => {
        for (const cookie of response.headers['set-cookie'] ?? []) {
          const [name, ...value] = cookie.split(';')[0].split('=');
          this.cookies.set(name, value.join('='));
        }
        const parts = [];
        response.on('data', (part) => parts.push(part));
        response.on('end', () => done(response.statusCode, Buffer.concat(parts).toString('utf8')));
        response.on('error', () => done(0, 'the answer was cut'));
      });
      request.on('timeout', () => request.destroy(new Error('no answer in 30 s')));
      request.on('error', (error) => done(0, String(error)));
      request.end(payload ?? undefined);
    });
  }

  /** Asks for something the rest needs: what was answered, read, or the run stops there saying what was. */
  async need(route, method, path, body, key) {
    const { code, text } = await this.ask(route, method, path, body, key);
    if (code < 200 || code > 299) throw new Error(`${route} answered ${code}: ${text.slice(0, 400)}`);
    return text === '' ? null : JSON.parse(text);
  }
}

const members = (answer) => (Array.isArray(answer) ? answer : (answer.member ?? []));

async function signIn(browser, email, companyName) {
  await browser.need('POST /auth/login', 'POST', '/api/auth/login', { email, password: PASSWORD });
  const companies = members(await browser.need('GET /me/companies', 'GET', '/api/me/companies'));
  const company = companies.find(({ name }) => name === companyName)?.companyId;
  if (company === undefined) throw new Error(`${email} is in no company named ${companyName}`);
  await browser.need('POST /me/company', 'POST', '/api/me/company', { companyId: company });
  const me = await browser.need('GET /auth/me', 'GET', '/api/auth/me');
  if (me.companyProof) await browser.need('POST /proof', 'POST', `/api/companies/${company}/proof`, { password: PASSWORD });
  return company;
}

/** The seller's own customers and articles, so a small company has something to sell and to whom. */
async function stockUp(browser, company, seller) {
  const at = `/api/companies/${company}`;
  const run = `${Date.now()}`.slice(-7);
  const customer = await browser.need('POST /customers', 'POST', `${at}/customers`, {
    number: `L${run}-${seller}`, kind: 'individual', taxRegime: 'standard', name: `Client ${run}-${seller}`,
    billingAddressLine1: '1 rue du Lac', billingCity: 'Tunis', billingCountryCode: 'TN',
  }, randomUUID());
  const options = await browser.need('GET /product-options', 'GET', `${at}/product-options`);
  const unit = (options.units.find(({ code }) => code === 'C62') ?? options.units[0]).id;
  const product = await browser.need('POST /products', 'POST', `${at}/products`, {
    reference: `L${run}-${seller}`, name: `Article ${run}-${seller}`, kind: 'goods', unitId: unit, unitPriceNet: '10',
  }, randomUUID());
  return { customer: customer.id, product: product.id, words: `${run}-${seller}` };
}

async function sell(phase, until, seller, who) {
  const browser = new Browser(phase);
  const large = who === 'carthage';
  const place = String(seller).padStart(4, '0');
  const company = await signIn(browser, large ? 'owner@twes.local' : `commerce-${place}@twes.local`, large ? 'Carthage Conseil' : `Commerce ${place}`);
  const { customer, product, words } = await stockUp(browser, company, seller);
  const at = `/api/companies/${company}`;
  const issued = [];
  let sales = 0;
  while (Date.now() < until) {
    await browser.need('GET /invoice-options/customers', 'GET', `${at}/invoice-options/customers?q=Client%20${words}`);
    await browser.need('GET /invoice-options/products', 'GET', `${at}/invoice-options/products?q=Article%20${words}`);
    const invoice = {
      customerId: customer,
      customerReference: `S${seller}-${sales}`,
      lines: [
        { productId: product, quantity: '2', unitPriceNet: '10', taxComponentIds: [] },
        { productId: product, quantity: '1', unitPriceNet: '12.5', taxComponentIds: [] },
      ],
    };
    await browser.need('POST /invoices/preview', 'POST', `${at}/invoices/preview`, invoice);
    const { id } = await browser.need('POST /invoices', 'POST', `${at}/invoices`, invoice, randomUUID());
    await browser.need('POST /invoices/{id}/issue', 'POST', `${at}/invoices/${id}/issue`, null, randomUUID());
    const read = await browser.need('GET /invoices/{id}', 'GET', `${at}/invoices/${id}`);
    await browser.need('POST /invoices/{id}/payments', 'POST', `${at}/invoices/${id}/payments`, { date: read.issueDate, amount: read.amountDue, method: 'cash' }, randomUUID());
    issued.push(id);
    sales += 1;
    if (sales % 3 === 0) {
      await browser.need('GET /invoices', 'GET', `${at}/invoices?page=1&itemsPerPage=25`);
      await browser.need('GET /invoice-status-counts', 'GET', `${at}/invoice-status-counts`);
      await browser.need('GET /customers', 'GET', `${at}/customers?page=1&itemsPerPage=25`);
      await browser.need('GET /products', 'GET', `${at}/products?page=1&itemsPerPage=25`);
    }
    if (sales % 5 === 0) {
      await browser.need('GET /invoice-summary', 'GET', `${at}/invoice-summary`);
      await browser.need('GET /watch', 'GET', `${at}/watch`);
      await browser.need('GET /stock-levels', 'GET', `${at}/stock-levels?page=1&itemsPerPage=25`);
    }
    // The invoice of a few sales ago, printed: the first time it is drawn if the worker, which draws each invoice after
    // the one before, has not come to it yet, which is Chromium's work and not the api's; after that it is stored.
    if (sales % 5 === 0 && issued.length > 4) {
      for (const route of ['GET /invoices/{id}/pdf, perhaps drawn', 'GET /invoices/{id}/pdf']) {
        await browser.ask(route, 'GET', `${at}/invoices/${issued.at(-5)}/pdf`);
      }
    }
  }
  return sales;
}

async function flood(phase, until, attempts) {
  let made = 0;
  for (; attempts.left > 0 && Date.now() < until; made += 1) {
    attempts.left -= 1;
    const place = attempts.left;
    // The range kept for load tests (RFC 2544): an address of a private one is a proxy to the api, never a client.
    const browser = new Browser(phase, `198.${18 + ((place >> 16) & 1)}.${(place >> 8) & 255}.${place & 255}`);
    await browser.ask('POST /auth/login, refused', 'POST', '/api/auth/login', { email: `nobody-${place}-${randomBytes(4).toString('hex')}@twes.local`, password: 'not-the-password' });
    browser.agent.destroy();
  }
  return made;
}

const [what, phase, seconds, atOnce, last] = process.argv.slice(2);
if (!['sell', 'flood'].includes(what) || !(Number(seconds) >= 0) || !(Number(atOnce) > 0) || last === undefined) {
  console.error('load.mjs: sell <phase> <seconds> <sellers> <carthage|commerce>, or flood <phase> <seconds|0> <at once> <attempts>');
  process.exit(2);
}
const until = Number(seconds) === 0 ? Infinity : Date.now() + Number(seconds) * 1000;
const writing = setInterval(flush, 1000);
const attempts = { left: Number(last) };
const outcomes = await Promise.allSettled(
  Array.from({ length: Number(atOnce) }, (_, i) => (what === 'sell' ? sell(phase, until, i + 1, last) : flood(phase, until, attempts))),
);
clearInterval(writing);
flush();
const stopped = outcomes.filter(({ status }) => status === 'rejected');
for (const { reason } of stopped) console.error(`load.mjs: ${phase}: ${reason.message}`);
const done = outcomes.reduce((sum, { value }) => sum + (value ?? 0), 0);
writeFileSync(`${OUT}/${phase}.done`, `${done}\n`);
console.log(`load.mjs: ${phase}: ${done} ${what === 'sell' ? 'sales' : 'sign-ins refused'}, ${stopped.length} stopped`);
process.exit(stopped.length === 0 ? 0 : 1);
