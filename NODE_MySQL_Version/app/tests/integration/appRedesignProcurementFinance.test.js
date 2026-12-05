'use strict';

const request = require('supertest');
const crypto = require('crypto');
const fs = require('fs');
const path = require('path');
const app = require('../../src/server');
const db = require('../../src/config/db');
const passwordHash = require('../../src/helpers/passwordHash');
const supplierRepository = require('../../src/repositories/supplierRepository');
const supplierFactoryAddressRepository = require('../../src/repositories/supplierFactoryAddressRepository');
const logisticsPartnerRepository = require('../../src/repositories/logisticsPartnerRepository');

/**
 * App redesign (owner "approve all and fix all bugs too", 5 Dec 2026, mockups a07 / a08): Procurement &
 * suppliers and Finance & accounts. Port of AppRedesignProcurementFinanceTest.php.
 */
describe('App redesign — procurement & suppliers, finance & accounts', () => {
  const PASSWORD = 'Jest-Redesign-A07!1';
  let agent;
  let userId;

  beforeAll(async () => {
    const role = await db.queryOne('SELECT id FROM roles WHERE name = :name', { name: 'Managing Director' });
    const email = `jest-redesign-${crypto.randomBytes(4).toString('hex')}@nexacrest.test`;
    const result = await db.execute(
      `INSERT INTO users (name, email, phone, password_hash, role_id, is_active, force_password_change, two_fa_enabled)
       VALUES ('Jest Redesign User', :email, NULL, :hash, :role_id, 1, 0, 0)`,
      { email, hash: await passwordHash.hash(PASSWORD), role_id: role.id }
    );
    userId = result.insertId;
    agent = request.agent(app);
    const csrf = ((await agent.get('/login')).text.match(/name="_csrf"\s+value="([^"]+)"/) || [])[1];
    expect((await agent.post('/login').type('form').send({ _csrf: csrf, email, password: PASSWORD })).status).toBe(302);
  });

  afterAll(async () => {
    await db.pool.end();
  });

  async function page(url) {
    const res = await agent.get(url);
    expect(res.status).toBe(200);
    return res.text;
  }

  it('the supplier page is in tabs with one navy Save per form', async () => {
    const id = await supplierRepository.create({ supplier_legal_name: `Tab Quarry ${crypto.randomBytes(3).toString('hex')}`, types: ['Trader'] });
    await supplierFactoryAddressRepository.create(id, 'Plot 1, Industrial Area', 'Unit 1');
    const html = await page(`/suppliers/${id}/edit`);
    for (const target of ['supplier-details', 'supplier-bank', 'factory-addresses']) expect(html).toContain(`data-tab-target="${target}"`);
    expect(html).toContain('Factory addresses <span class="nav-badge">1</span>');
    expect(html).toContain('<div id="supplier-bank" data-page-tab-panel>');
    expect(html).toContain('<div class="section" id="factory-addresses" data-page-tab-panel>');
    expect(html).toContain('<div data-page-tab-extra="supplier-bank">');
    expect(html).not.toContain('btn-success');
    expect(html).not.toContain('Back to Suppliers');
    expect(html).toContain('btn-sm btn-danger-outline">Remove');
    expect(html.split('name="bank_account_number"').length - 1).toBe(1);
  });

  it('the supplier list has status tabs and at most 8 columns', async () => {
    await supplierRepository.create({ supplier_legal_name: `Column Quarry ${crypto.randomBytes(3).toString('hex')}`, types: ['Trader'], email: 'info@email.com', phone: '+91-0000000000', gstin: '08AAAAA0000A1Z5' });
    const html = await page('/suppliers');
    expect(html).toMatch(/<a href="\/suppliers\?show=active" class="tab-btn" aria-selected="false">Active <span class="nav-badge">\d+<\/span><\/a>/);
    expect(html).toContain('+ Add supplier');
    expect(html).not.toContain('btn-accent');
    const head = (html.match(/<table class="list suppliers-table">\s*<tr>(.*?)<\/tr>/s) || [])[1] || '';
    expect((head.match(/<th/g) || []).length).toBeLessThanOrEqual(8);
    expect(html).toContain('<span class="cell-sub">info@email.com · +91-0000000000</span>');
    expect(html).not.toContain('class="btn-sm btn-danger"');
  });

  it('the logistics partners list has status tabs and placeholders use the Indian format', async () => {
    const base = { service_type: 'cha' };
    const active = `Tab Cargo ${crypto.randomBytes(3).toString('hex')}`;
    const gone = `Gone Cargo ${crypto.randomBytes(3).toString('hex')}`;
    await logisticsPartnerRepository.create({ partner_name: active, ...base }, userId);
    const goneId = await logisticsPartnerRepository.create({ partner_name: gone, ...base }, userId);
    await logisticsPartnerRepository.toggleActive(goneId);
    const html = await page('/logistics-partners?show=inactive');
    expect(html).toContain('class="tab-btn" aria-selected="true" aria-current="page">Inactive');
    expect(html).toContain(gone);
    expect(html).not.toContain(active);
    expect(html).toContain('+ Add partner');
    const form = await page('/logistics-partners/create');
    expect(form).not.toContain('555 123 4567');
    expect(form).toContain('placeholder="e.g., +91-0000000000"');
  });

  // BUG (5 Dec 2026): "Incentive program onOn: every order …" — the name and its help ran together.
  it('incentive settings: name and help are separate, and the page is in tabs', async () => {
    const html = await page('/incentives/settings');
    expect(html).toContain('<span class="setting-name">Incentive programme on</span><small class="setting-help muted">On:');
    expect(html).not.toContain('<span class="setting-label">Incentive program on<small');
    expect(html).toContain('<span class="setting-name">Remind the MD before a payout run (days) *</span>');
    for (const tab of ['incentive-programme', 'incentive-roles', 'incentive-caps', 'incentive-people']) expect(html).toContain(`data-tab-target="${tab}"`);
    expect(html).toContain('btn-sm btn-danger-outline" formaction="/incentives/roles/');
  });

  // BUG (5 Dec 2026): "Owner decision D-245:" shown on the page; amounts as 1,234,567.00 without ₹.
  it('ready to lock shows no decision number and rupees in Indian format', async () => {
    const html = await page('/incentives/ready');
    expect(html).not.toContain('D-245');
    expect(html).toContain('Orders fully paid by the buyer with no claim open.');
    const view = fs.readFileSync(path.join(__dirname, '../../views/incentives/ready.njk'), 'utf8');
    expect(view).not.toMatch(/\| money \}\}/);
    expect(view).toContain('&#8377;{{ r.calc.team_total | inr }}');
  });

  it('Zoho sync has a status line and no developer wording', async () => {
    const html = await page('/ca/zoho-sync');
    expect(html).toContain('data-zoho-status');
    expect(html).toContain('<strong>Next step:</strong>');
    for (const dev of ['README', 'no-op', '<code>zoho_books_sync_start_date</code>', '<code>zoho_books_*</code>']) expect(html).not.toContain(dev);
  });

  it('CA sub-pages use plain words', async () => {
    for (const url of ['/ca/reports', '/ca/expenses', '/ca/fy-locks', '/ca/export-benefits']) {
      const html = await page(url);
      for (const dev of ['own tables, own totals', 'no shared queries', 'local-only annotation', 'no Zoho Books import', 'every CA write path', 'CA_FY_LOCK_OVERRIDDEN', '&larr; CA / Accounting']) {
        expect([url, html.includes(dev)]).toEqual([url, false]);
      }
    }
    const benefits = await page('/ca/export-benefits');
    expect(benefits).toContain('data-open-details="record-claim">+ Record claim</a>');
    expect(benefits.indexOf('<h2>Claims</h2>')).toBeLessThan(benefits.indexOf('id="record-claim"'));
  });
});
