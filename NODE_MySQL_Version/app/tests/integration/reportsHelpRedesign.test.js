'use strict';

const bcrypt = require('bcrypt');
const crypto = require('crypto');
const nunjucks = require('nunjucks');
const request = require('supertest');
const app = require('../../src/server');
const db = require('../../src/config/db');
const auditLogRepository = require('../../src/repositories/auditLogRepository');
const reportRepository = require('../../src/repositories/reportRepository');
const salesTargetService = require('../../src/services/salesTargetService');
const moneyFormat = require('../../src/helpers/moneyFormat');
const { todayIst } = require('../../src/helpers/dbDateTime');
const { createTestClient, createTestOrder } = require('../support/fixtures');

/**
 * Port of ReportsHelpRedesignIntegrationTest.php. App redesign (owner "approve all and fix all bugs too", 5 Dec 2026,
 * mockups a09 / a10) on real pages: Order profitability (≤ 7 columns, the same figures), the Audit log (fields and
 * records in words), Sales targets (bug: the "Edit a person's target" heading over an empty section), the SOP (folds,
 * Find, On this page, no decision numbers) and Supplier performance (From / To).
 */
describe('App redesign 5 Dec 2026 — Reports, Audit log, Sales targets, Help & SOP pages', () => {
  const PASSWORD = 'JestRedesign0512!';

  afterAll(async () => {
    await db.pool.end();
  });

  async function createUser(roleName, name = 'Jest Redesign User') {
    const role = await db.queryOne('SELECT id FROM roles WHERE name = :n', { n: roleName });
    const email = `jest-rh-${crypto.randomBytes(4).toString('hex')}@nexacrest.test`;
    const id = Number((await db.execute(
      `INSERT INTO users (name, email, phone, password_hash, role_id, is_active, force_password_change, two_fa_enabled)
       VALUES (:name, :email, NULL, :hash, :role_id, 1, 0, 0)`,
      { name, email, hash: await bcrypt.hash(PASSWORD, 4), role_id: role.id }
    )).insertId);
    return { id, email };
  }

  async function signIn(user) {
    const agent = request.agent(app);
    const csrf = (await agent.get('/login')).text.match(/name="_csrf"\s+value="([^"]+)"/)[1];
    await agent.post('/login').type('form').send({ _csrf: csrf, email: user.email, password: PASSWORD });
    return agent;
  }

  it('order profitability shows at most 7 columns and the same figures', async () => {
    const md = await createUser('Managing Director');
    const agent = await signIn(md);
    await createTestOrder(await createTestClient());
    const page = (await agent.get('/reports/order-profitability')).text;
    expect(page).toContain('<h1>Order profitability</h1>');
    expect(page).not.toContain('D-413');
    expect(page).not.toContain('Back to Reports');
    const at = page.indexOf('data-profitability-table');
    expect(at).toBeGreaterThan(-1);
    const header = page.slice(at, page.indexOf('</tr>', at));
    expect((header.match(/<th/g) || []).length).toBeLessThanOrEqual(7);
    expect((page.match(/data-est-legend/g) || []).length).toBe(1);
    expect(page).not.toContain('(Estimated)');

    const u = await db.queryOne('SELECT id, role_id FROM users WHERE id = :id', { id: md.id });
    const req = { user: u, permissions: await require('../../src/services/permissionService').load(u.id, u.role_id) };
    const data = await require('../../src/services/reportAccess').asViewer(req, () => reportRepository.orderProfitabilityReport(null, null, null, 'all'));
    for (const k of ['revenue_inr', 'cost_before_incentives_inr', 'profit_before_commission_inr', 'commission_inr', 'incentive_inr', 'profit_after_incentive_inr']) {
      expect([k, page.includes(`<span class="v">${moneyFormat.indian(Number(data.totals[k]) || 0)}</span>`)]).toEqual([k, true]);
    }
    const shown = [...page.matchAll(/data-total-cost>([^<]+)</g)].map((m) => m[1].trim());
    expect(shown.length).toBe(data.rows.length);
    data.rows.forEach((r, i) => {
      const sum = require('../../src/helpers/money').phpRound(Number(r.cost_before_incentives_inr) + Number(r.commission_inr) + Number(r.incentive_inr), 2);
      expect(shown[i]).toBe(moneyFormat.indian(sum));
      expect(page).toContain(`<td class="num nowrap">${moneyFormat.indian(Number(r.profit_after_incentive_inr) || 0)}</td>`);
    });
  }, 300000); // the report reads every order in the dev database

  it('the audit log shows fields and records in words', async () => {
    const tag = crypto.randomBytes(3).toString('hex').toUpperCase();
    const admin = await createUser('Admin', `Audit Words ${tag}`);
    await auditLogRepository.log(admin.id, `T${tag}_CHOSE`, 'users', admin.id, 'acting_as', null, 'Managing Director · Company Management');
    const agent = await signIn(admin);
    const page = (await agent.get(`/audit-log?q=T${tag}`)).text;
    expect(page).toContain('<h1>Audit log</h1>');
    expect(page).toContain('data-audit-field title="acting_as">Acting as</span>');
    expect(page).toContain(`<td>Audit Words ${tag} (user)</td>`);
    expect(page).not.toContain('<th>Field</th>');
    const t = page.slice(page.indexOf('data-audit-table'), page.indexOf('data-audit-table') + 400);
    expect((t.match(/<th/g) || []).length).toBeLessThanOrEqual(7);
    expect(page).toContain('placeholder="e.g. a name, approved, order no."');
  });

  // BUG (5 Dec 2026): "Edit a person's target" showed as a heading over nothing when the team had no rows.
  it('no "Edit a person\'s target" heading without team rows', async () => {
    const settings = await salesTargetService.settings();
    const periods = salesTargetService.recentPeriods(String(settings.period), todayIst(), 4);
    const data = await salesTargetService.teamData(periods[0], todayIst());
    data.rows = [];
    const page = nunjucks.render('sales_targets/index.njk', { periods, data, canMoney: false, avgMargin: null, permissions: {} });
    expect(page).not.toContain("Edit a person's target");
    expect(page).toContain('<nav class="tabs-nav" id="target-periods"');
    expect(page).toContain('aria-selected="true"');
    expect(page).not.toContain('btn-accent');
    expect(page).not.toContain('id="calc-use" disabled');
    expect(page).not.toContain('<a href="/sales-targets/settings">Sales targets settings</a></p>');
  });

  it('the SOP index and a chapter read without decision numbers', async () => {
    const agent = await signIn(await createUser('Admin'));
    const index = (await agent.get('/sop')).text;
    const strip = (s) => s.replace(/<[^>]*>/g, '');
    expect(index).toContain('data-settings-filter');
    expect(index).toContain('Order stages 1–9');
    expect(index).toContain('Stage 1 · Enquiry &amp; Quotation');
    expect(index).not.toContain('Menu paths');
    expect(index).toContain('<table class="list">');
    expect(/\bD-\d+/.test(strip(index))).toBe(false);

    const chapter = (await agent.get('/sop/01-stage1-enquiry-quotation')).text;
    expect(chapter).toContain('data-sop-toc');
    expect(chapter).toMatch(/<li><a href="#[a-z0-9-]+">/);
    expect(chapter).not.toContain('SOP Home');
    expect(/\bD-\d+/.test(strip(chapter.slice(chapter.indexOf('class="sop-content"'))))).toBe(false);
  });

  it('supplier performance takes From and To', async () => {
    const agent = await signIn(await createUser('Managing Director'));
    const page = (await agent.get('/reports/suppliers?date_from=2099-01-01&date_to=2099-12-31')).text;
    expect(page).toContain('value="2099-01-01"');
    expect(page).toContain('No supplier POs in this period');
    expect(page).not.toContain('schema');
  });
});
