'use strict';

const fs = require('fs');
const path = require('path');
const request = require('supertest');
const app = require('../../src/server');
const db = require('../../src/config/db');
const dropdownOptionRepository = require('../../src/repositories/dropdownOptionRepository');
const dropdownOptionController = require('../../src/controllers/dropdownOptionController');
const dropdownListLabels = require('../../src/helpers/dropdownListLabels');
const flash = require('../../src/helpers/flash');
const { TEST_ADMIN_EMAIL, TEST_ADMIN_PASSWORD } = require('../support/globalSetup');

/**
 * Port of SettingsAuditOverridesAndListsTest.php. Settings audit s3 + s4 (owner "approve all",
 * 5 Dec 2026) — layout only.
 * s3: Admin overrides in D-472 page tabs (Reference numbers · Terms, legal terms & definitions ·
 *     Payment presets), no "Spec Section 13", no stray ▼, plain document names with the code in grey.
 * s4: Dropdown lists — a list picker with plain names and counts, ?list=<key> picks the list,
 *     "Save changes" / "+ Add option", and a save or add comes back on the same list.
 */
describe('Settings audit s3/s4 — Admin overrides tabs and Dropdown lists picker', () => {
  let agent;

  beforeAll(async () => {
    agent = request.agent(app);
    const loginPage = await agent.get('/login');
    const csrf = loginPage.text.match(/name="_csrf"\s+value="([^"]+)"/)[1];
    const loginRes = await agent.post('/login').type('form').send({ _csrf: csrf, email: TEST_ADMIN_EMAIL, password: TEST_ADMIN_PASSWORD });
    expect(loginRes.status).toBe(302);
  });

  afterAll(async () => {
    await db.pool.end();
  });

  it('Admin overrides is in page tabs', async () => {
    const res = await agent.get('/admin/overrides');
    expect(res.status).toBe(200);
    const html = res.text;
    expect(html).toContain('data-page-tabs');
    for (const [id, label] of [['tab-reference-numbers', 'Reference numbers'], ['tab-terms', 'Terms, legal terms &amp; definitions'], ['tab-payment-presets', 'Payment presets']]) {
      expect(html).toContain(`data-tab-target="${id}"`);
      expect(html).toContain(`>${label}</button>`);
      expect(html).toContain(`<div id="${id}" data-page-tab-panel>`);
    }
    expect(html).not.toContain('Spec Section');
    expect(html).not.toContain('<summary><h2>'); // no stray ▼ marker from a <details> summary
    expect(html).toContain('<h1>Admin overrides</h1>');
    // The three clause groups are one form (one reason) — they stay in one tab, with jump links.
    expect(html).toContain('<a href="#tc-legal-terms">Legal terms</a>');
    expect(html.split('action="/admin/overrides/tc-clauses"').length - 1).toBe(1);
    // Reference numbers: the plain document name first, the code small and grey under it.
    expect(html).toMatch(/<td>Commercial Invoice<br><small class="muted">CI<\/small><\/td>/);
    expect(html).toContain('<th>Document</th><th>Reference format</th><th>Reviewers needed</th>');
    for (const action of ['/admin/overrides/document-types', '/admin/overrides/tc-clauses', '/admin/overrides/payment-presets']) {
      expect(html).toContain(`action="${action}"`);
    }
    for (const field of ['name="ref_format[', 'name="min_reviewers[', 'name="clause_title[', 'name="clause_text[', 'name="advance_pct[', 'name="balance_trigger_option[']) {
      expect(html).toContain(field);
    }
    expect(html).toContain('<a href="/payment-presets">Lists › Payment presets</a>');
  });

  it('Dropdown lists show plain names and a picker', async () => {
    const html = (await agent.get('/admin/dropdown-options')).text;
    expect(html).toContain('<h1>Dropdown lists</h1>');
    expect(html).toContain('data-testid="list-picker"');
    expect(html).toMatch(/<a href="\/admin\/dropdown-options\?list=coo_type"[^>]*>Certificate of origin type <span class="muted small">\(\d+\)<\/span><\/a>/);
    expect(html).toContain('>Container type <span class="muted small">');
    expect(html).not.toContain('<h2>agreement_type</h2>');
    expect(html).not.toContain('Save agreement_type Changes');
    expect(html).toContain('>Save changes</button>');
    expect(html).toContain('>+ Add option</button>');
    expect(html).toContain('never deleted outright; deactivate one you no longer want instead');
    expect(html).toContain('<h2>Agreement type <small class="muted" title="Technical name">agreement_type</small></h2>');
    expect(html).toContain('placeholder="Add an option, e.g. Distribution Agreement"');
    expect(html).toContain('action="/admin/dropdown-options/agreement_type/update"');
    expect(html).not.toContain('action="/admin/dropdown-options/container_type/update"'); // one list at a time
  });

  it('?list= picks the list', async () => {
    let html = (await agent.get('/admin/dropdown-options?list=container_type')).text;
    expect(html).toContain('action="/admin/dropdown-options/container_type/update"');
    expect(html).toContain('action="/admin/dropdown-options/container_type/create"');
    expect(html).not.toContain('action="/admin/dropdown-options/agreement_type/update"');
    expect(html).toMatch(/<a href="\/admin\/dropdown-options\?list=container_type" class="active" aria-current="page">Container type/);

    html = (await agent.get('/admin/dropdown-options?list=no_such_list')).text;
    expect(html).toContain('action="/admin/dropdown-options/agreement_type/update"'); // an unknown list shows the first list
  });

  it('a save and an add return to the same list', async () => {
    const staff = await db.queryOne("SELECT id FROM users WHERE email = :e", { e: TEST_ADMIN_EMAIL });
    const listKey = `jest_test_list_${Math.random().toString(16).slice(2, 10)}`;
    const id = await dropdownOptionRepository.create(listKey, 'Row One', 1);
    const res = () => { const r = { redirectedTo: null }; r.redirect = (u) => { r.redirectedTo = u; }; return r; };
    const req = (body) => ({ user: { id: staff.id }, body, params: { listKey }, session: {} });

    const saved = res();
    const saveReq = req({ option_value: { [id]: 'Row One Renamed' }, sort_order: { [id]: '1' }, is_active: { [id]: '1' } });
    await dropdownOptionController.update(saveReq, saved);
    expect(saved.redirectedTo).toBe(`/admin/dropdown-options?list=${listKey}`);
    expect(flash.pull(saveReq)[0].message).toBe(`${dropdownListLabels.name(listKey)} updated.`);

    const added = res();
    await dropdownOptionController.create(req({ option_value: 'Row Two' }), added);
    expect(added.redirectedTo).toBe(`/admin/dropdown-options?list=${listKey}`);

    const refused = res();
    await dropdownOptionController.create(req({ option_value: '  ' }), refused);
    expect(refused.redirectedTo).toBe(`/admin/dropdown-options?list=${listKey}`);
  });

  it('plain names fall back to the key in words, and PHP uses the same wording', () => {
    expect(dropdownListLabels.name('package_type')).toBe('Packing type');
    expect(dropdownListLabels.name('something_new')).toBe('Something new');
    expect(dropdownListLabels.addPlaceholder('something_new')).toBe('Add an option, e.g. New option name');
    const seed = fs.readFileSync(path.join(__dirname, '../../../docs/seed.sql'), 'utf8');
    const keys = new Set([...seed.matchAll(/\('([a-z_]+)',\s*'[^']*',\s*\d+,\s*[01],\s*[01]\)/g), ...seed.matchAll(/'([a-z_]+)' AS list_key/g)].map((m) => m[1]));
    for (const key of keys) expect(Object.keys(dropdownListLabels.LISTS)).toContain(key);
    const php = fs.readFileSync(path.join(__dirname, '../../../../PHP_MySQL_Version/app/src/Helpers/DropdownListLabels.php'), 'utf8');
    for (const [key, [name, example]] of Object.entries(dropdownListLabels.LISTS)) {
      expect(php).toContain(`'${key}' => ['${name}', '${example}'],`);
    }
    expect((php.match(/^ {8}'[a-z_]+' => \['/gm) || []).length).toBe(Object.keys(dropdownListLabels.LISTS).length);
  });
});
