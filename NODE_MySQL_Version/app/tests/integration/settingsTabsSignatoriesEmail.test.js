'use strict';

/**
 * Settings redesign (owner 5 Dec 2026, "approve all"; mockups s5 and s6 in
 * docs/mockups/2026-12-05-settings-audit). Layout only: Signatories and E-mail settings get
 * D-472 tabs; field names, POST targets, permissions and what is saved are unchanged.
 * PHP twin: tests/Integration/SettingsTabsSignatoriesEmailTest.php.
 */
const fs = require('fs');
const path = require('path');
const request = require('supertest');
const app = require('../../src/server');
const db = require('../../src/config/db');
const salesTargetService = require('../../src/services/salesTargetService');
const { TEST_ADMIN_EMAIL, TEST_ADMIN_PASSWORD } = require('../support/globalSetup');

const escapeRe = (s) => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

describe('Settings tabs — Signatories and E-mail settings (mockups s5, s6)', () => {
  let agent;
  beforeAll(async () => {
    agent = request.agent(app);
    const csrf = (await agent.get('/login')).text.match(/name="_csrf"\s+value="([^"]+)"/)[1];
    expect((await agent.post('/login').type('form').send({ _csrf: csrf, email: TEST_ADMIN_EMAIL, password: TEST_ADMIN_PASSWORD })).status).toBe(302);
  });
  afterAll(async () => { await db.pool.end(); });

  it('Signatories has four tabs, the short help, plain document names and one Save style', async () => {
    const html = (await agent.get('/signatories')).text;
    expect(html).toContain('data-page-tabs');
    for (const [id, label] of [['sig-designations', 'Designations'], ['sig-default', 'Default signatory'], ['sig-per-doc', 'Per document'], ['sig-people', 'People &amp; signatures']]) {
      expect(html).toMatch(new RegExp(`<button type="button" class="tab-btn" data-tab-target="${id}" aria-selected="(true|false)">${escapeRe(label)}</button>`));
      expect(html).toContain(`id="${id}" data-page-tab-panel`);
    }
    expect(html).toContain('Order used: a choice made when generating &rarr; the default for that document &rarr; the default signatory.');
    expect(html).toContain('<summary>How it works</summary>');
    expect(html).toContain('href="/company-assets">Assets</a>');
    expect(html).toContain('data-table-filter="#sig-people-table"'); // Find a person (people tab)
    expect(html).toContain('id="sig-people-table"');
    expect(html).not.toContain('(global default)');
    expect(html).toContain('<option value="">Default signatory</option>');
    expect(html).not.toContain('btn-success');
    expect(html).toContain('<label style="white-space:nowrap"><input type="checkbox" name="use_designation_seal"');
    const [[amd]] = await db.pool.query("SELECT name FROM document_types WHERE code = 'AMD'");
    expect(html).toContain(`${amd.name}<br><span class="muted small">AMD</span>`);
    expect(html).not.toContain('AMD — ');
    for (const needle of ['action="/signatories/designations"', 'action="/signatories/global-default"', 'action="/signatories/document-types/', 'name="use_designation_seal"']) {
      expect(html).toContain(needle);
    }
  });

  it('every Signatories POST returns to the tab it came from', () => {
    const src = fs.readFileSync(path.join(__dirname, '../../src/controllers/signatoryController.js'), 'utf8');
    const expectTab = { createDesignation: 'sig-designations', toggleDesignation: 'sig-designations', updateDesignation: 'sig-designations', deleteDesignation: 'sig-designations',
      setEligibility: 'sig-people', uploadUserAsset: 'sig-people', deactivateUserAsset: 'sig-people', setGlobalDefault: 'sig-default', setDocumentTypeDefault: 'sig-per-doc' };
    for (const [fn, tab] of Object.entries(expectTab)) {
      const body = src.match(new RegExp(`async function ${fn}\\([\\s\\S]*?\\n}\\n`))[0];
      expect(body).not.toContain("res.redirect('/signatories');");
      expect(body).toContain(`res.redirect('/signatories#${tab}')`);
    }
  });

  it('a Per document save comes back to that tab', async () => {
    const page = await agent.get('/signatories');
    const csrf = page.text.match(/name="_csrf"\s+value="([^"]+)"/)[1];
    const [[row]] = await db.pool.query("SELECT id FROM document_types WHERE code = 'AMD'");
    const [before] = await db.pool.query('SELECT user_id, use_designation_seal FROM document_type_signatories WHERE document_type_id = ?', [row.id]);
    try {
      const res = await agent.post(`/signatories/document-types/${row.id}`).type('form')
        .send({ _csrf: csrf, user_id: before[0] && before[0].user_id ? String(before[0].user_id) : '', ...(before[0] && before[0].use_designation_seal ? { use_designation_seal: '1' } : {}) });
      expect(res.status).toBe(302);
      expect(res.headers.location).toBe('/signatories#sig-per-doc');
    } finally {
      await db.pool.query('DELETE FROM document_type_signatories WHERE document_type_id = ?', [row.id]);
      for (const b of before) await db.pool.query('INSERT INTO document_type_signatories (document_type_id, user_id, use_designation_seal) VALUES (?, ?, ?)', [row.id, b.user_id, b.use_designation_seal]);
    }
  });

  it('E-mail settings has one tab per section and keeps one form with one reason', async () => {
    const html = (await agent.get('/admin/email-settings')).text;
    for (const [id, label] of [['email-login', 'Log-in &amp; access'], ['email-orders', 'Orders &amp; documents'], ['email-associates', 'Associates'], ['email-staff', 'Staff'], ['email-alerts', 'Alerts &amp; targets']]) {
      expect(html).toMatch(new RegExp(`data-tab-target="${id}" aria-selected="(true|false)">${escapeRe(label)}</button>`));
      expect(html).toContain(`id="${id}" data-page-tab-panel`);
    }
    expect(html.split('action="/admin/email-settings"').length - 1).toBe(1);
    expect(html.indexOf('data-testid="email-testing-mode"')).toBeLessThan(html.indexOf('data-page-tabs'));
    expect(html.indexOf('name="reason"')).toBeGreaterThan(html.indexOf('id="email-alerts"'));
    expect(html).toContain('data-email-kind="login_code"');
    expect(html).toContain('name="on[buyer_documents|associate]"');
  });

  it('sales target alerts show chips and a Change fold with the same input names', async () => {
    const html = (await agent.get('/admin/email-settings')).text;
    for (const kind of Object.keys(salesTargetService.ALERTS)) {
      expect(html).toContain(`data-testid="target-alert-chips-${kind}"`);
      expect(html).toMatch(new RegExp(`id="target-alert-${kind}"[\\s\\S]*?<details class="target-alert-change"[^>]*>\\s*<summary class="btn-sm btn-secondary">Change</summary>[\\s\\S]*?name="target_alerts\\[${kind}\\]\\[\\]"`));
    }
    expect(html).toContain('<input type="hidden" name="target_alerts_present" value="1">');
    expect(html).toMatch(/class="chip chip-(info|grey)"/);
  });
});
