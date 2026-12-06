'use strict';

const bcrypt = require('bcrypt');
const crypto = require('crypto');
const request = require('supertest');
const app = require('../../src/server');
const db = require('../../src/config/db');
const associateRepository = require('../../src/repositories/associateRepository');
const associateDocumentRepository = require('../../src/repositories/associateDocumentRepository');
const staffView = require('../../src/services/associateStaffView');
const { createTestFile } = require('../support/fixtures');

/**
 * Port of AssociateStaffPageD468Test.php. D-468 (owner 4 Dec 2026: "build staff associate page now"):
 * "Next step to make him Active", five key facts, "Waiting for you", and tabs on the staff associate page.
 */
describe('D-468 staff associate page', () => {
  const PASSWORD = 'JestD468Staff!1';
  const csrfOf = (html) => html.match(/name="_csrf"\s+value="([^"]+)"/)[1];

  afterAll(async () => {
    await db.pool.end();
  });

  it('shortens labels and knows which next steps are staff actions', () => {
    expect(staffView.shortLabel('ID proof (Aadhaar card, passport or other ID document)')).toBe('ID proof');
    expect(staffView.STAFF_ACTIONS).toEqual(['check it', 'make it available', 'sign it for NexaCrest']); // D-475
  });

  it('shows the next step, the key facts, waiting items and the tabs', async () => {
    const role = await db.queryOne("SELECT id FROM roles WHERE name = 'Admin'");
    const email = `jest-d468-${crypto.randomBytes(4).toString('hex')}@nexacrest.test`;
    const staffId = (await db.execute(
      `INSERT INTO users (name, email, phone, password_hash, role_id, is_active, force_password_change, two_fa_enabled, is_super_admin)
       VALUES ('Jest D468 Staff', :email, NULL, :hash, :r, 1, 0, 0, 1)`,
      { email, hash: await bcrypt.hash(PASSWORD, 4), r: role.id }
    )).insertId;
    const id = await associateRepository.create({ name: `D468 Assoc ${crypto.randomBytes(2).toString('hex')}`, based_in: 'india', currency_code: 'INR',
      email: `d468-${crypto.randomBytes(4).toString('hex')}@assoc.test`, status: 'invited' }, staffId);
    await associateDocumentRepository.add(id, 'pan', await createTestFile(null, null), null, 'ABCDE1234F', true, null);

    const agent = request.agent(app);
    const csrf = csrfOf((await agent.get('/login')).text);
    await agent.post('/login').type('form').send({ _csrf: csrf, email, password: PASSWORD });
    const html = (await agent.get(`/associates/${id}`)).text;

    expect(html).toContain('<b>Next step to make the associate Active:</b>');
    expect(html).toContain('PAN card — <a href="#documents">check it</a>'); // a document to check is a link
    expect(html).toContain('Address proof — <span class="muted">waiting for the associate</span>'); // not a link
    expect(html).toContain('data-key-facts');
    expect(html).toContain('<span class="v">0 of 4 accepted</span><span class="s">1 waiting for you</span>');
    expect(html).toContain('1 document uploaded — not checked yet');
    expect(html).toContain('href="#change-status">Change status</a>');
    for (const panel of ['tab-overview', 'tab-kyc', 'tab-commission', 'tab-clients', 'tab-orders', 'tab-bank', 'tab-portal', 'tab-history']) {
      expect(html).toContain(`id="${panel}" data-page-tab-panel`);
    }
    expect(html).toContain('KYC &amp; documents <span class="portal-count">1</span>');
    expect(html).toContain('id="change-status"');
  });
});
