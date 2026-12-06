'use strict';

/**
 * Owner decisions D-450 and D-454 (3 Dec 2026): associate commission Option 2, the per-client rate card — first order /
 * repeat orders, earning period from the first order, a rate card per agreement copied onto each client at registration,
 * automatic renewal with two notices, change / remove a client, termination for cause.
 * PHP twin: tests/Integration/AssociateRateCardD450Test.php.
 */
const bcrypt = require('bcrypt');
const crypto = require('crypto');
const db = require('../../src/config/db');
const associateRepository = require('../../src/repositories/associateRepository');
const incentiveRepository = require('../../src/repositories/incentiveRepository');
const associateCommission = require('../../src/services/associateCommission');
const associateRules = require('../../src/services/associateRules');
const associateService = require('../../src/services/associateService');
const brands = require('../../src/services/associateBrands');
const rc = require('../../src/services/associateRateCard');
const request = require('supertest');
const app = require('../../src/server');
const associatePortalService = require('../../src/services/associatePortalService');
const { createTestClient, createTestOrder } = require('../support/fixtures');
const { todayIst } = require('../../src/helpers/dbDateTime');
const { addMonths } = rc;

describe('Associate commission Option 2 — per-client rate card (D-450 / D-454)', () => {
  let md;

  afterAll(async () => {
    await db.pool.end();
  });

  beforeEach(async () => {
    const role = await db.queryOne("SELECT id FROM roles WHERE name = 'Managing Director'");
    md = (await db.execute(
      `INSERT INTO users (name, email, phone, password_hash, role_id, is_active, force_password_change, two_fa_enabled, is_super_admin)
       VALUES ('Jest D450 MD', :email, NULL, :hash, :r, 1, 0, 0, 0)`,
      { email: `jest-d450-${crypto.randomBytes(4).toString('hex')}@email.com`, hash: await bcrypt.hash('JestD450!12345', 4), r: role.id },
    )).insertId;
    for (const [k, v] of Object.entries({ associate_default_mode: 'rate_card', rc_first_pct: '3.00', rc_repeat_pct: '2.00', rc_earning_months: '36',
      rc_agreement_months: '12', rc_max_pct: '5.00', rc_min_order_inr: '0' })) {
      await incentiveRepository.setSetting(k, v, md);
    }
  });

  async function associate(start = '2027-01-01') {
    const id = (await db.execute(
      "INSERT INTO associates (name, status, commission_mode, agreement_signed_on, email) VALUES (:n, 'active', 'rate_card', :d, :e)",
      { n: `D450 Associate ${crypto.randomBytes(3).toString('hex')}`, d: start, e: `d450-${crypto.randomBytes(4).toString('hex')}@email.com` },
    )).insertId;
    return associateRepository.find(id);
  }

  async function client(a, registeredOn) {
    const c = await createTestClient();
    await associateService.linkClient(c, Number(a.id), 'manual', null, registeredOn, md);
    return c;
  }

  async function order(clientId, piDate = '') {
    const id = await createTestOrder(clientId);
    if (piDate !== '') await db.execute('UPDATE orders SET associate_level_fixed_at = :d WHERE id = :id', { d: `${piDate} 10:00:00`, id });
    return db.queryOne('SELECT * FROM orders WHERE id = :id', { id });
  }

  test('new associates get Option 2 and the first agreement the company card', async () => {
    expect(await rc.defaultMode(null)).toBe('rate_card');
    const a = await associate('2027-01-01');
    const p = await rc.ensurePeriods(a, '2027-03-01');
    expect(p).toHaveLength(1);
    expect([p[0].starts_on, p[0].ends_on, Number(p[0].first_pct), Number(p[0].repeat_pct), Number(p[0].earning_months)]).toEqual(['2027-01-01', '2027-12-31', 3, 2, 36]);
    // D-494: the "Option 2 — rate cards" tab lists him with his current agreement and no next one yet.
    const row = (await rc.overview('2027-03-01')).associates.find((r) => r.id === Number(a.id));
    expect([row.current.rates, row.current.starts_on, row.next, row.clients]).toEqual(['3% / 2%', '2027-01-01', null, {}]);
  });

  test('an ended agreement renews on the same rates', async () => {
    const a = await associate('2027-01-01');
    const p = await rc.ensurePeriods(a, '2029-02-01');
    expect(p).toHaveLength(3);
    expect([p[2].starts_on, p[2].ends_on, p[2].source, Number(p[2].first_pct)]).toEqual(['2029-01-01', '2029-12-31', 'auto', 3]);
  });

  test('first order, then repeat orders until the earning period ends', async () => {
    const a = await associate('2027-01-01');
    const c = await client(a, '2027-02-14');
    const first = await order(c, '2027-04-02');
    const r1 = await rc.rateForOrder(a, first, '2027-04-02');
    expect([r1.kind, r1.pct]).toEqual(['first', 3]);
    await rc.recordAtPi(a, first, '2027-04-02');
    const rates = await rc.clientRates(c);
    expect([rates.first_order_on, rates.earns_until]).toEqual(['2027-04-02', '2030-04-01']);
    const repeat = await order(c, '2028-05-10');
    const r2 = await rc.rateForOrder(a, repeat, '2028-05-10');
    expect([r2.kind, r2.pct]).toEqual(['repeat', 2]);
    const late = await order(c, '2030-04-02');
    expect((await rc.rateForOrder(a, late, '2030-04-02')).pct).toBeNull(); // no commission after the earning period
    expect((await rc.rateForOrder(a, late, '2030-04-01')).pct).toBe(2); // the last day still earns
  });

  test('a client keeps the rates of the agreement he was registered under', async () => {
    const a = await associate('2027-01-01');
    const early = await client(a, '2027-03-01');
    expect(await rc.setNextPeriod(a, '2028-01-01', 12, 4, 3, 36, 'Renewal agreed in the yearly review', md)).toBeNull();
    const late = await client(a, '2028-02-01');
    const e = await rc.clientRates(early);
    const l = await rc.clientRates(late);
    expect([Number(e.first_pct), Number(e.repeat_pct)]).toEqual([3, 2]);
    expect([Number(l.first_pct), Number(l.repeat_pct)]).toEqual([4, 3]);
    // Changing the current agreement later does not touch clients already registered under it.
    expect(await rc.setNextPeriod(a, '2028-01-01', 12, 5, 4, 36, 'Rates raised for new clients only', md)).toBeNull();
    expect(Number((await rc.clientRates(late)).first_pct)).toBe(4);
  });

  test('a cancelled first order lets the next order be the first', async () => {
    const a = await associate('2027-01-01');
    const c = await client(a, '2027-02-01');
    const first = await order(c, '2027-03-01');
    await rc.recordAtPi(a, first, '2027-03-01');
    await db.execute("UPDATE orders SET status = 'cancelled' WHERE id = :id", { id: Number(first.id) });
    const next = await order(c, '2027-06-01');
    expect((await rc.rateForOrder(a, next, '2027-06-01')).kind).toBe('first');
    await rc.recordAtPi(a, next, '2027-06-01');
    expect((await rc.clientRates(c)).earns_until).toBe('2030-05-31');
  });

  test('rates are checked and never above the highest', async () => {
    expect(await rc.validateCard('3', '2.5', '36', '12')).toBeNull();
    expect(String(await rc.validateCard('5.5', '2', '36', '12'))).toContain('0 to 5%');
    expect(await rc.validateCard('3.123', '2', '36', '12')).not.toBeNull();
    expect(await rc.validateCard('abc', '2', '36', '12')).not.toBeNull();
    expect(await rc.validateCard('3', '2', '121', '12')).not.toBeNull();
    expect(await rc.validateCard('3', '2', '36', '61')).not.toBeNull();
  });

  test('changing or removing a client needs a reason and tells the associate', async () => {
    const a = await associate('2027-01-01');
    const c = await client(a, '2027-02-01');
    expect(String(await rc.changeClient(c, 'change', '4', '3', '', 'short', md))).toContain('reason');
    expect(await rc.changeClient(c, 'change', '4', '3', '', 'Agreed higher rates for this buyer', md)).toBeNull();
    expect(Number((await rc.clientRates(c)).first_pct)).toBe(4);
    expect(await rc.changeClient(c, 'remove', '', '', '', 'Buyer confirmed the associate was not involved', md)).toBeNull();
    const o = await order(c, '2027-05-01');
    expect((await rc.rateForOrder(a, o, '2027-05-01')).pct).toBeNull();
    const events = (await db.query('SELECT event FROM associate_events WHERE associate_id = :a', { a: Number(a.id) })).map((r) => r.event);
    expect(events).toContain('client_rates_changed');
    expect(events).toContain('client_removed');
    const n = await db.queryOne("SELECT COUNT(*) AS n FROM audit_log WHERE action_type = 'ASSOCIATE_CLIENT_REMOVED' AND entity_id = :c", { c });
    expect(Number(n.n)).toBe(1);
  });

  test('ended for cause stops all commission from that day', async () => {
    let a = await associate('2027-01-01');
    const c = await client(a, '2027-02-01');
    await db.execute("UPDATE associates SET ended_for_cause_on = '2027-08-01' WHERE id = :id", { id: Number(a.id) });
    a = await associateRepository.find(Number(a.id));
    expect((await rc.rateForOrder(a, await order(c, '2027-07-31'), '2027-07-31')).pct).toBe(3);
    expect((await rc.rateForOrder(a, await order(c, '2027-08-01'), '2027-08-01')).pct).toBeNull();
  });

  test('the commission flow uses the rate card', async () => {
    const today = todayIst();
    const a = await associate(addMonths(today, -2));
    const c = await client(a, addMonths(today, -1));
    const id = Number((await order(c)).id);
    const [level] = await associateCommission.levelForAssociate(a, id);
    expect([level.kind, Number(level.value)]).toEqual(['pct', 3]);
    expect(await associateRules.minOrderInr(Number(a.id))).toBe(0); // Option 2: no minimum order by default
    expect((await associateCommission.ruleProgress(a)).rule).toBe('Option 2 — per-client rate card');
  });

  test('renewal notices one month before and on the renewal day', async () => {
    const a = await associate('2027-01-01');
    const mine = async () => Number((await db.queryOne('SELECT COUNT(*) AS n FROM associate_events WHERE associate_id = :a', { a: Number(a.id) })).n);
    await rc.runDaily('2027-11-29');
    expect(await mine()).toBe(0); // more than a month before the end: nothing yet
    await rc.runDaily('2027-12-05');
    expect(await mine()).toBe(1);
    await rc.runDaily('2027-12-06');
    expect(await mine()).toBe(1); // sent once
    await rc.runDaily('2028-01-01');
    expect(await mine()).toBe(2); // renewed: the associate is told his rates
    const texts = (await db.query('SELECT message FROM associate_events WHERE associate_id = :a ORDER BY id', { a: Number(a.id) })).map((r) => r.message);
    expect(texts[0]).toContain('Your agreement renews on 01 Jan 2028. All your clients keep their rates and earning periods.');
    expect(texts[1]).toContain('Your agreement has been renewed until 31 Dec 2028.');
    expect(texts[1]).toContain('3% on the first order, 2% on repeat orders, for 36 months');
  });

  const csrfOf = (html) => html.match(/name="_csrf"\s+value="([^"]+)"/)[1];

  async function staffAgent() {
    const agent = request.agent(app);
    const csrf = csrfOf((await agent.get('/login')).text);
    const email = (await db.queryOne('SELECT email FROM users WHERE id = :id', { id: md })).email;
    await agent.post('/login').type('form').send({ _csrf: csrf, email, password: 'JestD450!12345' });
    return agent;
  }

  test('the screens: settings, the associate page (agreements, clients, next agreement, change / remove) and the portal', async () => {
    const today = todayIst();
    const a = await associate(addMonths(today, -2));
    const c = await client(a, addMonths(today, -1));
    const agent = await staffAgent();
    const settings = await agent.get('/associates/ladder');
    expect(settings.status).toBe(200);
    expect(settings.text).toContain('data-rate-card-settings');
    expect(settings.text).toContain('Option 2 — per-client rate card');
    const page = await agent.get(`/associates/${a.id}`);
    expect(page.status).toBe(200);
    expect(page.text).toContain('data-agreement-periods');
    expect(page.text).toContain(`data-client-rate="${c}"`);
    expect(page.text).toContain('+ Next agreement (renewal)');
    expect(page.text).not.toContain('data-ladder-step'); // Option 2: no ladder step column
    expect(page.text).not.toContain('&quot;Add own ladder&quot; only when needed'); // Option 2: no ladder footnote
    expect(page.text).not.toContain('"Add own ladder" only when needed');
    // Next agreement: a wrong % is refused as typed; a right one is saved.
    const csrf = csrfOf(page.text);
    const p = (await rc.periods(Number(a.id)))[0];
    const next = rc.addDays(p.ends_on, 1);
    let res = await agent.post(`/associates/${a.id}/rate-card/next`).type('form').send({ _csrf: csrf, starts_on: next, months: '12', first_pct: '9', repeat_pct: '2', earning_months: '36', reason: 'Renewal agreed in the yearly review' });
    expect(res.status).toBe(302);
    expect(await rc.periods(Number(a.id))).toHaveLength(1);
    res = await agent.post(`/associates/${a.id}/rate-card/next`).type('form').send({ _csrf: csrf, starts_on: next, months: '12', first_pct: '4', repeat_pct: '3', earning_months: '36', reason: 'Renewal agreed in the yearly review' });
    expect(res.status).toBe(302);
    expect((await rc.periods(Number(a.id))).map((x) => Number(x.first_pct))).toEqual([3, 4]);
    // Change a client's rates, then remove him (reason needed).
    await agent.post(`/associates/${a.id}/clients/${c}/rates`).type('form').send({ _csrf: csrf, action: 'change', first_pct: '4.5', repeat_pct: '2.5', earns_until: '', reason: 'Agreed higher rates for this buyer' });
    expect(Number((await rc.clientRates(c)).first_pct)).toBe(4.5);
    await agent.post(`/associates/${a.id}/clients/${c}/rates`).type('form').send({ _csrf: csrf, action: 'remove', reason: 'Buyer confirmed the associate was not involved' });
    expect((await rc.clientRates(c)).status).toBe('removed');
    // Another associate's client is not found here.
    const other = await associate(addMonths(today, -2));
    const otherClient = await client(other, addMonths(today, -1));
    expect((await agent.post(`/associates/${a.id}/clients/${otherClient}/rates`).type('form').send({ _csrf: csrf, action: 'remove', reason: 'Should never be possible here' })).status).toBe(404);
    // Company defaults: saved with a reason; above the highest % refused.
    const s1 = await agent.post('/associates/rate-card-settings').type('form').send({ _csrf: csrf, associate_default_mode: 'rate_card', rc_first_pct: '6', rc_repeat_pct: '2', rc_earning_months: '36', rc_agreement_months: '12', rc_max_pct: '5', rc_min_order_inr: '0', reason: 'Trying a rate above the highest' });
    expect(s1.status).toBe(302);
    expect((await incentiveRepository.settings()).rc_first_pct).toBe('3.00');
    await agent.post('/associates/rate-card-settings').type('form').send({ _csrf: csrf, associate_default_mode: 'rate_card', rc_first_pct: '3.5', rc_repeat_pct: '2', rc_earning_months: '36', rc_agreement_months: '12', rc_max_pct: '5', rc_min_order_inr: '0', reason: 'New default agreed by the MD for 2027' });
    expect((await incentiveRepository.settings()).rc_first_pct).toBe('3.50');
  });

  test('the portal shows the associate his rates, never the internal settings (D-452)', async () => {
    const today = todayIst();
    const a = await associate(addMonths(today, -2));
    await client(a, addMonths(today, -1));
    await db.execute("UPDATE associates SET portal_enabled = 1, access_level = 'full' WHERE id = :id", { id: Number(a.id) });
    const agent = request.agent(app);
    const token = await associatePortalService.issueToken(Number(a.id), 'set_password', 60);
    const pw = 'RateCard1234567';
    let csrf = csrfOf((await agent.get(`/associate/set-password/${token}`)).text);
    await agent.post(`/associate/set-password/${token}`).type('form').send({ _csrf: csrf, new_password: pw, confirm_password: pw });
    csrf = csrfOf((await agent.get('/associate/login')).text);
    await agent.post('/associate/login').type('form').send({ _csrf: csrf, email: a.email, password: pw });
    const codePage = (await agent.get('/associate/login/code')).text;
    await agent.post('/associate/login/code').type('form').send({ _csrf: csrfOf(codePage), code: codePage.match(/your login code is (\d{6})/)[1] });
    const home = await agent.get('/associate');
    expect(home.status).toBe(200);
    const clients = await agent.get('/associate/clients');
    expect(clients.status).toBe(200);
    for (const html of [home.text, clients.text]) {
      expect(html).not.toMatch(/highest commission|Highest commission|minimum order value|rc_max_pct|rc_min_order/);
    }
    expect(home.text).toContain('data-your-commission');
    expect(home.text).toContain("<b>3%</b> on a new client's first order, <b>2%</b> on that client's repeat orders, for <b>36 months</b>");
    expect(clients.text).toContain('Earns for 36 months from the first order');
  });

  test('the stages use the same words everywhere (D-453)', async () => {
    const portalRepo = require('../../src/repositories/associatePortalRepository');
    const today = todayIst();
    const a = await associate(addMonths(today, -2));
    const c = await client(a, addMonths(today, -1));
    const o = await order(c);
    await db.execute("UPDATE orders SET payment_method = 'CASH_ADVANCE', advance_pct = 30 WHERE id = :id", { id: Number(o.id) });
    const row = async (id) => db.queryOne('SELECT * FROM orders WHERE id = :id', { id });
    let cm = await portalRepo.commission(Number(a.id), await row(Number(o.id)));
    expect([cm.label, portalRepo.badge(cm)]).toEqual(["Waiting for the buyer's advance", 'waiting']);
    await db.execute('INSERT INTO order_payment_status (order_id, advance_cleared_at) VALUES (:o, NOW()) ON DUPLICATE KEY UPDATE advance_cleared_at = NOW()', { o: Number(o.id) });
    cm = await portalRepo.commission(Number(a.id), await row(Number(o.id)));
    expect([cm.label, portalRepo.badge(cm)]).toEqual(["Eligible — waiting for the buyer's full payment", 'eligible']);
    // No advance and no letter of credit: eligible only on full payment, so it waits for the buyer's payment.
    const o2 = await order(c);
    await db.execute('UPDATE orders SET advance_pct = 0 WHERE id = :id', { id: Number(o2.id) });
    expect(await portalRepo.stageBeforeFullPayment(await row(Number(o2.id)))).toBe("Waiting for the buyer's payment");
    // Earned and paid.
    expect(portalRepo.badge({ state: 'expected', label: 'Earned — to be paid on 05 Jan 2027' })).toBe('to_be_paid');
    expect(portalRepo.payoutLabel({ status: 'paid', paid_on: '2026-11-30', paid_reference: 'UTR123' }, false)).toBe('Paid on 30 Nov 2026 · bank ref UTR123');
    // Option 2: a removed client's order says why, never an internal setting.
    await rc.changeClient(c, 'remove', '', '', '', 'Buyer confirmed the associate was not involved', md);
    cm = await portalRepo.commission(Number(a.id), await row(Number(o2.id)));
    expect(cm.label).toBe('No commission — no longer your client');
  });

  test('the rule form sets Option 2 rates after a double confirmation', async () => {
    const id = (await db.execute("INSERT INTO associates (name, status, commission_mode, agreement_signed_on, email, new_client_target) VALUES ('D450 Rule Form', 'active', 'ladder', :d, :e, 3)",
      { d: addMonths(todayIst(), -1), e: `d450-rule-${crypto.randomBytes(3).toString('hex')}@email.com` })).insertId;
    const agent = await staffAgent();
    const form = (await agent.get(`/associates/${id}/commission-rule?rule=rate_card`)).text;
    expect(form).toContain('data-option2-rates');
    expect(form).toContain('data-show-when="rule=rate_card"');
    expect(form).toContain('data-show-when="rule=ladder|own_ladder"'); // the top-rate box only for the ladder rules
    const csrf = csrfOf(form);
    const fields = { _csrf: csrf, rule: 'rate_card', rc_first_pct: '4', rc_repeat_pct: '2.5', rc_earning_months: '24', rc_agreement_months: '12', reason: 'Agreed rates for this associate' };
    const check = await agent.post(`/associates/${id}/commission-rule`).type('form').send(fields);
    expect(check.text).toContain('Check before saving');
    expect(check.text).toContain('Option 2 — per-client rate card: 4% first order, 2.5% repeat orders, 24 months; 12-month agreement');
    expect((await associateRepository.find(id)).commission_mode).toBe('ladder'); // nothing saved yet
    const over = await agent.post(`/associates/${id}/commission-rule`).type('form').send({ ...fields, rc_first_pct: '6' });
    expect(over.text || '').not.toContain('Check before saving'); // above the highest % is refused before the check page
    await agent.post(`/associates/${id}/commission-rule`).type('form').send({ ...fields, confirmed: '1', checked: '1' });
    const a = await associateRepository.find(id);
    expect(a.commission_mode).toBe('rate_card');
    const p = await rc.currentPeriod(a);
    expect([Number(p.first_pct), Number(p.repeat_pct), Number(p.earning_months)]).toEqual([4, 2.5, 24]);
    expect(Number(a.new_client_target)).toBe(3); // the hidden top-rate box keeps the stored number
  });

  test('a brand sets its own defaults', async () => {
    const brand = (await db.execute(
      "INSERT INTO associate_brands (name, code, tagline) VALUES (:n, :c, 'a division of NexaCrest International Private Limited')",
      { n: `D450 Brand ${crypto.randomBytes(2).toString('hex')}`, c: `b${crypto.randomInt(1000, 9999)}` },
    )).insertId;
    await db.execute("INSERT INTO associate_brand_settings (brand_id, setting_key, setting_value) VALUES (:b, 'rc_first_pct', '4.00'), (:b, 'default_mode', 'ladder')", { b: brand });
    brands.reset();
    expect(await rc.defaultMode(brand)).toBe('ladder');
    let a = await associate('2027-01-01');
    await db.execute('UPDATE associates SET brand_id = :b WHERE id = :id', { b: brand, id: Number(a.id) });
    a = await associateRepository.find(Number(a.id));
    expect((await rc.defaultCard(a)).first_pct).toBe(4);
    expect((await rc.defaultCard(a)).repeat_pct).toBe(2); // not set by the brand: the company value
  });
});
