'use strict';

// Approving a document's last review renders its PDF — puppeteer is stubbed under Jest.
jest.mock('../../src/services/pdfRenderService', () => ({
  renderPdfFromHtml: jest.fn().mockResolvedValue(Buffer.from('%PDF-fake')),
}));

const os = require('os');
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const bcrypt = require('bcrypt');
const request = require('supertest');
const app = require('../../src/server');
const db = require('../../src/config/db');
const { todayIst } = require('../../src/helpers/dbDateTime');
const { completeAssociateKyc, createTestClient, createTestOrder, createTestFile, createTestDocument, pinWorkedExamplePricing, resetPricingSettings, configureProductForQuoting, baseSpecJson, soldAs } = require('../support/fixtures');

/**
 * Port of RouteBehaviourTest.php. QA Round 6, Batch 5 (R5-14): QA found 124
 * routes that no PHPUnit, Jest or e2e test exercised. routeMatrix.test.js
 * already proves every one of them refuses a user without the permission;
 * this drives each of them through the real app as a user who holds the
 * permission and checks what the route actually does — the record changed,
 * the audit row written, the page shown — and that a missing id is answered
 * as not found with nothing written.
 */
describe('Route behaviour (QA Round 6, R5-14)', () => {
  afterAll(async () => {
    await db.pool.end();
  });

  const PNG = Buffer.from('89504e470d0a1a0a0000000d49484452000000010000000108060000001f15c4890000000d49444154789c63f80f00000101000518d84e0000000049454e44ae426082', 'hex');
  const csrfOf = (html) => (html.match(/name="_csrf"\s+value="([^"]+)"/) || [])[1];
  const value = async (sql, params = {}) => {
    const row = await db.queryOne(sql, params);
    return row ? Object.values(row)[0] : null;
  };
  const insert = async (table, row) => (await db.execute(
    `INSERT INTO ${table} (${Object.keys(row).join(', ')}) VALUES (${Object.keys(row).map((k) => `:${k}`).join(', ')})`, row
  )).insertId;
  const audits = async (action, entityId = null) => Number(await value(
    `SELECT COUNT(*) AS n FROM audit_log WHERE action_type = :action${entityId === null ? '' : ' AND entity_id = :id'}`, { action, id: entityId }
  ));
  const tmpFile = (ext, bytes) => {
    const file = path.join(os.tmpdir(), `route-behaviour-${crypto.randomBytes(4).toString('hex')}.${ext}`);
    fs.writeFileSync(file, bytes);
    return file;
  };
  const binary = (res, cb) => {
    const chunks = [];
    res.on('data', (c) => chunks.push(c));
    res.on('end', () => cb(null, Buffer.concat(chunks)));
  };

  async function staffUser(roleName, superAdmin = false) {
    const role = await db.queryOne('SELECT id FROM roles WHERE name = :n', { n: roleName });
    const email = `jest-route-${crypto.randomBytes(4).toString('hex')}@nexacrest.test`;
    const id = (await db.execute(
      `INSERT INTO users (name, email, phone, password_hash, role_id, is_active, force_password_change, two_fa_enabled, is_super_admin)
       VALUES ('Route Holder', :email, NULL, :hash, :role_id, 1, 0, 0, :sa)`,
      { email, hash: await bcrypt.hash('JestRoute5!', 10), role_id: role.id, sa: superAdmin ? 1 : 0 }
    )).insertId;
    return { id, email };
  }

  /** A signed-in agent with call() → { status, body, type, flash }. */
  async function signIn(user) {
    const agent = request.agent(app);
    const csrf = csrfOf((await agent.get('/login')).text);
    const login = await agent.post('/login').type('form').send({ _csrf: csrf, email: user.email, password: 'JestRoute5!' });
    expect(login.headers.location).not.toBe('/login');
    agent.userId = user.id;
    agent.csrf = csrfOf((await agent.get('/account')).text) || csrfOf((await agent.get('/')).text);
    agent.call = async (method, url, fields = {}) => {
      const res = method === 'GET'
        ? await agent.get(url)
        : await agent.post(url).type('form').send({ _csrf: agent.csrf, ...fields });
      let type = null;
      let flash = null;
      if (res.status === 302 && res.headers.location && !/^https?:/.test(res.headers.location)) {
        // QA 13 Nov 2026 (D-362 stale test): a page can redirect again (an empty Products tab opens
        // the tab that has products, keeping the flash), so follow redirects to the page that shows it.
        let page = await agent.get(res.headers.location);
        for (let hops = 0; hops < 5 && page.status === 302 && page.headers.location && !/^https?:/.test(page.headers.location); hops++) {
          page = await agent.get(page.headers.location);
        }
        const m = page.text.match(/class="alert alert-(\w+)">([\s\S]*?)<\/div>/);
        if (m) [type, flash] = [m[1], m[2].replace(/<[^>]+>/g, '').replace(/&quot;/g, '"').replace(/&#39;/g, "'").replace(/&amp;/g, '&').trim()];
      }
      return { status: res.status, body: res.text || '', type, flash };
    };
    return agent;
  }

  let holderUser;
  let holder;
  beforeAll(async () => {
    // A Super Admin holds every permission, so one user reaches every route below.
    holderUser = await staffUser('Admin', true);
  });
  beforeEach(async () => {
    holder = await signIn(holderUser);
  });
  afterEach(async () => {
    await resetPricingSettings();
  });

  const expectPage = (r, marker, route) => {
    expect([route, r.status]).toEqual([route, 200]);
    expect([route, r.body.includes(marker)]).toEqual([route, true]);
  };
  const expectDone = (r, route, flashContains = '') => {
    expect([route, r.status < 400, r.type, r.flash]).toEqual([route, true, 'success', expect.stringContaining(flashContains)]);
  };

  // ---------------------------------------------------------------- ports, routes, presets

  it('ports and port routes', async () => {
    const port = await insert('ports', { name: 'Route Test Port', city: 'Testcity', country: 'India', port_role: 'loading', is_active: 1 });
    expectPage(await holder.call('GET', '/ports/create'), 'name="port_role"', 'GET /ports/create');
    expectPage(await holder.call('GET', `/ports/${port}/edit`), 'Route Test Port', 'GET /ports/:id/edit');

    expectDone(await holder.call('POST', `/ports/${port}/update`, { name: 'Route Test Port B', city: 'Testcity', country: 'India', port_role: 'loading' }), 'POST /ports/:id/update');
    expect(await value('SELECT name FROM ports WHERE id = :id', { id: port })).toBe('Route Test Port B');
    expect(await audits('PORT_UPDATED', port)).toBe(1);

    expectDone(await holder.call('POST', `/ports/${port}/toggle`), 'POST /ports/:id/toggle');
    expect(Number(await value('SELECT is_active FROM ports WHERE id = :id', { id: port }))).toBe(0);
    expect(await audits('PORT_DEACTIVATED', port)).toBe(1);
    await holder.call('POST', `/ports/${port}/toggle`);

    const defaults = (await db.query('SELECT id FROM ports WHERE is_default = 1')).map((r) => r.id);
    expectDone(await holder.call('POST', `/ports/${port}/set-default`), 'POST /ports/:id/set-default');
    expect(Number(await value('SELECT is_default FROM ports WHERE id = :id', { id: port }))).toBe(1);
    expect(await audits('PORT_DEFAULT_CHANGED', port)).toBe(1);
    // Other test files create orders with the seeded default ports.
    await db.execute('UPDATE ports SET is_default = 0');
    if (defaults.length) await db.execute(`UPDATE ports SET is_default = 1 WHERE id IN (${defaults.map(Number).join(',')})`);

    const discharge = await insert('ports', { name: 'Route Test Discharge', port_role: 'discharge', is_active: 1 });
    const route = await insert('port_routes', { port_of_loading_id: port, port_of_discharge_id: discharge, sailing_days_min: 10, sailing_days_max: 14 });
    expectPage(await holder.call('GET', '/port-routes/create'), 'name="port_of_loading_id"', 'GET /port-routes/create');
    expectPage(await holder.call('GET', `/port-routes/${route}/edit`), 'Route Test Discharge', 'GET /port-routes/:id/edit');
    expectDone(await holder.call('POST', `/port-routes/${route}/update`, { port_of_loading_id: port, port_of_discharge_id: discharge, sailing_days_min: '12', sailing_days_max: '16' }), 'POST /port-routes/:id/update');
    expect(Number(await value('SELECT sailing_days_max FROM port_routes WHERE id = :id', { id: route }))).toBe(16);
    expect(await audits('PORT_ROUTE_UPDATED', route)).toBe(1);
  });

  it('payment presets', async () => {
    const currency = await value("SELECT id FROM currencies WHERE code = 'USD'");
    const form = (name) => ({
      preset_name: name, advance_trigger_text: 'On order confirmation', payment_method: 'CASH_ADVANCE',
      balance_trigger_option: 'A_BEFORE_SHIPMENT', balance_trigger_wording: 'Balance {days} days before shipment',
      advance_pct: '30', balance_pct: '70', balance_days: '7', currency_id: String(currency),
    });
    expectPage(await holder.call('GET', '/payment-presets'), 'Standard', 'GET /payment-presets');
    expectPage(await holder.call('GET', '/payment-presets/create'), 'name="preset_name"', 'GET /payment-presets/create');

    expectDone(await holder.call('POST', '/payment-presets', form('Route Test Preset')), 'POST /payment-presets', '30% advance');
    const id = await value("SELECT id FROM payment_presets WHERE preset_name = 'Route Test Preset'");
    expect(id).toBeGreaterThan(0);
    expect(await audits('PAYMENT_PRESET_ADDED', id)).toBe(1);

    expectPage(await holder.call('GET', `/payment-presets/${id}/edit`), 'Route Test Preset', 'GET /payment-presets/:id/edit');
    expectDone(await holder.call('POST', `/payment-presets/${id}/update`, form('Route Test Preset B')), 'POST /payment-presets/:id/update');
    expect(await value('SELECT preset_name FROM payment_presets WHERE id = :id', { id })).toBe('Route Test Preset B');
    expect(await audits('PAYMENT_PRESET_UPDATED', id)).toBe(1);

    expectDone(await holder.call('POST', `/payment-presets/${id}/toggle`), 'POST /payment-presets/:id/toggle');
    expect(Number(await value('SELECT is_active FROM payment_presets WHERE id = :id', { id }))).toBe(0);
    expect(await audits('PAYMENT_PRESET_DEACTIVATED', id)).toBe(1);
  });

  // ---------------------------------------------------------------- directories and lists

  it('logistics partners, compliance task types and holidays', async () => {
    const partner = await insert('logistics_partners', { partner_name: 'Route Test Freight Co', service_type: 'freight_forwarder', is_active: 1 });
    expectPage(await holder.call('GET', `/logistics-partners/${partner}/edit`), 'Route Test Freight Co', 'GET /logistics-partners/:id/edit');
    expectDone(await holder.call('POST', `/logistics-partners/${partner}/toggle`), 'POST /logistics-partners/:id/toggle');
    expect(Number(await value('SELECT is_active FROM logistics_partners WHERE id = :id', { id: partner }))).toBe(0);
    expect(await audits('LOGISTICS_PARTNER_DEACTIVATED', partner)).toBe(1);
    expectDone(await holder.call('POST', `/logistics-partners/${partner}/delete`), 'POST /logistics-partners/:id/delete');
    expect(await value('SELECT id FROM logistics_partners WHERE id = :id', { id: partner })).toBeNull();
    expect(await audits('LOGISTICS_PARTNER_DELETED', partner)).toBe(1);

    const task = await insert('compliance_task_types', { name: 'Route Test Task', is_active: 1 });
    expectPage(await holder.call('GET', '/compliance-task-types/create'), 'name="name"', 'GET /compliance-task-types/create');
    expectPage(await holder.call('GET', `/compliance-task-types/${task}/edit`), 'Route Test Task', 'GET /compliance-task-types/:id/edit');
    expectDone(await holder.call('POST', `/compliance-task-types/${task}/update`, { name: 'Route Test Task B' }), 'POST /compliance-task-types/:id/update');
    expect(await value('SELECT name FROM compliance_task_types WHERE id = :id', { id: task })).toBe('Route Test Task B');
    expect(await audits('COMPLIANCE_TASK_TYPE_UPDATED', task)).toBe(1);
    expectDone(await holder.call('POST', `/compliance-task-types/${task}/delete`), 'POST /compliance-task-types/:id/delete');
    expect(await value('SELECT id FROM compliance_task_types WHERE id = :id', { id: task })).toBeNull();
    expect(await audits('COMPLIANCE_TASK_TYPE_DELETED', task)).toBe(1);

    const holiday = await insert('company_holidays', { holiday_date: '2031-01-26', description: 'Route Test Day' });
    expectDone(await holder.call('POST', `/holidays/${holiday}/update`, { holiday_date: '2031-01-27', description: 'Route Test Day B' }), 'POST /holidays/:id/update');
    expect(await value("SELECT DATE_FORMAT(holiday_date, '%Y-%m-%d') AS d FROM company_holidays WHERE id = :id", { id: holiday })).toBe('2031-01-27');
    expectDone(await holder.call('POST', `/holidays/${holiday}/delete`), 'POST /holidays/:id/delete');
    expect(await value('SELECT id FROM company_holidays WHERE id = :id', { id: holiday })).toBeNull();
    expect(await audits('HOLIDAY_REMOVED', holiday)).toBe(1);
  });

  it('HS codes', async () => {
    const code = await insert('hs_codes', { code: '99887766', description: 'Route test goods', is_active: 1 });
    expectDone(await holder.call('POST', `/hs-codes/${code}/toggle`), 'POST /hs-codes/:id/toggle');
    expect(Number(await value('SELECT is_active FROM hs_codes WHERE id = :id', { id: code }))).toBe(0);
    expect(await audits('HS_CODE_TOGGLED', code)).toBe(1);
    expectDone(await holder.call('POST', `/hs-codes/${code}/delete`), 'POST /hs-codes/:id/delete');
    expect(await value('SELECT id FROM hs_codes WHERE id = :id', { id: code })).toBeNull();
    expect(await audits('HS_CODE_DELETED', code)).toBe(1);

    const bulkBefore = await audits('HS_CODE_BULK_IMPORTED');
    await holder.call('POST', '/hs-codes/bulk-import', { bulk_codes: '99887711, Route bulk one\n99887712, Route bulk two' });
    expect(Number(await value("SELECT COUNT(*) AS n FROM hs_codes WHERE code IN ('99887711', '99887712')"))).toBe(2);
    expect(await audits('HS_CODE_BULK_IMPORTED')).toBe(bulkBefore + 1);

    const guideBefore = await audits('HS_CODE_GUIDE_IMPORTED');
    await holder.call('POST', '/hs-codes/product-guide', { bulk_guide: 'Route guide product\t99887711\ta note' });
    const guide = await value("SELECT id FROM hs_code_product_examples WHERE product_description = 'Route guide product'");
    expect(guide).toBeGreaterThan(0);
    expect(await audits('HS_CODE_GUIDE_IMPORTED')).toBe(guideBefore + 1);
    expectDone(await holder.call('POST', `/hs-codes/product-guide/${guide}/delete`), 'POST /hs-codes/product-guide/:id/delete');
    expect(await value('SELECT id FROM hs_code_product_examples WHERE id = :id', { id: guide })).toBeNull();
    expect(await audits('HS_CODE_GUIDE_DELETED', guide)).toBe(1);
  });

  it('reference library', async () => {
    const category = await insert('reference_library_categories', { name: 'Route Test Category' });
    expectDone(await holder.call('POST', `/reference-docs/categories/${category}/update`, { name: 'Route Test Category B', required_permission: '' }), 'POST /reference-docs/categories/:id/update');
    expect(await value('SELECT name FROM reference_library_categories WHERE id = :id', { id: category })).toBe('Route Test Category B');
    expect(await audits('REFERENCE_LIBRARY_CATEGORY_UPDATED', category)).toBe(1);
    expectDone(await holder.call('POST', `/reference-docs/categories/${category}/delete`), 'POST /reference-docs/categories/:id/delete');
    expect(await value('SELECT id FROM reference_library_categories WHERE id = :id', { id: category })).toBeNull();
    expect(await audits('REFERENCE_LIBRARY_CATEGORY_DELETED', category)).toBe(1);

    const doc = await insert('reference_library_documents', { title: 'Route Test Reference', content: 'Body text' });
    expectPage(await holder.call('GET', '/reference-docs/custom/create'), 'name="title"', 'GET /reference-docs/custom/create');
    expectPage(await holder.call('GET', `/reference-docs/custom/${doc}/edit`), 'Route Test Reference', 'GET /reference-docs/custom/:id/edit');
    expectDone(await holder.call('POST', `/reference-docs/custom/${doc}/delete`), 'POST /reference-docs/custom/:id/delete');
    expect(await value('SELECT id FROM reference_library_documents WHERE id = :id', { id: doc })).toBeNull();
    expect(await audits('REFERENCE_LIBRARY_DOC_DELETED', doc)).toBe(1);
  });

  // ---------------------------------------------------------------- users, roles, permissions

  it('users', async () => {
    const role = await value("SELECT id FROM roles WHERE name = 'Logistics Executive'");
    const email = `route-test-person-${crypto.randomBytes(3).toString('hex')}@nexacrest.test`;
    expectDone(await holder.call('POST', '/users/create', { name: 'Route Test Person', email, phone: '', role_id: String(role) }), 'POST /users/create', 'temporary password');
    const user = await value('SELECT id FROM users WHERE email = :email', { email });
    expect(await audits('USER_CREATED', user)).toBe(1);

    expectPage(await holder.call('GET', `/users/${user}/edit`), email, 'GET /users/:id/edit');
    expectDone(await holder.call('POST', `/users/${user}/update`, { name: 'Route Test Person B', email, phone: '', role_id: String(role) }), 'POST /users/:id/update');
    expect(await value('SELECT name FROM users WHERE id = :id', { id: user })).toBe('Route Test Person B');

    expectDone(await holder.call('POST', `/users/${user}/toggle-active`), 'POST /users/:id/toggle-active');
    expect(Number(await value('SELECT is_active FROM users WHERE id = :id', { id: user }))).toBe(0);

    await db.execute('UPDATE users SET is_archived = 1 WHERE id = :id', { id: user });
    expectDone(await holder.call('POST', `/users/${user}/unarchive`), 'POST /users/:id/unarchive');
    expect(Number(await value('SELECT is_archived FROM users WHERE id = :id', { id: user }))).toBe(0);
    expect(await audits('USER_UNARCHIVED', user)).toBe(1);

    expect((await holder.call('POST', `/users/${holder.userId}/toggle-active`)).flash).toBe("You can't deactivate your own account.");
  });

  it('roles and permissions', async () => {
    const role = await insert('roles', { name: `Route Test Role ${crypto.randomBytes(3).toString('hex')}`, description: 'Test only', is_system_role: 0 });
    expectPage(await holder.call('GET', `/admin/roles/${role}/edit`), 'Route Test Role', 'GET /admin/roles/:id/edit');
    expectDone(await holder.call('POST', `/admin/roles/${role}/delete`), 'POST /admin/roles/:id/delete');
    expect(await value('SELECT id FROM roles WHERE id = :id', { id: role })).toBeNull();
    expect(await audits('ROLE_DELETED', role)).toBe(1);

    const permission = await insert('permissions', { permission_key: `route_test_${crypto.randomBytes(3).toString('hex')}`, name: 'Route Test Permission', is_system_permission: 0 });
    expectPage(await holder.call('GET', `/admin/permission-definitions/${permission}/edit`), 'Route Test Permission', 'GET /admin/permission-definitions/:id/edit');
    expectDone(await holder.call('POST', `/admin/permission-definitions/${permission}/delete`), 'POST /admin/permission-definitions/:id/delete');
    expect(await value('SELECT id FROM permissions WHERE id = :id', { id: permission })).toBeNull();
    expect(await audits('PERMISSION_DELETED', permission)).toBe(1);

    const other = await staffUser('Logistics Executive');
    const permId = await value("SELECT id FROM permissions WHERE permission_key = 'view_reports'");
    const override = await insert('user_permissions', { user_id: other.id, permission_id: permId, is_enabled: 1 });
    expectDone(await holder.call('POST', `/admin/permissions/${override}/remove`), 'POST /admin/permissions/:id/remove');
    expect(await value('SELECT id FROM user_permissions WHERE id = :id', { id: override })).toBeNull();
    expect(await audits('USER_PERMISSION_REVOKED', override)).toBe(1);
  });

  it('field protection requests and the admin overrides', async () => {
    const preset = await insert('payment_presets', {
      preset_name: `Route Protected Preset ${crypto.randomBytes(3).toString('hex')}`, advance_pct: 30, advance_trigger_text: 'On order confirmation', payment_method: 'CASH_ADVANCE',
      balance_pct: 70, balance_trigger_option: 'A_BEFORE_SHIPMENT', balance_days: 7, balance_trigger_wording: 'Balance {days} days before shipment',
      currency_id: await value("SELECT id FROM currencies WHERE code = 'USD'"), is_active: 1, is_protected: 1,
    });
    const requestUnlock = async (agent) => {
      const before = Number(await value('SELECT COALESCE(MAX(id), 0) AS m FROM field_protection_requests'));
      expectDone(await agent.call('POST', '/admin/field-protection/request', { table_name: 'payment_presets', record_id: String(preset), record_label: 'Route test preset', action: 'unlock', reason: 'Route behaviour test of the protection request' }), 'POST /admin/field-protection/request');
      return value('SELECT id FROM field_protection_requests WHERE id > :b AND record_id = :r', { b: before, r: preset });
    };
    const first = await requestUnlock(holder);
    expect(await value('SELECT status FROM field_protection_requests WHERE id = :id', { id: first })).toBe('pending');
    expect(await audits('PROTECTION_FLAG_REQUESTED', preset)).toBe(1);

    // A different privileged user resolves it (maker-checker).
    const checker = await signIn(await staffUser('Admin', true));
    expectDone(await checker.call('POST', `/admin/field-protection/${first}/reject`, { resolved_reason: 'Not needed for this route test' }), 'POST /admin/field-protection/:id/reject');
    expect(await value('SELECT status FROM field_protection_requests WHERE id = :id', { id: first })).toBe('rejected');

    const second = await requestUnlock(holder);
    expectDone(await checker.call('POST', `/admin/field-protection/${second}/approve`, { resolved_reason: 'Approved for this route test' }), 'POST /admin/field-protection/:id/approve');
    expect(await value('SELECT status FROM field_protection_requests WHERE id = :id', { id: second })).toBe('approved');
    expect(Number(await value('SELECT is_protected FROM payment_presets WHERE id = :id', { id: preset }))).toBe(0);

    // Overrides: one document type's minimum reviewers, the now-unprotected preset's advance text.
    const type = await db.queryOne("SELECT id, ref_format, min_reviewers_default FROM document_types WHERE code = 'ANNEXA'");
    const newMin = Number(type.min_reviewers_default) + 1;
    expectDone(await holder.call('POST', '/admin/overrides/document-types', { reason: 'Route behaviour test override', [`ref_format[${type.id}]`]: type.ref_format, [`min_reviewers[${type.id}]`]: String(newMin) }), 'POST /admin/overrides/document-types', '1 document type');
    expect(Number(await value('SELECT min_reviewers_default FROM document_types WHERE id = :id', { id: type.id }))).toBe(newMin);
    await db.execute('UPDATE document_types SET min_reviewers_default = :m WHERE id = :id', { m: type.min_reviewers_default, id: type.id });

    const open = await db.queryOne('SELECT * FROM payment_presets WHERE id = :id', { id: preset });
    expectDone(await holder.call('POST', '/admin/overrides/payment-presets', {
      reason: 'Route behaviour test override',
      [`advance_pct[${preset}]`]: String(Number(open.advance_pct)), [`balance_pct[${preset}]`]: String(Number(open.balance_pct)),
      [`advance_trigger_text[${preset}]`]: 'Route test advance wording', [`balance_trigger_option[${preset}]`]: open.balance_trigger_option,
      [`balance_days[${preset}]`]: String(open.balance_days),
    }), 'POST /admin/overrides/payment-presets', '1 payment preset');
    expect(await value('SELECT advance_trigger_text FROM payment_presets WHERE id = :id', { id: preset })).toBe('Route test advance wording');
  });

  // ---------------------------------------------------------------- company settings pages

  it('settings pages and signatories', async () => {
    expectPage(await holder.call('GET', '/ui-templates'), '<form', 'GET /ui-templates');
    expectPage(await holder.call('GET', '/watermarks'), '<form', 'GET /watermarks');
    const template = await value('SELECT id FROM email_templates ORDER BY id LIMIT 1');
    expectPage(await holder.call('GET', `/email-templates/${template}/edit`), 'name="subject"', 'GET /email-templates/:id/edit');

    const designation = await value('SELECT id FROM designations ORDER BY id LIMIT 1');
    const person = (await staffUser('Admin')).id;
    expectDone(await holder.call('POST', `/signatories/users/${person}/eligibility`, { eligible: '1', designation_id: String(designation) }), 'POST /signatories/users/:id/eligibility');
    expect(Number(await value('SELECT is_signatory_eligible FROM users WHERE id = :id', { id: person }))).toBe(1);
    const previousDefault = await value('SELECT user_id FROM company_default_signatory WHERE id = 1');
    expectDone(await holder.call('POST', '/signatories/global-default', { user_id: String(person) }), 'POST /signatories/global-default');
    expect(await value('SELECT user_id FROM company_default_signatory WHERE id = 1')).toBe(person);
    // Other test files generate documents signed by the seeded default.
    if (previousDefault) await db.execute('UPDATE company_default_signatory SET user_id = :u WHERE id = 1', { u: previousDefault });

    const asset = await insert('user_signature_assets', { user_id: person, asset_kind: 'signature', label: 'Route test signature', server_path: tmpFile('png', PNG), mime_type: 'image/png', is_active: 1 });
    const preview = await holder.get(`/signatories/user-assets/${asset}/preview`).buffer(true).parse(binary);
    expect(preview.status).toBe(200);
    expect(Buffer.compare(preview.body, PNG)).toBe(0);

    const old = await insert('assets', { asset_type: 'logo', name: 'Route test old logo', server_path: tmpFile('png', PNG), mime_type: 'image/png', is_active: 0 });
    expectDone(await holder.call('POST', `/company-assets/${old}/delete`), 'POST /company-assets/:id/delete');
    expect(await value('SELECT id FROM assets WHERE id = :id', { id: old })).toBeNull();
    expect(await audits('ASSET_DELETED', old)).toBe(1);
  });

  // The /sample-data routes are checked in sampleDataLoadClear.test.js: Jest runs
  // test files side by side, and loading or clearing the sample set here would
  // race that file's own load/clear checks.
  it('test mode and the Super Admin flag', async () => {
    expectPage(await holder.call('GET', '/test-mode'), 'Test Mode', 'GET /test-mode');

    const target = (await staffUser('Admin')).id;
    expectDone(await holder.call('POST', '/super-admin/set-permanent', { target_id: String(target), is_super_admin: '1', reason: 'Route behaviour test promotion' }), 'POST /super-admin/set-permanent', 'promoted');
    expect(Number(await value('SELECT is_super_admin FROM users WHERE id = :id', { id: target }))).toBe(1);
  });

  // ---------------------------------------------------------------- product catalogue

  it('product catalogue', async () => {
    const hs = await value('SELECT code FROM hs_codes WHERE is_active = 1 ORDER BY id LIMIT 1');
    const name = `Route Test Granite ${crypto.randomBytes(3).toString('hex')}`;
    const form = (n) => ({ name: n, specifications: '1200 x 600 mm', hs_code: hs, origin: 'India', is_active: '1' });
    expectDone(await holder.call('POST', '/products/create', form(name)), 'POST /products/create');
    const product = await value('SELECT id FROM catalog_products WHERE name = :n', { n: name });
    expect(await audits('PRODUCT_CREATED', product)).toBe(1);

    expectPage(await holder.call('GET', `/products/${product}`), name, 'GET /products/:id');
    expectPage(await holder.call('GET', `/products/${product}/edit`), name, 'GET /products/:id/edit');
    expectDone(await holder.call('POST', `/products/${product}/update`, form(`${name} B`)), 'POST /products/:id/update');
    expect(await value('SELECT name FROM catalog_products WHERE id = :id', { id: product })).toBe(`${name} B`);

    expectDone(await holder.call('POST', `/products/${product}/misc-charges/add`, { label: 'Route crating', amount: '250' }), 'POST /products/:id/misc-charges/add');
    const charge = await value('SELECT id FROM catalog_product_misc_charges WHERE product_id = :p', { p: product });
    expectDone(await holder.call('POST', `/products/misc-charges/${charge}/delete`), 'POST /products/misc-charges/:id/delete');
    expect(await value('SELECT id FROM catalog_product_misc_charges WHERE id = :id', { id: charge })).toBeNull();
    expect(await audits('PRODUCT_MISC_CHARGE_DELETED', charge)).toBe(1);

    const supplier = { supplier_name: 'Route Quarry One', fob_source: 'direct', fob_value: '40' };
    expectDone(await holder.call('POST', `/products/${product}/suppliers/add`, supplier), 'POST /products/:id/suppliers/add');
    expectDone(await holder.call('POST', `/products/${product}/suppliers/add`, { ...supplier, supplier_name: 'Route Quarry Two' }), 'second supplier');
    const [one, two] = (await db.query('SELECT id FROM catalog_product_suppliers WHERE product_id = :p ORDER BY id', { p: product })).map((r) => r.id);
    expectDone(await holder.call('POST', `/products/suppliers/${two}/update`, { ...supplier, supplier_name: 'Route Quarry Two B' }), 'POST /products/suppliers/:id/update');
    expect(await value('SELECT supplier_name FROM catalog_product_suppliers WHERE id = :id', { id: two })).toBe('Route Quarry Two B');
    expectDone(await holder.call('POST', `/products/suppliers/${two}/set-primary`), 'POST /products/suppliers/:id/set-primary');
    expect(Number(await value('SELECT is_primary FROM catalog_product_suppliers WHERE id = :id', { id: two }))).toBe(1);
    expect(Number(await value('SELECT is_primary FROM catalog_product_suppliers WHERE id = :id', { id: one }))).toBe(0);
    expectDone(await holder.call('POST', `/products/suppliers/${one}/delete`), 'POST /products/suppliers/:id/delete');
    expect(await value('SELECT id FROM catalog_product_suppliers WHERE id = :id', { id: one })).toBeNull();

    // An upload with no file is refused and nothing is stored; a real image is stored and served.
    const none = await holder.call('POST', `/products/${product}/images/upload`);
    expect(none.flash).toBe('No file was uploaded, or the upload failed.');
    expect(Number(await value('SELECT COUNT(*) AS n FROM catalog_product_images WHERE product_id = :p', { p: product }))).toBe(0);
    const up = await holder.post(`/products/${product}/images/upload`).field('_csrf', holder.csrf).attach('image', PNG, { filename: 'route.png', contentType: 'image/png' });
    expect(up.status).toBe(302);
    const image = await value('SELECT id FROM catalog_product_images WHERE product_id = :p', { p: product });
    expect(image).toBeGreaterThan(0);
    const view = await holder.get(`/products/images/${image}/view`).buffer(true).parse(binary);
    expect(Buffer.compare(view.body, PNG)).toBe(0);
    expectDone(await holder.call('POST', `/products/images/${image}/delete`), 'POST /products/images/:id/delete');
    expect(await value('SELECT id FROM catalog_product_images WHERE id = :id', { id: image })).toBeNull();

    // Owner (12 Nov 2026): an active product is deactivated before it can be deleted.
    expectDone(await holder.call('POST', `/products/${product}/deactivate`), 'POST /products/:id/deactivate');
    expect(await audits('PRODUCT_DEACTIVATED', product)).toBe(1);
    expectDone(await holder.call('POST', `/products/${product}/delete`), 'POST /products/:id/delete');
    expect(await audits('PRODUCT_DELETED', product)).toBe(1);
  });

  // ---------------------------------------------------------------- clients, suppliers, associates

  it('clients, suppliers and associates', async () => {
    const client = await createTestClient();
    const company = await value('SELECT company_legal_name FROM clients WHERE id = :id', { id: client });
    expectPage(await holder.call('GET', `/clients/${client}/edit`), company, 'GET /clients/:id/edit');
    const number = `RT-OVR-${crypto.randomBytes(3).toString('hex').toUpperCase()}`;
    expectDone(await holder.call('POST', `/clients/${client}/override-unique-number`, { client_unique_number: number, reason: 'Route behaviour test override' }), 'POST /clients/:id/override-unique-number', number);
    expect(await value('SELECT client_unique_number FROM clients WHERE id = :id', { id: client })).toBe(number);

    const inactive = await createTestClient();
    await db.execute("UPDATE clients SET company_legal_name = 'Route Dormant Buyer', is_active = 0 WHERE id = :id", { id: inactive });
    expectPage(await holder.call('GET', '/clients/inactive'), 'Route Dormant Buyer', 'GET /clients/inactive');

    const supplier = await insert('suppliers', { supplier_legal_name: 'Route Test Supplier' });
    expectDone(await holder.call('POST', `/suppliers/${supplier}/details-link`), 'POST /suppliers/:id/details-link', 'Vendor Details Link');
    expect(await audits('VENDOR_DETAILS_LINK_GENERATED', supplier)).toBe(1);

    const associate = await insert('associates', { name: 'Route Test Associate', status: 'active' });
    expectDone(await holder.call('POST', `/associates/${associate}/clients`, { client_id: String(client), registered_on: todayIst(), reason: 'Introduced at the trade fair.' }), 'POST /associates/:id/clients');
    expect(await value('SELECT associate_id FROM clients WHERE id = :id', { id: client })).toBe(associate);
    // Owner decision 1 Nov 2026 (guarantee 3): only the MD (or a Super Admin) changes the link, with a reason.
    expectDone(await holder.call('POST', `/associates/${associate}/clients/${client}/unlink`, { reason: 'Route behaviour test: the link was made by mistake.' }), 'POST /associates/:id/clients/:clientId/unlink');
    expect(await value('SELECT associate_id FROM clients WHERE id = :id', { id: client })).toBeNull();
    expect(await audits('ASSOCIATE_CLIENT_UNLINKED', client)).toBe(1);
  });

  // Owner decision 1 Nov 2026 (D-221): Admin → Self-approval rules, through the real app (the holder is a Super Admin).
  it('self-approval rules page', async () => {
    const selfApprovalRules = require('../../src/services/selfApprovalRules');
    expectPage(await holder.call('GET', '/admin/self-approval'), 'Self-approval rules', 'GET /admin/self-approval');
    const before = await selfApprovalRules.roleIds('email_send');
    const md = String(await value("SELECT id FROM roles WHERE name = 'Managing Director'"));
    try {
      // Every rule is posted as it stands (the page holds seven since QA Round 8), only e-mail sends change.
      const body = {};
      for (const rule of Object.keys(selfApprovalRules.RULES)) body[`${rule}[]`] = (await selfApprovalRules.roleIds(rule)).map(String);
      body['email_send[]'] = [md];
      expectDone(await holder.call('POST', '/admin/self-approval', body), 'POST /admin/self-approval', 'Self-approval rules saved.');
      expect(await selfApprovalRules.roleIds('email_send')).toEqual([Number(md)]);
    } finally {
      await selfApprovalRules.set('email_send', before);
    }
  });

  it('associate staff routes', async () => {
    const associateBankRepository = require('../../src/repositories/associateBankRepository');
    const associateDocumentRepository = require('../../src/repositories/associateDocumentRepository');
    const associateRepository = require('../../src/repositories/associateRepository');
    expectPage(await holder.call('GET', '/associates?view=list'), 'Associates', 'GET /associates');
    expectPage(await holder.call('GET', '/associates/new'), 'Add an associate', 'GET /associates/new');
    const email = `route-assoc-${crypto.randomBytes(4).toString('hex')}@nexacrest.test`;
    expectDone(await holder.call('POST', '/associates', { name: 'Route Associate', based_in: 'india', country: 'India', phone: '+91-0000000000', address: 'Demo residence, 2 Demo Street, Pune 411001, India', currency_code: 'INR', email, commission_mode: 'ladder' }), 'POST /associates', 'Associate "Route Associate" added.');
    const id = Number(await value('SELECT id FROM associates WHERE email = :e', { e: email }));
    expectPage(await holder.call('GET', `/associates/${id}`), 'Route Associate', 'GET /associates/:id');
    expectPage(await holder.call('GET', `/associates/${id}/edit`), 'Edit Route Associate', 'GET /associates/:id/edit');
    expectDone(await holder.call('POST', `/associates/${id}/update`, { name: 'Route Associate', based_in: 'india', country: 'India', phone: '+91-0000000000', address: 'Demo residence, 2 Demo Street, Pune 411001, India', currency_code: 'INR', email, notes: 'Route notes', commission_mode: 'ladder' }), 'POST /associates/:id/update');
    expect(await value('SELECT notes FROM associates WHERE id = :id', { id })).toBe('Route notes');
    expectPage(await holder.call('GET', '/associates/ladder'), 'When commission is paid', 'GET /associates/ladder');
    const incRepo = require('../../src/repositories/incentiveRepository');
    const payoutBefore = Object.fromEntries(Object.entries(await incRepo.settings()).filter(([k]) => ['associate_payout_run', 'associate_payout_day', 'associate_payout_cutoff_day', 'associate_payout_holiday_rule'].includes(k))); // put back after the save, for the tests that follow
    expectDone(await holder.call('POST', '/associates/ladder', { associate_tds_pct: '2.00', associate_bank_wait_days: '7', associate_commission_due_days: '30', associate_claim_hold: '1',
      associate_payout_run: 'monthly', associate_payout_cutoff_day: '1', associate_payout_day: '5', associate_counting_threshold_inr: String((await require('../../src/repositories/incentiveRepository').settings()).associate_counting_threshold_inr ?? '1300000'), // QA R11: the current minimum is sent, so the save does not ask for a ladder reason (D-442)
      associate_protection_months: '6', associate_gst_pct: '18', associate_portal_commission_months: '12',
      payout_reason: 'Route test: pay on the 5th.' }), 'POST /associates/ladder'); // D-292: a payment-run change needs a reason
    const holderId = Number(await value("SELECT id FROM users WHERE name = 'Route Holder' ORDER BY id DESC LIMIT 1")) || Number(await value('SELECT MIN(id) FROM users'));
    for (const [k, v] of Object.entries(payoutBefore)) await incRepo.setSetting(k, String(v), holderId);
    expectPage(await holder.call('GET', '/reports/associates'), 'TDS register', 'GET /reports/associates');

    let r = await holder.call('POST', `/associates/${id}/status`, { status: 'active', reason: 'Route test activation' });
    expect(r.flash).toBe('An associate becomes Active once they have confirmed their bank details and NexaCrest has verified them.');
    r = await holder.call('POST', `/associates/${id}/bank`, { holder_name: 'Route Associate', account_number: '123456789012', account_number_confirm: '123456789012', ifsc: 'HDFC0001234', bank_name: 'HDFC Bank', account_currency: 'INR' });
    expect(r.flash).toBe('Attach a cancelled cheque or a bank letter (PDF or image).');
    const bankRow = { holder_name: 'Route Associate', account_number: '123456789012', ifsc: 'HDFC0001234', swift: '', bank_name: 'HDFC Bank', bank_branch_address: '', intermediary_bank: '', account_currency: 'INR' };
    const bank = await associateBankRepository.request(id, bankRow, true, null);
    // D-293: one person verifies (default setting) — "First check" is for the two-people setting; at least two ticks.
    r = await holder.call('POST', `/associates/${id}/bank/${bank}/check`, { check_bank_proof: '1', check_phone: '1' });
    expect(r.flash).toBe('One person verifies bank details — use Verify.');
    r = await holder.call('POST', `/associates/${id}/bank/${bank}/verify`, { check_bank_proof: '1' });
    expect(r.flash).toBe('Tick at least two of the ways you checked the bank details.');
    expectDone(await holder.call('POST', `/associates/${id}/bank/${bank}/verify`, { check_bank_proof: '1', check_phone: '1' }), 'POST /associates/:id/bank/:bankId/verify', 'Verified.');
    expectPage(await holder.call('GET', `/associates/${id}/bank/${bank}/number`), '123456789012', 'GET /associates/:id/bank/:bankId/number');
    expect(await audits('ASSOCIATE_BANK_NUMBER_VIEWED', bank)).toBe(1);
    const second = await associateBankRepository.request(id, { ...bankRow, account_number: '555566667777' }, true, null);
    expectDone(await holder.call('POST', `/associates/${id}/bank/${second}/reject`, { reason: 'Name does not match the PAN.' }), 'POST /associates/:id/bank/:bankId/reject');
    // D-293: "Remind associate" while new details wait for the associate's confirmation.
    const third = await associateBankRepository.request(id, { ...bankRow, account_number: '777788889999' }, true, null);
    await associateBankRepository.markAwaiting(third, id, 7);
    expectDone(await holder.call('POST', `/associates/${id}/bank/${third}/remind`), 'POST /associates/:id/bank/:bankId/remind', 'Reminder e-mailed to the associate.');
    // D-291: the MD's commission rule page.
    expectPage(await holder.call('GET', `/associates/${id}/commission-rule`), 'Commission rule — Route Associate', 'GET /associates/:id/commission-rule');
    expectDone(await holder.call('POST', `/associates/${id}/commission-rule`, { rule: 'ladder', reason: 'Route test: keep the standard ladder.', confirmed: '1', checked: '1' }), 'POST /associates/:id/commission-rule', 'Nothing changed.');
    await completeAssociateKyc(id); // D-459: an Invited associate becomes Active only after KYC and his accepted signed agreement
    expectDone(await holder.call('POST', `/associates/${id}/status`, { status: 'active', reason: 'Route test activation' }), 'POST /associates/:id/status');

    expectDone(await holder.call('POST', `/associates/${id}/portal/invite`), 'POST /associates/:id/portal/invite',
      // D-280/D-282: the set-password link; the flash says honestly that no e-mail went (no SMTP in tests) and shows the link to copy.
      `The "set your password" e-mail could NOT be sent to ${email} — copy this link and send it yourself`);
    expectDone(await holder.call('POST', `/associates/${id}/code`, { readable: 'ROUTE' }), 'POST /associates/:id/code', 'Personal code set to NXA-ROUTE-');
    expectDone(await holder.call('POST', `/associates/${id}/portal/disable`), 'POST /associates/:id/portal/disable');
    expectDone(await holder.call('POST', `/associates/${id}/messages`, { body: 'Route test message.' }), 'POST /associates/:id/messages');
    r = await holder.call('POST', `/associates/${id}/documents`, { kind: 'pan' });
    expect(r.type).toBe('error');
    const file = await createTestFile(null, null);
    const doc = await associateDocumentRepository.add(id, 'pan', file, null, null, false, holder.userId);
    fs.writeFileSync(await value('SELECT server_path FROM file_store WHERE id = :id', { id: file }), '%PDF-1.4 PAN');
    const download = await holder.get(`/associates/${id}/documents/${doc}`).buffer(true).parse(binary);
    expect([download.status, Buffer.from(download.body).toString()]).toEqual([200, '%PDF-1.4 PAN']);
    expect((await holder.call('GET', `/associates/${id}/agreement`)).status).toBe(404);

    const order = await createTestOrder(await createTestClient());
    const payout = await insert('incentive_payouts', { order_id: order, payee_kind: 'associate', associate_id: id, role: 'associate', amount_inr: 1000, incentive_month: '2026-11' });
    expectDone(await holder.call('POST', `/associates/payouts/${payout}/hold`, { reason: 'Waiting for the invoice.' }), 'POST /associates/payouts/:payoutId/hold');
    expectDone(await holder.call('POST', `/associates/payouts/${payout}/release`), 'POST /associates/payouts/:payoutId/release');
    await db.execute("UPDATE incentive_payouts SET status = 'paid', paid_inr = 1000, paid_on = CURDATE(), paid_reference = 'UTR1' WHERE id = :id", { id: payout });
    expectDone(await holder.call('POST', `/associates/payouts/${payout}/clawback`, { amount_inr: '250', reason: 'Breach: dealt with a competitor.', takeback_kind: 'breach' }), 'POST /associates/payouts/:payoutId/clawback');
    expect(await value('SELECT amount_inr FROM incentive_payouts WHERE clawback_of_payout_id = :id', { id: payout })).toBe('-250.00');

    await associateRepository.setFields(id, { portal_enabled: 1 });
    const viewAs = await holder.get(`/associates/${id}/view-as`);
    expect([viewAs.status, viewAs.headers.location]).toEqual([302, '/associate']);
    const portal = await holder.get('/associate');
    expect([portal.status, portal.text.includes('Route Associate'), portal.text.includes('read-only')]).toEqual([200, true, true]);
  });

  // ---------------------------------------------------------------- orders

  it('order payment records and order settings', async () => {
    const order = await createTestOrder(await createTestClient());
    expectDone(await holder.call('POST', `/orders/${order}/dispute-visibility`, { dispute_button_visible_to_client: '1' }), 'POST /orders/:id/dispute-visibility');
    expect(Number(await value('SELECT dispute_button_visible_to_client FROM orders WHERE id = :id', { id: order }))).toBe(1);

    await db.execute('INSERT IGNORE INTO order_payment_status (order_id) VALUES (:o)', { o: order });
    await db.execute(`UPDATE order_payment_status SET advance_amount = 1000, advance_remittance_received_at = NOW(), advance_inr_actual = 83000,
                      balance_amount = 2000, balance_remittance_received_at = NOW(), balance_inr_actual = 166000,
                      freight_amount = 300, freight_remittance_received_at = NOW() WHERE order_id = :o`, { o: order });

    expectDone(await holder.call('POST', `/orders/${order}/payment/balance/firc`, { balance_firc_reference: 'RT-FIRC-B', balance_firc_received_at: todayIst() }), 'POST /orders/:id/payment/balance/firc');
    expect(await value('SELECT balance_firc_reference FROM order_payment_status WHERE order_id = :o', { o: order })).toBe('RT-FIRC-B');
    expectDone(await holder.call('POST', `/orders/${order}/payment/freight/firc`, { freight_firc_reference: 'RT-FIRC-F', freight_firc_received_at: todayIst() }), 'POST /orders/:id/payment/freight/firc');
    expect(await value('SELECT freight_firc_reference FROM order_payment_status WHERE order_id = :o', { o: order })).toBe('RT-FIRC-F');

    expectDone(await holder.call('POST', `/orders/${order}/payment/freight/inr-actual`, { freight_inr_actual: '24900' }), 'POST /orders/:id/payment/freight/inr-actual');
    expect(Number(await value('SELECT freight_inr_actual FROM order_payment_status WHERE order_id = :o', { o: order }))).toBe(24900);

    for (const leg of ['advance', 'balance', 'freight']) {
      expectDone(await holder.call('POST', `/orders/${order}/payment/${leg}/inr-actual/delete`), `POST /orders/:id/payment/${leg}/inr-actual/delete`);
      expect([leg, await value(`SELECT ${leg}_inr_actual FROM order_payment_status WHERE order_id = :o`, { o: order })]).toEqual([leg, null]);
    }
    expect(await audits('CA_INR_ACTUAL_DELETED', order)).toBe(3);

    expectPage(await holder.call('GET', `/orders/${order}/zoho-check`), 'Zoho', 'GET /orders/:id/zoho-check');

    const archived = await createTestOrder(await createTestClient());
    const reference = `RT-ARCHIVED-${crypto.randomBytes(3).toString('hex')}`;
    await db.execute('UPDATE orders SET is_archived = 1, order_reference = :r WHERE id = :id', { r: reference, id: archived });
    expectPage(await holder.call('GET', '/orders/archived'), reference, 'GET /orders/archived');
  });

  it('order product lines and skipping the PI form', async () => {
    const order = await createTestOrder(await createTestClient());
    const hs = await value('SELECT code FROM hs_codes WHERE is_active = 1 ORDER BY id LIMIT 1');
    const line = await insert('order_products', { order_id: order, line_no: 1, description: 'Route line', quantity: 10, unit: 'pcs', unit_price: 12, hs_code: hs });

    // D-245 P2: on a USD order a goods line is picked from Products — D-361: from a configured
    // product with an active supplier offer (₹100 a piece, so USD 15 is well above its floor);
    // D-348: with its Thickness / Size chosen.
    const picked = await require('../../src/repositories/productRepository').create({ name: `Route Picked Granite ${crypto.randomBytes(3).toString('hex')}`, specifications: 'Slab', hs_code: hs, reference_unit: 'pcs' }, holderUser.id);
    const offer = await require('../../src/repositories/productSupplierRepository').create({ product_id: picked, supplier_name: 'Route Quarry', location: null, contact_person: null, contact_phone: null, contact_email: null,
      fob_source: 'direct', fob_value: 100, factory_cost: null, transportation_cost: null, packing_cost: null, loading_cost: null, cha_cost: null, is_primary: 1, notes: null }, holderUser.id);
    await require('../../src/repositories/pricingRepository').setSupplierDates(offer, todayIst(), null);
    await configureProductForQuoting(picked, holderUser.id);
    // D-385: with its Sold as (Monument slab: per piece, so the piece's length and width too).
    expectDone(await holder.call('POST', `/orders/${order}/products/${line}`, { catalog_product_id: String(picked), description: 'Route edited line', hs_code: hs, quantity: '12', unit: 'pcs', unit_price: '15',
      piece_length_cm: '180', piece_width_cm: '80', spec_json: await baseSpecJson(picked), reason: 'Route behaviour test edit', ...await soldAs('Monument slab') }), 'POST /orders/:id/products/:productId');
    expect(await value('SELECT description FROM order_products WHERE id = :id', { id: line })).toBe('Route edited line');

    expectDone(await holder.call('POST', `/orders/${order}/products/${line}/duplicate`, { reason: 'Route behaviour test copy' }), 'POST /orders/:id/products/:productId/duplicate');
    expect(Number(await value("SELECT COUNT(*) AS n FROM order_products WHERE order_id = :o AND description LIKE 'Route edited line%'", { o: order }))).toBe(2);

    expectDone(await holder.call('POST', `/orders/${order}/products/${line}/delete`, { reason: 'Route behaviour test removal' }), 'POST /orders/:id/products/:productId/delete');
    expect(Number(await value('SELECT is_active FROM order_products WHERE id = :id', { id: line }))).toBe(0);

    expect((await holder.call('POST', `/orders/${order}/pi-form/skip`, { skip_reason: '' })).type).toBe('error');
    expect(await value('SELECT pi_form_skipped_at FROM orders WHERE id = :id', { id: order })).toBeNull();
    expectDone(await holder.call('POST', `/orders/${order}/pi-form/skip`, { skip_reason: 'Buyer sent all PI details by e-mail already' }), 'POST /orders/:id/pi-form/skip');
    expect(await value('SELECT pi_form_skipped_at FROM orders WHERE id = :id', { id: order })).not.toBeNull();
    expect(await audits('PI_FORM_SKIPPED', order)).toBe(1);
  });

  it('comment attachment download, vendor bill removal and reorder approval', async () => {
    const client = await createTestClient();
    const order = await createTestOrder(client);

    const comment = await insert('order_comments', { order_id: order, author_type: 'client', author_client_id: client, body: 'See attached' });
    const file = await createTestFile(order, client);
    await db.execute('UPDATE file_store SET server_path = :p, file_size_bytes = 19 WHERE id = :id', { p: tmpFile('pdf', '%PDF-1.4 route test'), id: file });
    await insert('order_comment_attachments', { comment_id: comment, file_store_id: file });
    const download = await holder.get(`/orders/${order}/comment-attachments/${file}/download`).buffer(true).parse(binary);
    expect(download.status).toBe(200);
    expect(download.body.toString()).toBe('%PDF-1.4 route test');

    const bill = await insert('order_vendor_bills', { order_id: order, vendor_kind: 'logistics', bill_for: 'freight', bill_no: 'RT-BILL-1', bill_date: todayIst(), taxable_inr: 1000, total_inr: 1000, created_by: holder.userId });
    const removed = await holder.call('POST', `/orders/${order}/vendor-bills/${bill}/delete`);
    expect(removed.status).toBeLessThan(400);
    expect(await value('SELECT id FROM order_vendor_bills WHERE id = :id', { id: bill })).toBeNull();
    expect(await audits('VENDOR_BILL_REMOVED', bill)).toBe(1);

    const request_ = await insert('order_reorder_requests', { client_id: client, source_order_id: order, status: 'pending' });
    const hs = await value('SELECT code FROM hs_codes WHERE is_active = 1 ORDER BY id LIMIT 1');
    expectDone(await holder.call('POST', `/reorder-requests/${request_}/approve`, { 'description[0]': 'Route reorder line', 'hs_code[0]': hs, 'quantity[0]': '5', 'unit[0]': 'pcs', 'unit_price[0]': '20' }), 'POST /reorder-requests/:id/approve', 'new order created');
    const newOrder = await value('SELECT new_order_id FROM order_reorder_requests WHERE id = :id', { id: request_ });
    expect(newOrder).toBeGreaterThan(0);
    expect(await value('SELECT description FROM order_products WHERE order_id = :o', { o: newOrder })).toBe('Route reorder line');
  });

  it("the supplier's Purchase Order download link", async () => {
    const order = await createTestOrder(await createTestClient());
    const token = crypto.randomBytes(16).toString('hex');
    const file = await createTestFile(order, null);
    await db.execute('UPDATE file_store SET server_path = :p, file_size_bytes = 20 WHERE id = :id', { p: tmpFile('pdf', '%PDF-1.4 supplier po'), id: file });
    const supplier = await insert('suppliers', { supplier_legal_name: 'Route PO Supplier' });
    await insert('order_supplier_po', {
      order_id: order, supplier_id: supplier, supplier_legal_name: 'Route PO Supplier', supplier_po_reference: 'RT-SPO-1',
      supplier_action_token_hash: crypto.createHash('sha256').update(token).digest('hex'),
      supplier_action_token_expires_at: new Date(Date.now() + 86400000),
    });
    const doc = await createTestDocument(order, 'SUPPO', 'sent');
    await db.execute('UPDATE documents SET pdf_file_id = :f WHERE id = :d', { f: file, d: doc });

    const res = await request(app).get(`/supplier-action/${token}/po-document`).buffer(true).parse(binary);
    expect(res.status).toBe(200);
    expect(res.body.toString()).toBe('%PDF-1.4 supplier po');
    const unknown = await request(app).get(`/supplier-action/${'0'.repeat(32)}/po-document`);
    expect(unknown.text).not.toContain('%PDF');
    expect(unknown.text.toLowerCase()).toContain('expired');
  });

  // ---------------------------------------------------------------- documents, reviews, amendments, e-mail

  it('reviews and cross-verification', async () => {
    const order = await createTestOrder(await createTestClient());
    const doc = await createTestDocument(order, 'QT', 'draft');
    const reviewerUser = await staffUser('Managing Director');
    expectDone(await holder.call('POST', `/documents/${doc}/reviewers`, { 'reviewer_ids[]': String(reviewerUser.id) }), 'POST /documents/:id/reviewers', 'in review');
    const review = await value('SELECT id FROM document_reviews WHERE document_id = :d AND reviewer_id = :r', { d: doc, r: reviewerUser.id });
    expect(review).toBeGreaterThan(0);

    const reviewer = await signIn(reviewerUser);
    expectDone(await reviewer.call('POST', `/reviews/${review}/approve`, { comments: 'Looks right' }), 'POST /reviews/:id/approve');
    expect(await value('SELECT status FROM document_reviews WHERE id = :id', { id: review })).toBe('approved');

    expectDone(await holder.call('POST', `/documents/${doc}/cross-verify`, { result: 'pass', comments: 'Figures match' }), 'POST /documents/:id/cross-verify');
    expect(await value('SELECT result FROM document_cross_verifications WHERE document_id = :d', { d: doc })).toBe('pass');
  });

  it('amendment reference override and signed copy', async () => {
    const order = await createTestOrder(await createTestClient());
    const reference = `RT-AMD-${crypto.randomBytes(3).toString('hex')}`;
    const amendment = await insert('amendments', { amendment_reference: reference, order_id: order, reason: 'Route test', requested_by: 'exporter', original_terms_snapshot: '{}', status: 'md_approved' });
    expectDone(await holder.call('POST', `/amendments/${amendment}/override-reference`, { amendment_reference: `${reference}-B`, reason: 'Route behaviour test override' }), 'POST /amendments/:id/override-reference', `${reference}-B`);
    expect(await value('SELECT amendment_reference FROM amendments WHERE id = :id', { id: amendment })).toBe(`${reference}-B`);

    // With no file attached the signed copy is refused and the amendment stays as it was.
    const r = await holder.call('POST', `/amendments/${amendment}/signed-copy`);
    expect(r.type).toBe('error');
    expect(await value('SELECT status FROM amendments WHERE id = :id', { id: amendment })).toBe('md_approved');
    expect(await value('SELECT signed_copy_file_id FROM amendments WHERE id = :id', { id: amendment })).toBeNull();
  });

  it('queued e-mails', async () => {
    const order = await createTestOrder(await createTestClient());
    const requester = (await staffUser('Export Executive')).id;
    const queue = (status, by) => insert('email_log', { order_id: order, recipient_email: 'buyer@route.test', subject: 'Route test', body_snapshot: 'Hello', status, requested_by: by });

    const toReject = await queue('pending_approval', requester);
    expectDone(await holder.call('POST', `/email-log/${toReject}/reject`, { reason: 'Wrong attachment for this buyer' }), 'POST /email-log/:id/reject');
    expect(await value('SELECT status FROM email_log WHERE id = :id', { id: toReject })).toBe('rejected');
    expect(await audits('EMAIL_SEND_REJECTED', toReject)).toBe(1);

    const toCancel = await queue('pending_approval', holder.userId);
    expectDone(await holder.call('POST', `/email-log/${toCancel}/cancel`, { order_id: String(order), reason: 'Buyer asked us to wait a day' }), 'POST /email-log/:id/cancel');
    expect(await value('SELECT status FROM email_log WHERE id = :id', { id: toCancel })).toBe('cancelled');

    // Send now: mail sending is off in the test database, so the attempt is made and reported.
    const toSend = await queue('approved', requester);
    const r = await holder.call('POST', `/email-log/${toSend}/send-now`);
    expect(r.flash).not.toBeNull();
    expect(await audits('EMAIL_SEND_FORCED_NOW', toSend)).toBe(1);
    expect(await value('SELECT status FROM email_log WHERE id = :id', { id: toSend })).not.toBe('approved');
  });

  // ---------------------------------------------------------------- CA module and incentives

  it('CA bank lines, expenses and export benefits', async () => {
    const expense = await insert('ca_expenses', { zoho_expense_id: `RT-EXP-${crypto.randomBytes(3).toString('hex')}`, category: 'Freight', amount: 1180, expense_date: todayIst() });
    const line = await insert('ca_bank_statement_lines', { line_hash: crypto.randomBytes(16).toString('hex'), transaction_date: todayIst(), description: 'Route test debit', debit_amount: 1180 });

    expectDone(await holder.call('POST', `/ca/bank-statement/${line}/match-expense`, { expense_id: String(expense) }), 'POST /ca/bank-statement/:id/match-expense');
    expect(await value('SELECT matched_expense_id FROM ca_bank_statement_lines WHERE id = :id', { id: line })).toBe(expense);
    expectDone(await holder.call('POST', `/ca/bank-statement/${line}/unmatch`), 'POST /ca/bank-statement/:id/unmatch');
    expect(await value('SELECT matched_expense_id FROM ca_bank_statement_lines WHERE id = :id', { id: line })).toBeNull();

    expectDone(await holder.call('POST', `/ca/expenses/${expense}/tds`, { is_tds_applicable: '1', tds_amount: '18' }), 'POST /ca/expenses/:id/tds');
    expect(Number(await value('SELECT tds_amount FROM ca_expenses WHERE id = :id', { id: expense }))).toBe(18);

    const claim = await insert('ca_export_benefits', { scheme_name: 'RoDTEP', claimed_amount: 5000, claimed_at: todayIst(), recorded_by: holder.userId });
    expectDone(await holder.call('POST', `/ca/export-benefits/${claim}/mark-received`, { received_amount: '4900', received_at: todayIst(), received_reference: 'ESCRIP-0002' }), 'POST /ca/export-benefits/:id/mark-received');
    expect(Number(await value('SELECT received_amount FROM ca_export_benefits WHERE id = :id', { id: claim }))).toBe(4900);
    expect(await audits('CA_EXPORT_BENEFIT_RECEIVED', claim)).toBe(1);
  });

  // Owner decision 2026-10-31 (option A): CA → GST refunds (LUT) — the page, a claim, a bank credit, removing a credit not yet in Zoho.
  it('GST refunds under LUT', async () => {
    const arn = `RT${Math.random().toString(16).slice(2, 12).toUpperCase()}`;
    expectDone(await holder.call('POST', '/ca/gst-refunds', { period_from: '2026-04-01', period_to: '2026-06-30', claim_arn: arn, filed_on: todayIst(), amount_claimed: '206000' }), 'POST /ca/gst-refunds');
    const claim = Number(await value('SELECT id FROM gst_refund_claims WHERE claim_arn = :arn', { arn }));
    expect(await audits('GST_REFUND_CLAIM_RECORDED', claim)).toBe(1);
    expectPage(await holder.call('GET', '/ca/gst-refunds'), arn, 'GET /ca/gst-refunds');

    expectDone(await holder.call('POST', `/ca/gst-refunds/${claim}/credits`, { amount: '185400', credited_on: todayIst(), bank_reference: 'RFD05-RT-0001', part: 'provisional' }), 'POST /ca/gst-refunds/:id/credits');
    const credit = Number(await value('SELECT id FROM gst_refund_credits WHERE claim_id = :c', { c: claim }));
    expect(await audits('GST_REFUND_CREDITED', credit)).toBe(1);
    expectDone(await holder.call('POST', `/ca/gst-refunds/credits/${credit}/delete`, {}), 'POST /ca/gst-refunds/credits/:creditId/delete');
    expect(Number(await value('SELECT COUNT(*) AS n FROM gst_refund_credits WHERE claim_id = :c', { c: claim }))).toBe(0);
  });

  it('incentive payouts paid', async () => {
    const order = await createTestOrder(await createTestClient());
    const month = todayIst().slice(0, 7);
    const payout = () => insert('incentive_payouts', { order_id: order, payee_kind: 'staff', user_id: holder.userId, role: 'sales', amount_inr: 5000, incentive_month: month, status: 'due' });

    const one = await payout();
    expectDone(await holder.call('POST', `/incentives/payouts/${one}/paid`, { month, paid_on: todayIst(), paid_inr: '5000', tds_inr: '500', paid_via: 'salary', paid_reference: 'Payroll TEST' }), 'POST /incentives/payouts/:payoutId/paid');
    expect(await value('SELECT status FROM incentive_payouts WHERE id = :id', { id: one })).toBe('paid');
    expect(Number(await value('SELECT tds_inr FROM incentive_payouts WHERE id = :id', { id: one }))).toBe(500);

    const [a, b] = [await payout(), await payout()];
    expectDone(await holder.call('POST', '/incentives/payouts/paid-all', { month, paid_on: todayIst(), 'payout_ids[]': [String(a), String(b)], paid_via: 'salary', paid_reference: 'Payroll TEST' }), 'POST /incentives/payouts/paid-all', '2 payments recorded');
    expect(Number(await value("SELECT COUNT(*) AS n FROM incentive_payouts WHERE id IN (:a, :b) AND status = 'paid'", { a, b }))).toBe(2);
  });

  // ---------------------------------------------------------------- reports

  it('report and CA pages open', async () => {
    await createTestOrder(await createTestClient());
    const pages = [
      '/reports/ageing', '/reports/aggregate', '/reports/amendments', '/reports/conversion', '/reports/disputes',
      '/reports/order-profitability', '/reports/payments', '/reports/performance', '/reports/products', '/reports/queues',
      '/reports/incentives', '/reports/incentives/to-pay', '/reports/incentives/owed', '/reports/incentives/statement',
      '/reports/staff', '/reports/suppliers', '/reports/trends',
      '/ca/bank-statement', '/ca/export-benefits', '/ca/fy-locks', '/ca/reconciliation', '/ca/reports', '/ca/tds-summary',
      '/email-approvals', '/admin/permissions',
    ];
    for (const page of pages) {
      const r = await holder.call('GET', page);
      expect([page, r.status, r.body.includes('<h1')]).toEqual([page, 200, true]);
    }

    const scheme = await value("SELECT option_value FROM dropdown_options WHERE list_key = 'export_benefit_scheme' ORDER BY id LIMIT 1");
    const reference = `RT-CLAIM-${crypto.randomBytes(3).toString('hex')}`;
    expectDone(await holder.call('POST', '/ca/export-benefits', { scheme_name: scheme, claimed_amount: '1250', claimed_at: todayIst(), reference_number: reference }), 'POST /ca/export-benefits', 'claim recorded');
    const claim = await value('SELECT id FROM ca_export_benefits WHERE reference_number = :r', { r: reference });
    expect(await audits('CA_EXPORT_BENEFIT_RECORDED', claim)).toBe(1);
  }, 240000); // walks every report page; slow when the suite runs alongside PHPUnit

  it('associate and partner edits, the balance exchange rate and a review rejection', async () => {
    const associate = await insert('associates', { name: 'Route Test Associate', based_in: 'india', currency_code: 'INR', status: 'active' });
    const rates = {};
    expectDone(await holder.call('POST', `/associates/${associate}/update`, { name: 'Route Test Associate B', based_in: 'india', country: 'India', email: `d461-${require('crypto').randomBytes(4).toString('hex')}@email.com`, phone: '+91-0000000000', address: 'Demo residence, 2 Demo Street, Pune 411001, India', currency_code: 'INR', status: 'active', commission_mode: 'ladder', ...rates }), 'POST /associates/:id/update');
    expect(await value('SELECT name FROM associates WHERE id = :id', { id: associate })).toBe('Route Test Associate B');
    expect(await audits('ASSOCIATE_UPDATED', associate)).toBe(1);

    const partner = await insert('logistics_partners', { partner_name: 'Route Test CHA', service_type: 'cha', is_active: 1 });
    expectDone(await holder.call('POST', `/logistics-partners/${partner}/update`, { partner_name: 'Route Test CHA B', service_type: 'cha' }), 'POST /logistics-partners/:id/update');
    expect(await value('SELECT partner_name FROM logistics_partners WHERE id = :id', { id: partner })).toBe('Route Test CHA B');
    expect(await audits('LOGISTICS_PARTNER_UPDATED', partner)).toBe(1);
    expectDone(await holder.call('POST', `/logistics-partners/${partner}/details-link`), 'POST /logistics-partners/:id/details-link', 'Vendor Details Link');
    expect(await audits('VENDOR_DETAILS_LINK_GENERATED', partner)).toBe(1);

    const order = await createTestOrder(await createTestClient());
    await db.execute('INSERT IGNORE INTO order_payment_status (order_id) VALUES (:o)', { o: order });
    await db.execute('UPDATE order_payment_status SET balance_amount = 2000, balance_remittance_received_at = NOW() WHERE order_id = :o', { o: order });
    expectDone(await holder.call('POST', `/orders/${order}/payment/balance/exchange-rate`, { balance_inr_unknown: '1', balance_exchange_rate: '83.25' }), 'POST /orders/:id/payment/balance/exchange-rate');
    expect(Number(await value('SELECT balance_exchange_rate FROM order_payment_status WHERE order_id = :o', { o: order }))).toBe(83.25);
    expect(await audits('CA_EXCHANGE_RATE_RECORDED', order)).toBe(1);

    const doc = await createTestDocument(order, 'QT', 'draft');
    const reviewerUser = await staffUser('Managing Director');
    expectDone(await holder.call('POST', `/documents/${doc}/reviewers`, { 'reviewer_ids[]': String(reviewerUser.id) }), 'assign a reviewer');
    const review = await value('SELECT id FROM document_reviews WHERE document_id = :d AND reviewer_id = :r', { d: doc, r: reviewerUser.id });
    const reviewer = await signIn(reviewerUser);
    expectDone(await reviewer.call('POST', `/reviews/${review}/reject`, { comments: 'The freight figure is wrong' }), 'POST /reviews/:id/reject', 'sent back');
    expect(await value('SELECT status FROM document_reviews WHERE id = :id', { id: review })).toBe('rejected');
  });

  // ---------------------------------------------------------------- missing ids

  /** A complete associate form, so the missing record is what gets refused, not a blank field. */
  const VALID_ASSOCIATE = { name: 'Route Ghost Associate', based_in: 'india', country: 'India', email: 'route-ghost@email.com', phone: '+91-0000000000', address: 'Demo residence, 2 Demo Street, Pune 411001, India', currency_code: 'INR', status: 'active', commission_mode: 'ladder' };

  /** The routes QA listed (plus five found since) whose path carries a record id. */
  const ID_ROUTES = [
    ['POST', '/admin/field-protection/:id/approve'], ['POST', '/admin/field-protection/:id/reject'],
    ['POST', '/admin/permission-definitions/:id/delete'], ['GET', '/admin/permission-definitions/:id/edit'],
    ['POST', '/admin/permissions/:id/remove'], ['POST', '/admin/roles/:id/delete'], ['GET', '/admin/roles/:id/edit'],
    ['POST', '/amendments/:id/override-reference'], ['POST', '/amendments/:id/signed-copy'],
    ['POST', '/associates/:id/clients'], ['POST', '/associates/:id/clients/:id/unlink'], ['POST', '/associates/:id/update', VALID_ASSOCIATE],
    ['POST', '/ca/bank-statement/:id/match-expense'], ['POST', '/ca/bank-statement/:id/unmatch'],
    ['POST', '/ca/expenses/:id/tds'], ['POST', '/ca/export-benefits/:id/mark-received'],
    ['POST', '/ca/gst-refunds/:id/credits'], ['POST', '/ca/gst-refunds/credits/:id/delete'],
    ['GET', '/clients/:id/edit'], ['POST', '/clients/:id/override-unique-number'],
    ['POST', '/company-assets/:id/delete'],
    ['POST', '/compliance-task-types/:id/delete'], ['GET', '/compliance-task-types/:id/edit'], ['POST', '/compliance-task-types/:id/update'],
    ['POST', '/documents/:id/cross-verify'], ['POST', '/documents/:id/reviewers'],
    ['POST', '/email-log/:id/cancel'], ['POST', '/email-log/:id/reject'], ['POST', '/email-log/:id/send-now'],
    ['GET', '/email-templates/:id/edit'],
    ['POST', '/holidays/:id/delete'], ['POST', '/holidays/:id/update'],
    ['POST', '/hs-codes/:id/delete'], ['POST', '/hs-codes/:id/toggle'], ['POST', '/hs-codes/product-guide/:id/delete'],
    ['POST', '/incentives/payouts/:id/paid'],
    ['POST', '/logistics-partners/:id/delete'], ['GET', '/logistics-partners/:id/edit'], ['POST', '/logistics-partners/:id/toggle'],
    ['POST', '/logistics-partners/:id/update'], ['POST', '/logistics-partners/:id/details-link'],
    ['GET', '/orders/:id/comment-attachments/:id/download'], ['POST', '/orders/:id/dispute-visibility'],
    ['POST', '/orders/:id/payment/advance/inr-actual/delete'], ['POST', '/orders/:id/payment/balance/firc'], ['POST', '/orders/:id/payment/balance/exchange-rate'],
    ['POST', '/orders/:id/payment/balance/inr-actual/delete'], ['POST', '/orders/:id/payment/freight/firc'],
    ['POST', '/orders/:id/payment/freight/inr-actual'], ['POST', '/orders/:id/payment/freight/inr-actual/delete'],
    ['POST', '/orders/:id/pi-form/skip'], ['POST', '/orders/:id/products/:id'], ['POST', '/orders/:id/products/:id/delete'],
    ['POST', '/orders/:id/products/:id/duplicate'], ['POST', '/orders/:id/products/:id/price-approval-request'],
    ['GET', '/orders/:id/products/:id/price-approval'], ['POST', '/orders/:id/products/:id/price-approval', { reason: 'Route behaviour test approval', decision: 'approve' }], ['POST', '/orders/:id/vendor-bills/:id/delete'], ['GET', '/orders/:id/zoho-check'],
    ['GET', '/payment-presets/:id/edit'], ['POST', '/payment-presets/:id/toggle'], ['POST', '/payment-presets/:id/update'],
    ['GET', '/port-routes/:id/edit'], ['POST', '/port-routes/:id/update'],
    ['GET', '/ports/:id/edit'], ['POST', '/ports/:id/set-default'], ['POST', '/ports/:id/toggle'], ['POST', '/ports/:id/update'],
    ['GET', '/products/:id'], ['POST', '/products/:id/delete'], ['GET', '/products/:id/edit'], ['POST', '/products/:id/images/upload'],
    ['POST', '/products/:id/misc-charges/add'], ['POST', '/products/:id/suppliers/add'], ['POST', '/products/:id/update'],
    ['POST', '/products/images/:id/delete'], ['GET', '/products/images/:id/view'], ['POST', '/products/misc-charges/:id/delete'],
    ['POST', '/products/suppliers/:id/delete'], ['POST', '/products/suppliers/:id/set-primary'], ['POST', '/products/suppliers/:id/update'],
    ['POST', '/reference-docs/categories/:id/delete'], ['POST', '/reference-docs/categories/:id/update'],
    ['POST', '/reference-docs/custom/:id/delete'], ['GET', '/reference-docs/custom/:id/edit'],
    ['POST', '/reorder-requests/:id/approve'], ['POST', '/reviews/:id/approve'], ['POST', '/reviews/:id/reject'],
    ['GET', '/signatories/user-assets/:id/preview'], ['POST', '/signatories/users/:id/eligibility'],
    ['POST', '/suppliers/:id/details-link'],
    ['GET', '/users/:id/edit'], ['POST', '/users/:id/toggle-active'], ['POST', '/users/:id/unarchive'], ['POST', '/users/:id/update'],
  ];

  // ---------------------------------------------------------------- QA Round 7: the six routes with no behaviour test

  // QA Round 7 (TEST_STATISTICS): these six routes had no behaviour test in either suite.
  it('Round 7 routes do what they say', async () => {
    const departmentRepository = require('../../src/repositories/departmentRepository');
    const orderProductRepository = require('../../src/repositories/orderProductRepository');
    const orderPaymentStatusRepository = require('../../src/repositories/orderPaymentStatusRepository');
    const purchasingRepository = require('../../src/repositories/purchasingRepository');

    const code = `RT${crypto.randomBytes(3).toString('hex').toUpperCase()}`;
    const dept = await departmentRepository.createDepartment(code, `Route Dept ${code}`, '#123456');
    expectDone(await holder.call('POST', `/admin/departments/${dept}/update`, { name: `Route Dept ${code} B`, color: '#654321', is_active: '1' }),
      'POST /admin/departments/:id/update', `Department "Route Dept ${code} B" saved.`);
    expect(await db.queryOne('SELECT name, color FROM departments WHERE id = :id', { id: dept })).toEqual({ name: `Route Dept ${code} B`, color: '#654321' });
    expect(await audits('DEPARTMENT_UPDATED', dept)).toBe(1);
    expect((await holder.call('POST', `/admin/departments/${dept}/update`, { name: 'X', color: '#654321' })).type).toBe('error');

    expectPage(await holder.call('GET', '/cockpit'), 'Management cockpit', 'GET /cockpit');

    const order = await createTestOrder(await createTestClient(), 'FOB', 'Extended Terms — Before Shipment');
    await orderProductRepository.add(order, 1, 'Black granite headstone', '60x30', 'Polished', '100', false, 'PCS', '45.00');
    await orderPaymentStatusRepository.initializeForOrder(order);
    const due = 'on shipment — within 3 Calendar Days of receiving the scanned Bill of Lading';
    expectDone(await holder.call('POST', `/orders/${order}/payment-schedule`, { milestone_pct: ['50'], milestone_due: [due] }),
      'POST /orders/:id/payment-schedule', 'Payment schedule saved: 30% advance · 50% ');
    const milestone = Number(await value('SELECT id FROM order_payment_milestones WHERE order_id = :o AND seq = 2', { o: order }));
    expect(milestone).toBeGreaterThan(0);
    expect(String(await value('SELECT balance_pct FROM orders WHERE id = :o', { o: order }))).toBe('20.00');

    await createTestDocument(order, 'PI', 'approved');
    expectDone(await holder.call('POST', `/orders/${order}/payment/milestones/${milestone}`, { amount: '2250', inr_unknown: '1', exchange_rate: '84.1', bank_reference: 'UTR-RT7', received_on: todayIst() }),
      'POST /orders/:id/payment/milestones/:milestoneId', 'bank ref UTR-RT7');
    expect(String(await value('SELECT received_amount FROM order_payment_milestones WHERE id = :m', { m: milestone }))).toBe('2250.00');
    expect(await audits('MILESTONE_PAYMENT_RECORDED', milestone)).toBe(1);

    expectDone(await holder.call('POST', `/orders/${order}/payment/milestones/${milestone}/clear`, { cleared_on: todayIst() }),
      'POST /orders/:id/payment/milestones/:milestoneId/clear', 'Milestone 2 cleared.');
    expect(String(await value('SELECT cleared_on FROM order_payment_milestones WHERE id = :m', { m: milestone })).slice(0, 10)).toBe(todayIst());
    expect(await audits('MILESTONE_PAYMENT_CLEARED', milestone)).toBe(1);
    expect((await holder.call('POST', `/orders/${order}/payment/milestones/999999999/clear`, { cleared_on: todayIst() })).status).toBe(404);

    const pr = await purchasingRepository.create(order, null, 'Route test blocks', null, 5, 'CBM', todayIst(), holder.userId, null);
    expect((await holder.call('POST', `/procurement/${pr}/cancel`, { reason: 'no' })).type).toBe('error');
    expectDone(await holder.call('POST', `/procurement/${pr}/cancel`, { reason: 'Buyer dropped this line from the order' }), 'POST /procurement/:id/cancel', `PR-${pr} cancelled.`);
    expect(await value('SELECT status FROM purchase_requirements WHERE id = :id', { id: pr })).toBe('cancelled');
    expect(await audits('PURCHASE_REQUIREMENT_CANCELLED', pr)).toBe(1);
  });

  it('document copies clean-up routes (owner points 5/8/9, 2 Nov 2026)', async () => {
    const r = await holder.call('GET', '/settings/document-cleanup');
    expectPage(r, 'Document copies clean-up', 'GET /settings/document-cleanup');
    expect(r.body).toContain('Never removed, whatever is switched on');

    // D-313: on by default since 11 Nov 2026 (90 / 365 / latest only) — the test keeps whatever is set and puts it back.
    const keep = {
      draft_days: String(await value("SELECT setting_value FROM company_settings WHERE setting_key = 'doc_cleanup_draft_days'")),
      superseded_days: String(await value("SELECT setting_value FROM company_settings WHERE setting_key = 'doc_cleanup_superseded_days'")),
      cafin_mode: String(await value("SELECT setting_value FROM company_settings WHERE setting_key = 'doc_cleanup_cafin_mode'")),
    };
    const bad = await holder.call('POST', '/settings/document-cleanup', { draft_days: '45', superseded_days: '0', cafin_mode: 'keep_all', reason: 'Save storage space now' });
    expect(bad.type).toBe('error');
    expect(await value("SELECT setting_value FROM company_settings WHERE setting_key = 'doc_cleanup_draft_days'")).toBe(keep.draft_days);

    const before = await audits('FIELD_EDIT');
    expectDone(await holder.call('POST', '/settings/document-cleanup', { draft_days: '180', superseded_days: keep.superseded_days, cafin_mode: keep.cafin_mode, reason: 'Save storage space now' }),
      'POST /settings/document-cleanup', 'Document copies clean-up settings saved.');
    expect(await value("SELECT setting_value FROM company_settings WHERE setting_key = 'doc_cleanup_draft_days'")).toBe('180');
    expect(await audits('FIELD_EDIT')).toBe(before + 1);

    expect((await holder.call('POST', '/settings/document-cleanup/run', {})).type).toBe('error');
    const runs = await audits('DOCUMENT_COPY_CLEANUP_RUN');
    expectDone(await holder.call('POST', '/settings/document-cleanup/run', { confirm_permanent: '1' }), 'POST /settings/document-cleanup/run', 'Clean-up done:');
    expect(await audits('DOCUMENT_COPY_CLEANUP_RUN')).toBe(runs + 1);

    await holder.call('POST', '/settings/document-cleanup', { ...keep, reason: 'Back to the setting before this test' });
    expect(await value("SELECT setting_value FROM company_settings WHERE setting_key = 'doc_cleanup_draft_days'")).toBe(keep.draft_days);
  });

  it('remittance difference reasons routes (owner follow-up on point 18, 2 Nov 2026)', async () => {
    const tag = Math.random().toString(16).slice(2, 8);
    const r = await holder.call('GET', '/settings/remittance-reasons');
    expectPage(r, 'Remittance difference reasons', 'GET /settings/remittance-reasons');
    expect(r.body).toContain('Reasons typed in by hand');

    expect((await holder.call('POST', '/settings/remittance-reasons', { label: `Route test reason ${tag}`, treatment: 'refund' })).type).toBe('error');
    expectDone(await holder.call('POST', '/settings/remittance-reasons', { label: `Route test reason ${tag}`, treatment: 'excess' }), 'POST /settings/remittance-reasons', 'Reason added:');
    const id = Number(await value('SELECT id FROM remittance_difference_reasons WHERE label = :l', { l: `Route test reason ${tag}` }));
    expect(await audits('REMITTANCE_REASON_ADDED', id)).toBe(1);

    expectDone(await holder.call('POST', `/settings/remittance-reasons/${id}/update`, { label: `Route test renamed ${tag}`, treatment: 'excess', sort_order: '999' }),
      'POST /settings/remittance-reasons/:id/update', 'Reason saved:');
    expect(await value('SELECT label FROM remittance_difference_reasons WHERE id = :id', { id })).toBe(`Route test renamed ${tag}`);

    expectDone(await holder.call('POST', `/settings/remittance-reasons/${id}/toggle`, {}), 'POST /settings/remittance-reasons/:id/toggle', 'is switched off');
    expect(String(await value('SELECT is_active FROM remittance_difference_reasons WHERE id = :id', { id }))).toBe('0');
    expect(await audits('REMITTANCE_REASON_DEACTIVATED', id)).toBe(1);
    await db.execute('DELETE FROM remittance_difference_reasons WHERE id = :id', { id });
  });

  it('re-push all clients and products to Zoho (D-238, 2 Nov 2026)', async () => {
    const settings = require('../../src/repositories/companySettingsRepository');
    await settings.set('zoho_sync_clients', '0');
    await settings.set('zoho_sync_products', '0');
    expect((await holder.call('POST', '/ca/zoho-sync/repush-master-data', {})).type).toBe('error');
    await settings.set('zoho_sync_clients', '1');
    const before = await audits('ZOHO_MASTER_DATA_REPUSH');
    expectDone(await holder.call('POST', '/ca/zoho-sync/repush-master-data', {}), 'POST /ca/zoho-sync/repush-master-data', 'sent to Zoho Books again');
    expect(await audits('ZOHO_MASTER_DATA_REPUSH')).toBe(before + 1);
    await settings.set('zoho_sync_clients', '0');
  });

  it('associate TDS settings and register routes (D-235, 2 Nov 2026)', async () => {
    expectPage(await holder.call('GET', '/settings/associate-tds'), 'Associate TDS', 'GET /settings/associate-tds');
    const post = { associate_tds_section: '194H', associate_tds_pct: '2', associate_tds_threshold_inr: '20000', associate_tds_no_pan_pct: '20',
      associate_15cb_required: '1', zoho_tds_tax_id: '', reason: 'Route test: CA confirmed the values.' };
    expect((await holder.call('POST', '/settings/associate-tds', { ...post, associate_tds_section: 'abc' })).type).toBe('error');
    expectDone(await holder.call('POST', '/settings/associate-tds', { ...post, associate_tds_threshold_inr: '25000' }), 'POST /settings/associate-tds', 'Saved.');
    expect(String(await value("SELECT setting_value FROM incentive_settings WHERE setting_key = 'associate_tds_threshold_inr'"))).toBe('25000');
    await holder.call('POST', '/settings/associate-tds', post);

    expectPage(await holder.call('GET', '/associates/tds'), 'TDS on associate commission', 'GET /associates/tds');
    const orderId = await createTestOrder(await createTestClient());
    const assoc = await insert('associates', { name: 'Route TDS Associate', based_in: 'india', currency_code: 'INR', email: `route-tds-${Math.random().toString(16).slice(2, 8)}@assoc.test`, status: 'active' });
    const today = new Date(Date.now() + 5.5 * 3600 * 1000).toISOString().slice(0, 10);
    const payout = await insert('incentive_payouts', { order_id: orderId, payee_kind: 'associate', associate_id: assoc, role: 'associate', amount_inr: 25000,
      incentive_month: '2026-10', status: 'paid', paid_on: today, paid_inr: 24500, tds_inr: 500, tds_rate: 2, tds_section: '194H' });
    expect((await holder.call('POST', `/associates/tds/${payout}/challan`, { tds_challan_no: 'x', tds_challan_date: today })).type).toBe('error');
    expectDone(await holder.call('POST', `/associates/tds/${payout}/challan`, { tds_challan_no: '0510308 01112026 00012', tds_challan_date: today }), 'POST /associates/tds/:payoutId/challan', 'Challan saved.');
    expect(await audits('ASSOCIATE_TDS_CHALLAN_RECORDED', payout)).toBe(1);
  });

  it('agreements register routes (owner point 4, 2 Nov 2026)', async () => {
    const supplierId = await insert('suppliers', { supplier_legal_name: 'Route Agreement Quarry', is_active: 1 });
    expectPage(await holder.call('GET', '/agreements?view=list'), 'Agreements', 'GET /agreements');
    expectPage(await holder.call('GET', `/agreements/new?party_type=supplier&party_id=${supplierId}`), 'Add an agreement', 'GET /agreements/new');
    const r = await holder.call('POST', '/agreements', { party_type: 'supplier', [`party_id_supplier`]: String(supplierId), agreement_type: 'Commercial NDA', signed_on: '2026-10-01' });
    expect(r.flash).toBe('Attach the signed copy of the agreement (PDF, Word or a scan).');
    const file = await insert('file_store', { file_origin: 'RECEIVED', server_path: tmpFile('pdf', '%PDF-1.4 route agreement'), uuid_filename: 'route-agreement.pdf', original_filename: 'nda.pdf', file_size_bytes: 24, mime_type: 'application/pdf' });
    const id = await require('../../src/repositories/agreementRepository').create({ party_type: 'supplier', party_id: supplierId, agreement_type: 'Commercial NDA', signed_on: '2026-10-01', expires_on: '2027-10-01', file_id: file }, holderUser.id);
    expectPage(await holder.call('GET', `/agreements/${id}/edit`), 'Edit an agreement', 'GET /agreements/:id/edit');
    expectDone(await holder.call('POST', `/agreements/${id}/update`, { agreement_type: 'Commercial NDA', signed_on: '2026-10-01', expires_on: '2027-12-31' }), 'POST /agreements/:id/update', 'Agreement updated.');
    expect(await value('SELECT expires_on FROM agreements WHERE id = :id', { id })).toBe('2027-12-31');
    const dl = await holder.call('GET', `/agreements/${id}/file`);
    expect(dl.status).toBe(200);
    expect(await audits('AGREEMENT_DOWNLOADED', id)).toBe(1);
    expect((await holder.call('POST', `/agreements/${id}/terminate`, { terminated_on: '2026-11-02', terminated_reason: 'x' })).type).toBe('error');
    expectDone(await holder.call('POST', `/agreements/${id}/terminate`, { terminated_on: '2026-11-02', terminated_reason: 'Route test — ended by consent' }), 'POST /agreements/:id/terminate', 'recorded as ended');
    expect(await audits('AGREEMENT_TERMINATED', id)).toBe(1);
    expectPage(await holder.call('GET', `/suppliers/${supplierId}/edit`), 'Agreements', 'supplier page card');
  });

  it('compliance tracking routes (gap-list Q-6, 2 Nov 2026)', async () => {
    const clientId = await createTestClient();
    const orderId = await createTestOrder(clientId);
    expectDone(await holder.call('POST', `/clients/${clientId}/ecgc`, { ecgc_limit_amount: '50000', ecgc_limit_currency: 'usd', ecgc_limit_ref: 'ECGC/CL/ROUTE' }), 'POST /clients/:id/ecgc', 'ECGC credit limit saved.');
    expect(await value('SELECT ecgc_limit_currency FROM clients WHERE id = :id', { id: clientId })).toBe('USD');
    expect(await audits('CLIENT_ECGC_LIMIT_SET', clientId)).toBe(1);
    expect((await holder.call('POST', `/orders/${orderId}/ecgc-declaration`, { ecgc_declared_on: '2026-11-01', ecgc_declaration_ref: 'x' })).type).toBe('error');
    expectDone(await holder.call('POST', `/orders/${orderId}/ecgc-declaration`, { ecgc_declared_on: '2026-11-01', ecgc_declaration_ref: 'ECGC/DECL/ROUTE' }), 'POST /orders/:id/ecgc-declaration', 'declaration to ECGC recorded');
    expect(await audits('ORDER_ECGC_DECLARED', orderId)).toBe(1);
    const benefitId = await insert('ca_export_benefits', { order_id: orderId, scheme_name: 'RODTEP', claimed_amount: '1000.00', claimed_at: '2026-11-01', currency_code: 'INR', recorded_by: holderUser.id });
    expectDone(await holder.call('POST', `/orders/${orderId}/export-benefits/${benefitId}/tracking`, { claim_status: 'sanctioned', sanctioned_amount: '950', sanctioned_at: '2026-11-02', claim_deadline: '2027-10-01' }), 'POST /orders/:id/export-benefits/:benefitId/tracking', 'claim updated');
    expect(await value('SELECT sanctioned_amount FROM ca_export_benefits WHERE id = :id', { id: benefitId })).toBe('950.00');
    expectPage(await holder.call('GET', '/reports/missing-ebrc'), 'Missing eBRC / FIRC', 'GET /reports/missing-ebrc');
  });

  it('line price approval routes (D-245 P2)', async () => {
    // QA 13 Nov 2026 (D-347 stale test): the D-245 worked-example settings (margin 20 %, other costs 2.5 %), all pinned.
    await pinWorkedExamplePricing();
    await db.execute("UPDATE incentive_settings SET setting_value = '1' WHERE setting_key = 'program_enabled'"); // staff floor 1,287.50 above the minimum 1,250.00
    try {
      const orderId = await createTestOrder(await createTestClient());
      const productId = await require('../../src/repositories/productRepository').create({ name: `Route Priced Granite ${Date.now()}`, specifications: 'Block', hs_code: '68022310', reference_unit: 'CBM' }, holderUser.id);
      const supplier = await require('../../src/repositories/productSupplierRepository').create({ product_id: productId, supplier_name: 'Route Quarry', location: null, contact_person: null, contact_phone: null, contact_email: null,
        fob_source: 'direct', fob_value: 80000, factory_cost: null, transportation_cost: null, packing_cost: null, loading_cost: null, cha_cost: null, is_primary: 1, notes: null }, holderUser.id);
      await require('../../src/repositories/pricingRepository').setSupplierDates(supplier, todayIst(), null);
      const orderProductRepository = require('../../src/repositories/orderProductRepository');
      const line = await orderProductRepository.add(orderId, 1, 'Route Priced Granite', null, null, '10', false, 'CBM', '1300.00', '68022310');
      await orderProductRepository.setCatalogProduct(line, productId);
      expect((await holder.call('POST', `/orders/${orderId}/products/${line}/price-approval-request`)).type).toBe('error');
      await db.execute('UPDATE order_products SET unit_price = 1260.00 WHERE id = :id', { id: line });
      expectDone(await holder.call('POST', `/orders/${orderId}/products/${line}/price-approval-request`), 'POST /orders/:id/products/:productId/price-approval-request', 'Sent to the MD');
      expectPage(await holder.call('GET', `/orders/${orderId}/products/${line}/price-approval`), 'Approve a price below the floor', 'GET /orders/:id/products/:productId/price-approval');
      expect((await holder.call('POST', `/orders/${orderId}/products/${line}/price-approval`, { reason: 'x' })).type).toBe('error');
      expectDone(await holder.call('POST', `/orders/${orderId}/products/${line}/price-approval`, { reason: 'Route test — volume order agreed', decision: 'approve' }), 'POST /orders/:id/products/:productId/price-approval', 'Price approved');
      expect(await audits('LINE_PRICE_APPROVED', line)).toBe(1);
    } finally {
      await db.execute("UPDATE incentive_settings SET setting_value = '0' WHERE setting_key = 'program_enabled'");
    }
  });

  it('every route answers a missing id as not found and writes nothing', async () => {
    // Other test files run alongside this one, so the check is on audit rows for the missing id itself.
    const auditBefore = Number(await value('SELECT COUNT(*) AS n FROM audit_log WHERE entity_id = 999999999'));
    const wrong = [];
    for (const [method, pattern, fields = {}] of ID_ROUTES) {
      const r = await holder.call(method, pattern.replace(/:id/g, '999999999'), { reason: 'Route behaviour test of a missing record', ...fields });
      const notFound = r.status === 404 || ['error', 'warning'].includes(r.type);
      if (!notFound || r.status >= 500) wrong.push(`${method} ${pattern} → ${r.status} ${r.type || ''} ${r.flash || r.body.replace(/<[^>]+>/g, ' ').trim().slice(0, 80)}`);
    }
    expect(wrong).toEqual([]);
    expect(ID_ROUTES.length).toBe(95);
    expect(Number(await value('SELECT COUNT(*) AS n FROM audit_log WHERE entity_id = 999999999'))).toBe(auditBefore);
  }, 120000);
});
