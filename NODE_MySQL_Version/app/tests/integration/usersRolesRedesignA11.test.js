'use strict';

const bcrypt = require('bcrypt');
const crypto = require('crypto');
const request = require('supertest');
const app = require('../../src/server');
const db = require('../../src/config/db');

/**
 * App redesign (owner "approve all and fix all bugs too", 5 Dec 2026, mockup a11): Users & roles and My account.
 * Users: link tabs with counts, a Find box, "+ Add user" opens the create form at the top (#create-user), Edit + a red
 * outline Deactivate, a Protected badge instead of the long paragraph. User edit, Roles and permissions, Field protection
 * and My account: D-472 tabs, navy buttons only, every POST returns to its tab. Self-approval: one table.
 * Bug fix: Field protection showed the raw database key ("legal_name") as the field name.
 * PHP twin: UsersRolesRedesignA11Test.php.
 */
describe('Users & roles and My account redesign (mockup a11)', () => {
  const PASSWORD = 'JestA11!12345';
  const csrfOf = (html) => html.match(/name="_csrf"\s+value="([^"]+)"/)[1];
  let md;
  let agent;

  afterAll(async () => {
    await db.pool.end();
  });

  async function user(roleName, superAdmin = 0) {
    const role = await db.queryOne('SELECT id FROM roles WHERE name = :n', { n: roleName });
    return (await db.execute(
      `INSERT INTO users (name, email, phone, password_hash, role_id, is_active, force_password_change, two_fa_enabled, is_super_admin)
       VALUES (:name, :email, NULL, :hash, :r, 1, 0, 0, :s)`,
      { name: `Jest A11 ${roleName}`, email: `jest-a11-${crypto.randomBytes(4).toString('hex')}@email.com`, hash: await bcrypt.hash(PASSWORD, 4), r: role.id, s: superAdmin },
    )).insertId;
  }

  async function staff(userId) {
    const a = request.agent(app);
    const csrf = csrfOf((await a.get('/login')).text);
    const email = (await db.queryOne('SELECT email FROM users WHERE id = :id', { id: userId })).email;
    await a.post('/login').type('form').send({ _csrf: csrf, email, password: PASSWORD });
    return a;
  }

  async function post(url, fields = {}) {
    const csrf = csrfOf((await agent.get('/account')).text);
    return agent.post(url).type('form').send({ _csrf: csrf, ...fields });
  }

  /** The page's own card (the layout's menu holds other buttons). */
  function main(html) {
    const start = html.indexOf('<main');
    const end = html.lastIndexOf('</main>');
    return start !== -1 && end !== -1 ? html.slice(start, end) : html;
  }

  function expectNoOffStandardButtons(html) {
    expect(html).not.toMatch(/class="[^"]*\bbtn-(success|accent|warning)\b/);
    expect(html).not.toMatch(/class="[^"]*\bbtn-danger\b(?!-)/);
  }

  beforeAll(async () => {
    md = await user('Managing Director', 1);
    agent = await staff(md);
  });

  test('Users: link tabs with counts, Find box, "+ Add user" fold at the top, outline Deactivate', async () => {
    const html = main((await agent.get('/users')).text);
    expect(html).toMatch(/<a class="tab-btn" href="\/users\?status=active" aria-selected="true"[^>]*>Active <span class="portal-count">\d+<\/span>/);
    expect(html).toContain('href="/users?status=inactive" aria-selected="false"');
    expect(html).toContain('href="/users?status=archived" aria-selected="false"');
    expect(html).toContain('data-table-filter="#users-list"');
    // The menu's "+ Add user" goes to /users#create-user: that id is a fold at the top, which app.js opens.
    expect(html).toMatch(/<details class="collapsible-section" id="create-user">/);
    expect(html.indexOf('id="create-user"')).toBeLessThan(html.indexOf('id="users-list"'));
    expect(html).toContain('placeholder="e.g., +91-0000000000"');
    expect(html).toContain('class="btn-sm btn-danger-outline">Deactivate</button>');
    expect(html).toContain('More &#9662;');
    expect(html).not.toContain('Protected — cannot be edited');
    expectNoOffStandardButtons(html);
  });

  test('User edit: tabs, one card, and each POST returns to its tab', async () => {
    const clerk = await user('Export Executive');
    const html = main((await agent.get(`/users/${clerk}/edit`)).text);
    for (const id of ['user-details', 'departments', 'user-security']) {
      expect(html).toContain(`data-tab-target="${id}"`);
      expect(html).toContain(`id="${id}" data-page-tab-panel`);
    }
    expect(html).toContain('<div class="card page-wide" data-page-tabs data-user-edit>');
    expect(html).not.toContain('Back to Users');
    expectNoOffStandardButtons(html);
    const res = await post(`/users/${clerk}/forget-computers`);
    expect(res.headers.location).toBe(`/users/${clerk}/edit#user-security`);
  });

  test('Roles and permissions: tabs, plain names with the key under them, no developer note, one-role matrix', async () => {
    const html = main((await agent.get('/admin/permissions')).text);
    for (const id of ['perm-roles', 'perm-matrix', 'perm-definitions', 'perm-extras']) expect(html).toContain(`id="${id}" data-page-tab-panel`);
    expect(html).toContain('data-table-filter="#perm-matrix-table"');
    expect(html).toContain('Manage users<span class="cell-sub">manage_users</span>');
    expect(html).not.toContain('a developer still has to add a check');
    expect(html).toContain('class="btn-sm btn-danger-outline">Delete</button>');
    expectNoOffStandardButtons(html);
    const one = main((await agent.get(`/admin/permissions?matrix_role=${encodeURIComponent('Export Executive')}`)).text);
    let matrix = one.slice(one.indexOf('id="perm-matrix-table"'));
    matrix = matrix.slice(0, matrix.indexOf('</table>'));
    expect(matrix).toContain('<th>Export Executive</th>');
    expect(matrix).not.toContain('<th>Managing Director</th>');
    expect((await post('/admin/permissions/grant', { user_id: '0', permission_id: '0' })).headers.location).toBe('/admin/permissions#perm-extras');
    expect((await post('/admin/permission-definitions', { permission_key: 'Bad Key', name: 'x' })).headers.location).toBe('/admin/permissions#perm-definitions');
  });

  test('Field protection shows plain names, not database keys (bug fix), in a tab per area', async () => {
    const html = main((await agent.get('/admin/field-protection')).text);
    // Bug: the row printed "legal_name" as the field's name. Now the plain name, the key small and grey under it.
    expect(html).toContain('Legal company name<span class="cell-sub">legal_name</span>');
    expect(html).not.toMatch(/<td>legal_name<\/td>/);
    // The POSTed record label stays the key, unchanged.
    expect(html).toContain('name="record_label" value="legal_name"');
    for (const id of ['fp-pending', 'fp-company-settings', 'fp-tc-clauses', 'fp-payment-presets', 'fp-history']) expect(html).toContain(`id="${id}" data-page-tab-panel`);
    expect(html).not.toContain('even at the database level');
    expect(html).not.toContain('One shared mechanism');
    expect(html).toMatch(/<summary class="btn-sm btn-secondary">(Protect|Unprotect)…<\/summary>/);
    expectNoOffStandardButtons(html);
    const row = await db.queryOne("SELECT id FROM company_settings WHERE setting_key = 'legal_name'");
    const res = await post('/admin/field-protection/request', { table_name: 'company_settings', record_id: String(row.id), record_label: 'legal_name', action: 'lock', reason: 'short' });
    expect(res.headers.location).toBe('/admin/field-protection#fp-company-settings');
  });

  test('Self-approval is one table with the same field names and no decision numbers', async () => {
    const html = main((await agent.get('/admin/self-approval')).text);
    expect(html).toContain('id="self-approval-matrix"');
    expect(html.split('<table').length - 1).toBe(1);
    expect(html).toMatch(/<tr id="rule-payment_terms">/);
    expect(html).toMatch(/name="payment_terms\[\]" value="\d+"/);
    expect(html).not.toMatch(/\(D-\d+\)/);
  });

  test('My account: full width, tabs, navy saves, each save returns to its tab', async () => {
    const html = main((await agent.get('/account')).text);
    expect(html).not.toContain('card-narrow');
    for (const id of ['account-signature', 'account-notifications', 'account-look', 'account-security']) expect(html).toContain(`id="${id}" data-page-tab-panel`);
    expectNoOffStandardButtons(html);
    expect((await post('/account/signature', { email_signature: 'Regards,\nManaging Director' })).headers.location).toBe('/account#account-signature');
    expect((await post('/account/notifications', { email_action_notifications_enabled: '1' })).headers.location).toBe('/account#account-notifications');
    expect((await post('/account/ui-template', { ui_template_preference_id: '' })).headers.location).toBe('/account#account-look');
    expect((await post('/account/password', { current_password: 'wrong-password', new_password: 'x', confirm_password: 'y' })).headers.location).toBe('/account#change-password');
  });

  test('Departments and Task due days use navy buttons', async () => {
    const dept = main((await agent.get('/admin/departments')).text);
    expectNoOffStandardButtons(dept);
    expect(dept).toContain('<summary>How it works</summary>');
    expectNoOffStandardButtons(main((await agent.get('/admin/task-types')).text));
  });
});
