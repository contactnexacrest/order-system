'use strict';

const request = require('supertest');
const app = require('../../src/server');
const { TEST_ADMIN_EMAIL, TEST_ADMIN_PASSWORD } = require('../support/globalSetup');
const db = require('../../src/config/db');
const settingLabels = require('../../src/helpers/settingLabels');

function extractCsrf(html) {
  const m = html.match(/name="_csrf"\s+value="([^"]+)"/);
  if (!m) throw new Error('CSRF token not found in response HTML');
  return m[1];
}
const decode = (s) => s.replace(/&#39;/g, "'").replace(/&#039;/g, "'").replace(/&quot;/g, '"').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
const esc = (s) => s.replace(/[.*+?^${}()|[\]\\/]/g, '\\$&');

/**
 * Port of SettingsTabsLayoutTest.php. Settings redesign (owner "approve all", 5 Dec 2026, mockup s2 —
 * Settings › Company): one short intro line and a closed "How it works"; a "Find a setting" box (no name —
 * never submitted); the sections grouped in D-472 tabs (Security = #settings-security, Zoho = #settings-zoho
 * for the menu bar); the SMTP / Zoho Books test forms shown with their tab but never inside the settings
 * form; "Password rules" as tick-boxes that send back the same JSON. Layout only: the ONE form still sends
 * every setting of every tab, so a save made while one tab is open keeps every other value.
 */
describe('Settings › Company tabs, find box and password rules (Settings redesign, 5 Dec 2026)', () => {
  let agent;
  let originalTimeout;

  beforeAll(async () => {
    agent = request.agent(app);
    const loginPage = await agent.get('/login');
    const loginRes = await agent.post('/login').type('form').send({ _csrf: extractCsrf(loginPage.text), email: TEST_ADMIN_EMAIL, password: TEST_ADMIN_PASSWORD });
    expect(loginRes.status).toBe(302);
    originalTimeout = (await db.queryOne("SELECT setting_value FROM company_settings WHERE setting_key = 'session_timeout_staff_minutes'")).setting_value;
  });

  afterAll(async () => {
    await db.execute("UPDATE company_settings SET setting_value = :v WHERE setting_key = 'session_timeout_staff_minutes'", { v: originalTimeout });
    await db.pool.end();
  });

  it('shows the tabs with the menu-bar ids and puts every section in a tab', async () => {
    const html = (await agent.get('/settings')).text;
    expect(html).toContain('<div data-page-tabs id="settings-tabs">');
    for (const title of ['Company &amp; bank', 'Documents &amp; orders', 'E-mail', 'Security', 'Zoho', 'Export &amp; tax', 'Screen layout']) {
      expect(html).toMatch(new RegExp(`<button type="button" class="tab-btn" data-tab-target="settings-[a-z]+" aria-selected="(true|false)">${esc(title)}</button>`));
    }
    expect(html).toContain('id="settings-security" data-page-tab-panel');
    expect(html).toContain('id="settings-zoho" data-page-tab-panel');
    expect(html).toMatch(/id="settings-security" data-page-tab-panel[\s\S]*?data-category="security"/);
    expect(html).toMatch(/id="settings-zoho" data-page-tab-panel[\s\S]*?data-category="zoho_books"/);
    expect(html).not.toContain('<details class="collapsible-section settings-section" data-category="security" id="settings-security"');
    const tabbed = {};
    for (const tab of settingLabels.tabs({ security: [], unknown_new: [], zoho_books: [] })) {
      for (const c of Object.keys(tab.sections)) tabbed[c] = tab.id;
    }
    expect(tabbed).toEqual({ security: 'settings-security', unknown_new: settingLabels.FALLBACK_TAB, zoho_books: 'settings-zoho' });
    expect(html).toMatch(/id="settings-layout" data-page-tab-panel[\s\S]*?<a href="\/ui-templates">UI templates \(Standard \/ Kanban look\) &rarr;<\/a>/);
  });

  it('has the one intro line, a closed How it works and a find box outside the form', async () => {
    const html = (await agent.get('/settings')).text;
    expect(html).toContain('Every value here is used when documents and e-mails are made. Every change needs a reason and is in the Audit Log.');
    // Owner 5 Dec 2026 ("is this really a How it works?"): the fold explains only this page; links to other pages sit in "Related pages".
    expect(html).toMatch(/<details class="small settings-how"[^>]*>\s*<summary>How it works<\/summary>[\s\S]*?Unlock[\s\S]*?Field protection[\s\S]*?Find a setting[\s\S]*?<\/details>/);
    expect(html.match(/<details class="small settings-how"[\s\S]*?<\/details>/)[0]).not.toMatch(/Remittance difference reasons|Associate TDS|SOP access|D-\d{3}/);
    expect(html).toContain('<p class="related-pages settings-related">Related pages: <a href="/settings/remittance-reasons">Remittance difference reasons &rarr;</a> <a href="/settings/associate-tds">Associate TDS &rarr;</a> <a href="/settings/document-cleanup">Document copies clean-up &rarr;</a> <a href="/admin/sop-access">SOP access &rarr;</a> <a href="/admin/field-protection">Field protection &rarr;</a></p>');
    // Mockup related-pages (5 Dec 2026): the Related pages chips sit ABOVE the How it works fold, not under it.
    expect(html.indexOf('class="related-pages settings-related"')).toBeLessThan(html.indexOf('<details class="small settings-how"'));
    expect(html).not.toMatch(/<details class="small settings-how"[^>]*\sopen/);
    expect(html).toMatch(/<input type="search"[^>]*data-settings-filter[^>]*placeholder="Find a setting — e.g. session, bank, LUT">/);
    expect(html).not.toMatch(/<input[^>]*data-settings-filter[^>]*\sname=/);
    expect(html.indexOf('data-settings-filter')).toBeLessThan(html.indexOf('action="/settings/update"'));
    expect(html).toContain('data-filter-item>');
    expect(html).toContain('<span class="setting-label" data-filter-text>');
  });

  it('keeps the test forms in their tab and out of the settings form', async () => {
    const html = (await agent.get('/settings')).text;
    const formStart = html.indexOf('action="/settings/update"');
    const formEnd = html.indexOf('</form>', formStart);
    expect(formEnd).toBeLessThan(html.indexOf('action="/settings/test-smtp-email"'));
    expect(html).toMatch(/<div data-page-tab-extra="settings-email">\s*<div class="section" id="smtp-test">/);
    expect(html).toMatch(/<div data-page-tab-extra="settings-zoho">[\s\S]*?action="\/settings\/test-zoho-books"/);
    expect(html).toMatch(/<div class="settings-save-bar">\s*<label>Reason for this change \*[\s\S]*?id="settings-reason"[\s\S]*?<button type="submit">Save changes<\/button>\s*<\/div>\s*<\/form>/);
  });

  it('shows Password rules as tick-boxes that keep the stored JSON', async () => {
    const stored = (await db.queryOne("SELECT setting_value FROM company_settings WHERE setting_key = 'password_complexity_json'")).setting_value;
    const html = (await agent.get('/settings')).text;
    const m = html.match(/<input type="hidden" name="settings\[password_complexity_json\]" value="([^"]*)" data-json-flags-value>/);
    expect(m).not.toBeNull();
    expect(decode(m[1])).toBe(stored);
    for (const rule of ['require_upper', 'require_number', 'require_symbol']) {
      expect(html).toMatch(new RegExp(`<label class="password-rule"><input type="checkbox" value="1" data-flag="${rule}"`));
    }
    expect(html).toContain('At least one capital letter (A–Z)');
    expect(settingLabels.passwordRuleFields('{"require_upper":true,"require_number":false,"require_symbol":true}').map((f) => f.checked)).toEqual([true, false, true]);
    expect(settingLabels.passwordRuleFields('{"min":8}')).toBeNull();
    expect(settingLabels.passwordRuleFields('not json')).toBeNull();
  });

  it('a save made from the Security tab keeps every other value', async () => {
    const rows = await db.query('SELECT setting_key, setting_value FROM company_settings');
    const before = Object.fromEntries(rows.map((r) => [r.setting_key, r.setting_value]));
    const html = (await agent.get('/settings')).text;
    const start = html.indexOf('action="/settings/update"');
    const form = html.slice(start, html.indexOf('</form>', start));
    const body = { _csrf: extractCsrf(html), reason: 'jest: save from the Security tab keeps the other tabs' };
    for (const m of form.matchAll(/<input\b[^>]*\bname="settings\[([^\]]+)\]"[^>]*\bvalue="([^"]*)"/g)) body[`settings[${m[1]}]`] = decode(m[2]);
    for (const m of form.matchAll(/<textarea\s+name="settings\[([^\]]+)\]"[^>]*>([\s\S]*?)<\/textarea>/g)) body[`settings[${m[1]}]`] = decode(m[2]);
    expect(body).toHaveProperty(['settings[legal_name]']);
    expect(body).toHaveProperty(['settings[zoho_books_organization_id]']);
    const newTimeout = originalTimeout === '200' ? '210' : '200';
    body['settings[session_timeout_staff_minutes]'] = newTimeout;
    const res = await agent.post('/settings/update').type('form').send(body);
    expect(res.status).toBe(302);
    const afterRows = await db.query('SELECT setting_key, setting_value FROM company_settings');
    const after = Object.fromEntries(afterRows.map((r) => [r.setting_key, r.setting_value]));
    expect(after.session_timeout_staff_minutes).toBe(newTimeout);
    delete before.session_timeout_staff_minutes;
    delete after.session_timeout_staff_minutes;
    expect(after).toEqual(before);
  });
});
