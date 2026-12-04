'use strict';

const crypto = require('crypto');
const fs = require('fs');
const path = require('path');
const request = require('supertest');
const bcrypt = require('bcrypt');
const app = require('../../src/server');
const db = require('../../src/config/db');
const associateEventRepository = require('../../src/repositories/associateEventRepository');
const associateRepository = require('../../src/repositories/associateRepository');
const associateCodeService = require('../../src/services/associateCodeService');
const associatePortalService = require('../../src/services/associatePortalService');
const portalView = require('../../src/services/associatePortalView');
const { createTestClient, createTestOrder } = require('../support/fixtures');

/**
 * Port of AssociatePortalRedesignD467Test.php. D-467 (owner 4 Dec 2026, mockups 2026-12-04-associate-portal approved):
 * Home (To do, Copy buttons, notices without staff-only lines), My clients (tabs, order links), My profile
 * (getting-started checklist, tabs, a button per document row).
 */
describe('D-467 associate portal redesign', () => {
  const PASSWORD = 'D467Portal1234';
  const csrfOf = (html) => html.match(/name="_csrf"\s+value="([^"]+)"/)[1];
  let tag;
  let staffId;

  afterAll(async () => {
    await db.pool.end();
  });

  beforeEach(async () => {
    tag = crypto.randomBytes(3).toString('hex').toUpperCase();
    const role = await db.queryOne("SELECT id FROM roles WHERE name = 'Admin'");
    staffId = (await db.execute(
      `INSERT INTO users (name, email, phone, password_hash, role_id, is_active, force_password_change, two_fa_enabled)
       VALUES ('Jest D467 Staff', :email, NULL, :hash, :r, 1, 0, 0)`,
      { email: `jest-d467-${crypto.randomBytes(4).toString('hex')}@nexacrest.test`, hash: await bcrypt.hash('x', 4), r: role.id }
    )).insertId;
  });

  async function associate() {
    const id = await associateRepository.create({ name: `D467 Assoc ${tag}`, based_in: 'india', currency_code: 'INR',
      email: `d467-${crypto.randomBytes(4).toString('hex')}@assoc.test`, status: 'active' }, staffId);
    await db.execute('UPDATE associates SET portal_enabled = 1 WHERE id = :id', { id });
    await associateCodeService.issue(id, `D${tag}`);
    return associateRepository.find(id);
  }

  async function portal(a) {
    const agent = request.agent(app);
    const token = await associatePortalService.issueToken(Number(a.id), 'set_password', 60);
    const csrf = csrfOf((await agent.get(`/associate/set-password/${token}`)).text);
    await agent.post(`/associate/set-password/${token}`).type('form').send({ _csrf: csrf, new_password: PASSWORD, confirm_password: PASSWORD });
    const loginCsrf = csrfOf((await agent.get('/associate/login')).text);
    await agent.post('/associate/login').type('form').send({ _csrf: loginCsrf, email: a.email, password: PASSWORD });
    const codePage = (await agent.get('/associate/login/code')).text;
    const code = codePage.match(/your login code is (\d{6})/)[1];
    await agent.post('/associate/login/code').type('form').send({ _csrf: csrfOf(codePage), code });
    return agent;
  }

  it('gets the small pieces right', () => {
    expect(portalView.stageBar(3)).toEqual(['d', 'd', 'c', '', '', '', '', '', '']);
    expect(portalView.stageBar(9, 'complete')).toEqual(Array(9).fill('d'));
    expect(portalView.isStaffOnlyEvent('portal_invite')).toBe(true);
    expect(portalView.isStaffOnlyEvent('lock_ending_30')).toBe(true);
    expect(portalView.isStaffOnlyEvent('registered_client')).toBe(false);
    expect(portalView.statusChip('invited')).toEqual(['chip-wait', 'Getting started']);
    expect(portalView.kycHelp('id', false)).toBe('Passport, national ID card, residence permit or driving licence.');
    for (const js of ['PHP_MySQL_Version/public_html/assets/js/app.js', 'NODE_MySQL_Version/app/public/js/app.js']) {
      const s = fs.readFileSync(path.join(__dirname, '../../../..', js), 'utf8');
      expect(s).toContain("document.querySelectorAll('[data-page-tabs]')");
      expect(s).toContain("link.getAttribute('data-fill')");
    }
  });

  it('shows To do, Copy buttons and only the notices meant for him on Home', async () => {
    const a = await associate();
    await associateEventRepository.add(Number(a.id), 'portal_invite', `Set-password link e-mailed ${tag}.`);
    for (let i = 1; i <= 7; i += 1) {
      await associateEventRepository.add(Number(a.id), 'registered_client', `Client notice ${tag} #${i}.`);
    }
    const agent = await portal(a);
    const html = (await agent.get('/associate')).text;
    expect(html).toContain('data-status-chip>Active</span>');
    expect(html).toContain('<b>Complete your profile and documents</b>');
    expect(html).toContain('href="/associate/profile#kyc">Open my documents</a>');
    expect(html).toContain('<b>Add your bank details</b>'); // active, no bank details yet
    expect(html).toContain('href="/associate/clients#invite">Invite clients</a>'); // D-479: no code or quotation link to copy
    expect(html).toContain('href="/associate" class="is-current" aria-current="page"');
    expect(html).not.toContain(`Set-password link e-mailed ${tag}`); // a line written for staff
    expect(html).toContain(`Client notice ${tag} #7.`);
    expect(html).not.toContain(`Client notice ${tag} #2.`); // 5 notices at first
    expect(html).toContain('href="/associate?notices=all#notices">All notices</a>');
    expect((await agent.get('/associate?notices=all')).text).toContain(`Client notice ${tag} #1.`);
  });

  it('has tabs on My clients, and each order is a link', async () => {
    const a = await associate();
    const client = await createTestClient();
    await db.execute('UPDATE clients SET associate_id = :a, associate_registered_on = CURDATE() WHERE id = :c', { a: a.id, c: client });
    const order = await createTestOrder(client);
    const html = (await (await portal(a)).get('/associate/clients')).text;
    expect(html).toContain('data-page-tabs');
    expect(html).not.toContain('id="code" data-page-tab-panel'); // D-479: no "My code" tab
    for (const panel of ['clients', 'invite', 'links']) {
      expect(html).toContain(`id="${panel}" data-page-tab-panel`);
    }
    expect(html).toContain(`<a href="/associate/orders/${order}">`);
    expect(html).toContain('class="is-current" aria-current="page">My clients</a>');
    // D-479: only the link for one buyer; his code is shown on My profile as his reference.
    expect(html).toContain('Invite clients: a link for each buyer'); // D-480 heading
    expect(html).not.toContain('quotation-details?code=');
    const profile = (await (await portal(a)).get('/associate/profile')).text;
    expect(profile).toContain('<tr data-associate-code><th>Associate code</th>');
    expect(profile).toContain(`<code>${a.personal_code}</code>`);
    expect(profile).toContain('your reference, printed on your agreement');
  });

  it('has the checklist, the tabs and a button per document on My profile', async () => {
    const a = await associate();
    const html = (await (await portal(a)).get('/associate/profile')).text;
    expect(html).toContain('<b>Getting started — 0 of 5 done</b>');
    for (const panel of ['contact', 'kyc', 'agreement', 'bank', 'commission']) {
      expect(html).toContain(`id="${panel}" data-page-tab-panel`);
    }
    expect(html).toContain('href="#upload-document" data-fill="kind=pan">Upload</a>');
    expect(html).toContain('data-fill="kind=video_kyc">Record or upload video</a>');
    expect(html).toContain('A clear photo or scan of the front of your PAN card.');
    expect(html).toContain('>My profile</a>');
  });

  test('D-484: money shows rupees first with the order currency in brackets, on his screens', async () => {
    // Owner 4 Dec 2026: "can we show INR and USD in bracket"; "A, go ahead". The printable statement is unchanged.
    const a = await associate();
    const agent = await portal(a);
    expect((await agent.get('/associate')).text.split('₹0.00 <small class="fc-bracket">(USD 0.00)</small>').length - 1).toBe(3);
    const { createTestClient, createTestOrder } = require('../support/fixtures');
    const order = await createTestOrder(await createTestClient());
    const month = new Date(Date.now() + 5.5 * 3600000).toISOString().slice(0, 7);
    await db.execute(`INSERT INTO incentive_payouts (order_id, payee_kind, associate_id, role, amount_inr, amount_fc, currency_code, incentive_month, status, fixed_rate, fixed_on)
      VALUES (:o, 'associate', :a, 'associate', 100800, 1200, 'USD', :m, 'due', 84, CURDATE())`, { o: order, a: a.id, m: month });
    expect((await agent.get('/associate')).text).toContain('₹1,00,800.00 <small class="fc-bracket">(USD 1,200.00)</small>');
    expect((await agent.get('/associate')).text).toContain("data-fx-note>Each amount is fixed in ₹ at the exchange rate of that buyer's payment — see each order.</p>");
    const list = (await agent.get('/associate/commission')).text;
    expect(list).toContain('<span data-inr-first>₹1,00,800.00 <small class="fc-bracket">(USD 1,200.00)</small></span>');
    expect(list).toContain('Waiting to be paid: <b>₹1,00,800.00 <small class="fc-bracket">(USD 1,200.00)</small></b>');
    // Printable statement and CSV: rupees first too (owner confirmed twice, 4 Dec 2026).
    const print = (await agent.get('/associate/commission?print=1')).text;
    expect(print).toContain('Waiting to be paid: <b>₹1,00,800.00 <small class="fc-bracket">(USD 1,200.00)</small></b>');
    expect(print).toContain('<span data-inr-first>₹1,00,800.00 <small class="fc-bracket">(USD 1,200.00)</small></span>');
    const csvText = (await agent.get('/associate/commission?format=csv')).text;
    expect(csvText.replace(/"/g, '')).toContain(',Order,Client,You are paid (INR, fixed),Commission (order currency),Currency,');
    expect(csvText).toMatch(/,100800(\.00)?,1200(\.00)?,USD,/); // the rupee amount first in each row
  });

  test('D-484: each order shows ₹ first once fixed, the order currency until the buyer has paid in full', async () => {
    const render = (o) => new Promise((ok, no) => app.render('associate_portal/_commission_cell.njk', { o, badgeOf: () => null }, (e, h) => (e ? no(e) : ok(h))));
    const fixed = await render({ currency_code: 'USD', commission: { amount: 1200, rate_text: '3%', fixed_inr: 100800, fixed_rate: 84, state: 'earned' } });
    expect(fixed).toContain('<span data-inr-first>₹1,00,800.00 <small class="fc-bracket">(USD 1,200.00)</small></span> <small class="muted">(3%)</small>');
    const later = await render({ currency_code: 'USD', commission: { amount: 1200, rate_text: '3%', fixed_inr: null, fixed_rate: null, state: 'expected' } });
    expect(later).toContain('USD 1,200.00 <small class="muted" data-inr-later>— in ₹ once the buyer has paid in full</small>');
    expect(later).not.toContain('₹1');
  });
});
