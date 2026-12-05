'use strict';

const bcrypt = require('bcrypt');
const crypto = require('crypto');
const request = require('supertest');
const nunjucks = require('nunjucks');
const app = require('../../src/server');
const db = require('../../src/config/db');
const incentiveRepository = require('../../src/repositories/incentiveRepository');
const unitPrices = require('../../src/services/unitPrices');

/**
 * Port of AssociatesProductsRedesignTest.php. Whole-app redesign (owner "approve all and fix all bugs too", 5 Dec 2026,
 * mockups a05 / a06) — Associates and Products pages: the layout and the bugs fixed with it.
 */
describe('Associates and Products redesign (a05 / a06)', () => {
  const PASSWORD = 'JestRedesignAP!1';
  const csrfOf = (html) => html.match(/name="_csrf"\s+value="([^"]+)"/)[1];
  let agent;
  let staffId;

  beforeAll(async () => {
    const role = await db.queryOne("SELECT id FROM roles WHERE name = 'Admin'");
    const email = `jest-ap-${crypto.randomBytes(4).toString('hex')}@nexacrest.test`;
    staffId = (await db.execute(
      `INSERT INTO users (name, email, phone, password_hash, role_id, is_active, force_password_change, two_fa_enabled, is_super_admin)
       VALUES ('Jest Redesign Staff', :email, NULL, :hash, :r, 1, 0, 0, 1)`,
      { email, hash: await bcrypt.hash(PASSWORD, 4), r: role.id }
    )).insertId;
    agent = request.agent(app);
    const csrf = csrfOf((await agent.get('/login')).text);
    await agent.post('/login').type('form').send({ _csrf: csrf, email, password: PASSWORD });
  });

  afterAll(async () => {
    await db.pool.end();
  });

  const render = (view, ctx) => nunjucks.render(view, { csrfToken: 't', ...ctx });

  // ---------------------------------------------------------------- bugs

  it('shows the real minimum order value in the ladder text, not a fixed ₹5 lakh', async () => {
    const before = (await incentiveRepository.settings()).associate_counting_threshold_inr;
    try {
      await incentiveRepository.setSetting('associate_counting_threshold_inr', '1300000.00', staffId);
      let html = (await agent.get('/pricing/commission-levels')).text;
      expect(html).not.toContain('₹5 lakh');
      expect(html).toContain('<span data-counting-threshold>₹13,00,000</span>');
      await incentiveRepository.setSetting('associate_counting_threshold_inr', '750000.00', staffId);
      html = (await agent.get('/pricing/commission-levels')).text;
      expect(html).toContain('<span data-counting-threshold>₹7,50,000</span>'); // it follows the setting
      expect(html).toContain('class="btn-sm">+ Add level</button>');
    } finally {
      if (before !== undefined) await incentiveRepository.setSetting('associate_counting_threshold_inr', String(before), staffId);
    }
  });

  it('shows a paid payout\'s paid details in their own column, not in the Status cell', () => {
    const paid = { id: 901, payee_kind: 'associate', status: 'paid', user_name: null, associate_name: 'Assoc Paid', based_in: 'india', country: null,
      buyer_inquiry_ref: 'NC/SC/26/0001', order_reference: 'X', role: 'associate', amount_inr: 202040, currency_code: 'INR', amount_fc: null,
      paid_on: '2026-12-03', paid_inr: 198000, tds_inr: 4040, tds_reason: '194H at 2%', incentive_month: '2026-12', tdsCalc: null };
    const html = render('incentives/payouts.njk', { rows: [paid], months: ['2026-12'], month: '2026-12', brands: [], brand: '', transfers: [], payoutCosts: [],
      runLabel: 'monthly', tdsSettings: { section: '194H', threshold: 20000 }, tdsRatePct: '2%', staffTotal: 0, associateInr: 202040, associateFc: [], dueIds: [], paidVia: {} });
    expect(html).toMatch(/<td><span class="badge badge-success">Paid<\/span><\/td>\s*<td><span data-paid-details>03 Dec 2026 · &#8377;1,98,000.00 · TDS &#8377;4,040.00<\/span>/);
    expect(html).not.toContain('Paid 03 Dec 2026</span>'); // the status cell holds only the badge
    expect(html).toContain('data-tab-target="payouts-associates"'); // the Associates menu link lands on its tab
    expect(html).not.toContain('D-264');
  });

  it('shows the associates report in ₹ with Indian grouping and status badges', () => {
    const html = render('associates/report.njk', { year: '2026', brand: '', brands: [], statuses: { active: 'Active', invited: 'Invited' }, tdsTotal: 4040,
      perf: [{ id: 1, name: 'A One', status: 'active', clients: 2, orders: 3, fob: 1234567.5, paid: 198000, tds: 4040, waiting: 0 }],
      ageing: [{ name: 'A One', order_reference: 'NC/1', incentive_month: '2026-11', amount_inr: 50000, status: 'held', hold_reason: 'Buyer claim open', age_days: 12 }],
      tds: [{ paid_on: '2026-12-03', name: 'A One', pan: 'ABCDE1234F', order_reference: 'NC/1', paid_inr: 198000, tds_inr: 4040, paid_reference: 'UTR1' }] });
    expect(html).toContain('₹12,34,567.50');
    expect(html).not.toContain('1,234,567.50'); // no Western grouping
    expect(html).toContain('<span class="badge badge-active">Active</span>');
    expect(html).toContain('<span class="badge badge-danger">Held</span>');
    expect(html).toContain('November 2026');
    expect(html).toContain('href="/associates/tds">Open the TDS register</a>');
    expect(html).not.toContain('<th>PAN</th>'); // the TDS table is on /associates/tds only
  });

  it('shows "—" in Prices in other units when the unit cannot be converted, thinnest first', () => {
    expect(unitPrices.convert(100, 'UNIT', 20)).toEqual({ CBM: null, SQM: null, SQFT: null }); // not the same number three times
    expect(unitPrices.convert(100, 'unit', null)).toEqual({ CBM: null, SQM: null, SQFT: null });
    expect(unitPrices.convert(100, 'CBM', 20)).toEqual({ CBM: 100, SQM: 2, SQFT: 0.19 }); // a per-CBM price still converts
    expect(unitPrices.thinnestFirst([{ mm: 30 }, { mm: null }, { mm: 18 }, { mm: 20 }]).map((c) => c.mm)).toEqual([18, 20, 30, null]);
  });

  it('asks which category on Pricing › Specifications', async () => {
    const html = (await agent.get('/pricing/specifications')).text;
    expect(html).toContain('data-spec-picker');
    expect(html).toMatch(/href="\/products\/categories\/\d+\?tab=options"/);
    const old = await agent.get('/pricing/specifications?category=1');
    expect(old.status).toBe(302); // old links still go to the category
  });

  // ---------------------------------------------------------------- layout

  it('has one tab per job on Commission settings and each save comes back to its tab', async () => {
    const html = (await agent.get('/associates/ladder')).text;
    for (const tab of ['ladder-top-rate', 'option-2', 'payout-run', 'tax-zoho', 'portal-bank']) {
      expect(html).toContain(`data-tab-target="${tab}"`);
      expect(html).toContain(`<div id="${tab}" data-page-tab-panel>`);
    }
    expect(html).toContain('name="return_tab" value="tax-zoho"');
    expect(html).toContain('action="/associates/rate-card-settings"'); // two forms, as before
    expect(html).toContain('action="/associates/ladder"');
    const text = html.replace(/<(script|style)\b[\s\S]*?<\/\1>/g, '').replace(/<[^>]+>/g, ' ');
    expect(text).not.toMatch(/\bD-\d{3}\b/);
    const csrf = csrfOf(html);
    const res = await agent.post('/associates/ladder').type('form').send({ _csrf: csrf, return_tab: 'tax-zoho', associate_tds_pct: '99' });
    expect(res.headers.location).toBe('/associates/ladder#tax-zoho');
    const bad = await agent.post('/associates/ladder').type('form').send({ _csrf: csrf, return_tab: 'javascript:alert(1)', associate_tds_pct: '99' });
    expect(bad.headers.location).toBe('/associates/ladder'); // only the known tabs
  });

  it('has tabs and a read-only table on HS codes', async () => {
    const html = (await agent.get('/hs-codes')).text;
    for (const tab of ['hs-codes-list', 'hs-bulk', 'hs-guide']) expect(html).toContain(`data-tab-target="${tab}"`);
    expect(html).toContain('<summary class="btn-sm">+ Add HS code</summary>');
    expect(html).not.toContain('btn-accent');
  });

  it('has one add button and status tabs on the associates list', async () => {
    const html = (await agent.get('/associates?view=list')).text;
    expect(html).toContain('href="/associates/new">+ Add associate</a>');
    expect(html).toContain('data-status-tabs');
    expect(html).not.toContain('class="btn-sm btn-secondary" href="/associates/access-levels"'); // the menu bar has these pages
  });
});
