'use strict';

/**
 * App audit 5 Dec 2026 (owner "approve all", mockups a01 + a02): Dashboard, My tasks, Notifications,
 * Approvals, Reviews, E-mail approvals and the line-price approval page in the one standard style, plus the
 * bugs found on them. Port of AppAuditDashboardApprovalsTest.php.
 */
const bcrypt = require('bcrypt');
const crypto = require('crypto');
const fs = require('fs');
const path = require('path');
const request = require('supertest');
const app = require('../../src/server');
const db = require('../../src/config/db');
const auditLogRepository = require('../../src/repositories/auditLogRepository');
const notificationRepository = require('../../src/repositories/notificationRepository');
const orderRepository = require('../../src/repositories/orderRepository');
const notificationLabels = require('../../src/helpers/notificationLabels');
const { filterTasks, dueGroups } = require('../../src/controllers/coordinationController');
const { createTestClient, createTestOrder } = require('../support/fixtures');

const VIEWS = path.join(__dirname, '../../views');
const view = (f) => fs.readFileSync(path.join(VIEWS, f), 'utf8');
const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');

describe('App audit 5 Dec 2026: dashboard, my tasks, notifications and approvals', () => {
  const PASSWORD = 'JestAppAudit!2026';
  const csrfOf = (html) => html.match(/name="_csrf"\s+value="([^"]+)"/)[1];

  afterAll(async () => {
    await db.pool.end();
  });

  async function createUser(roleName, name = 'Jest Audit User') {
    const role = await db.queryOne('SELECT id FROM roles WHERE name = :n', { n: roleName });
    const email = `jest-appaudit-${crypto.randomBytes(4).toString('hex')}@nexacrest.test`;
    const id = (await db.execute(
      `INSERT INTO users (name, email, phone, password_hash, role_id, is_active, force_password_change, two_fa_enabled)
       VALUES (:name, :email, NULL, :hash, :role_id, 1, 0, 0)`,
      { name, email, hash: await bcrypt.hash(PASSWORD, 4), role_id: role.id }
    )).insertId;
    return { id, email };
  }

  async function signIn(u) {
    const agent = request.agent(app);
    const csrf = csrfOf((await agent.get('/login')).text);
    await agent.post('/login').type('form').send({ _csrf: csrf, email: u.email, password: PASSWORD });
    return agent;
  }

  // ---- Notifications ------------------------------------------------------------------------------------

  it('gives every notification type plain words, the same as the PHP map', () => {
    const kinds = fs.readFileSync(path.join(__dirname, '../../src/services/emailPolicy.js'), 'utf8');
    const block = kinds.slice(kinds.indexOf('NOTIFICATION_KINDS'), kinds.indexOf('ASSOCIATE_EVENT_KINDS'));
    for (const [, type] of block.matchAll(/'?([a-z0-9_]+)'?\s*:\s*'staff_|'?([a-z0-9_]+)'?\s*:\s*'backup_code_alert'/g)) {
      if (type) expect(notificationLabels.LABELS).toHaveProperty(type);
    }
    for (const type of ['client_intake_submitted', 'prospect_expiry_reminder', 'order_comment_from_client', 'ecgc_declaration_due', 'complaint_reply_from_client']) {
      expect(notificationLabels.LABELS).toHaveProperty(type);
    }
    for (const label of Object.values(notificationLabels.LABELS)) expect(label).not.toContain('_');
    expect(notificationLabels.label('client_intake_submitted')).toBe('New quotation request');
    expect(notificationLabels.label('some_new_thing')).toBe('Some new thing');
    // Parity: the PHP map has the same keys and the same words.
    const php = fs.readFileSync(path.join(__dirname, '../../../../PHP_MySQL_Version/app/src/Helpers/NotificationLabels.php'), 'utf8');
    const phpMap = Object.fromEntries([...php.matchAll(/'([a-z0-9_]+)' => '((?:[^'\\]|\\.)*)'/g)].map((m) => [m[1], m[2].replace(/\\'/g, "'")]));
    expect(phpMap).toEqual(notificationLabels.LABELS);
  });

  it('shows notifications in words, with the order reference and Unread / All tabs', async () => {
    const me = await createUser('Admin'); // may open every order, so the reference is a link
    const orderId = await createTestOrder(await createTestClient());
    const ref = (await orderRepository.find(orderId)).order_reference;
    await notificationRepository.createInAppOnly(me.id, 'client_intake_submitted', orderId, 'New Quotation-stage intake submitted: Tab Test Buyer.');
    await db.execute("UPDATE notifications SET created_at = '2026-12-04 22:12:05' WHERE user_id = :u", { u: me.id });

    const agent = await signIn(me);
    let html = (await agent.get('/notifications')).text;
    expect(html).toContain('<strong>New quotation request</strong>');
    expect(html).not.toContain('<td>client_intake_submitted</td>');
    expect(html).toContain('04 Dec 2026, 22:12');
    expect(html).not.toContain('2026-12-04 22:12:05');
    expect(html).toContain(`<a href="/orders/${orderId}">${esc(ref)}</a>`);
    expect(html).not.toContain(`Order #${orderId}`); // BUG: the internal id was shown
    expect(html).toContain('data-tab-target="notifications-unread" aria-selected="true">Unread <span class="nav-badge">1</span>');
    expect(html).toContain('data-tab-target="notifications-all"');

    html = (await agent.get('/notifications')).text;
    expect(html).toContain('Nothing new since you last looked — earlier notifications are under All.');
    expect(html).toContain('<strong>New quotation request</strong>');
  });

  // ---- Dashboard ----------------------------------------------------------------------------------------

  it('names the record in Recent Activity and leaves sign-ins out', async () => {
    const tag = crypto.randomBytes(3).toString('hex').toUpperCase();
    const me = await createUser('Export Executive', `Named Person ${tag}`);
    const agent = await signIn(me); // the sign-in itself is logged — and must not show
    const orderId = await createTestOrder(await createTestClient());
    const ref = (await orderRepository.find(orderId)).order_reference;
    await auditLogRepository.log(me.id, `T${tag}_PROFILE_SAVED`, 'users', me.id);
    await auditLogRepository.log(me.id, `T${tag}_ORDER_TOUCHED`, 'orders', orderId);
    await auditLogRepository.log(me.id, 'LOGOUT', 'users', me.id);

    const html = (await agent.get('/')).text;
    expect(html).toContain(`Named Person ${tag}<span class="cell-sub">User</span>`);
    expect(html).not.toContain(`User #${me.id}`); // BUG: "User #1" instead of a name
    expect(html).toContain(`${esc(ref)}<span class="cell-sub">Order</span>`);
    expect(html).not.toContain('<td>Signed in</td>');
    expect(html).not.toContain('<td>Signed out</td>');
    const all = (await auditLogRepository.search({ userId: me.id, limit: 10 })).map((r) => r.action_type);
    expect(all).toContain('LOGOUT'); // the Audit Log still has them
    const dash = view('dashboard/index.njk');
    expect(dash).toContain('<a class="btn-sm btn-secondary" href="/approvals">Open my approvals');
    expect(dash).toContain('<a class="btn-sm btn-secondary" href="/clients">Clients</a>');
  });

  // ---- My tasks -----------------------------------------------------------------------------------------

  it('finds, picks a kind of task and groups by due date', () => {
    const t = (key, title, due, overdue, ref) => ({ task_key: key, title, due_on: due, overdue, escalated: 0, order_reference: ref, subject: 'Advance cleared', department_name: 'Sales & Export', owner_name: null });
    const tasks = [
      t('raise_purchase', 'Raise the purchase requirement', '2026-12-04', 1, 'NC/SC/ORD/26/0412003'),
      t('clear_payment', "Clear the buyer's payment", '2026-12-08', 0, 'MM-SENTINEL-10'),
      t('raise_purchase', 'Raise the purchase requirement', '2026-12-30', 0, 'NC/SC/ORD/26/0412030'),
    ];
    const groups = dueGroups(tasks, '2026-12-05');
    expect(groups.map((g) => [g.label, g.rows.length])).toEqual([['Overdue', 1], ['Due this week', 1], ['Later', 1]]);

    let f = filterTasks(tasks, ' 0412030 ', '');
    expect(f.tasks.map((x) => x.order_reference)).toEqual(['NC/SC/ORD/26/0412030']);
    expect(f.find).toBe('0412030');
    expect(f.options).toEqual([{ key: 'clear_payment', title: "Clear the buyer's payment" }, { key: 'raise_purchase', title: 'Raise the purchase requirement' }]);
    expect(filterTasks(tasks, 'purchase advance', 'raise_purchase').tasks).toHaveLength(2);
    f = filterTasks(tasks, '', 'no_such_kind');
    expect(f.type).toBe('');
    expect(f.tasks).toHaveLength(3);
  });

  it('shows My tasks with tabs and counts, a Find row and folds', async () => {
    const agent = await signIn(await createUser('Admin'));
    let html = (await agent.get('/my-tasks')).text;
    expect(html).toMatch(/<a class="tab-btn" aria-selected="true" href="\/my-tasks">My department <span class="nav-badge">\d+<\/span><\/a>/);
    expect(html).toMatch(/<a class="tab-btn" aria-selected="false" href="\/my-tasks\?show=mine">Only orders I own <span class="nav-badge">\d+<\/span><\/a>/);
    expect(html).toContain('<input type="search" name="q" value="" placeholder="Order or task, e.g. 0412030"');
    expect(html).toContain('<option value="">All task types</option>');
    expect(html).not.toContain("All of my department's tasks");
    html = (await agent.get('/my-tasks?show=mine&q=zz-no-such-order-zz')).text;
    expect(html).toContain('aria-selected="true" href="/my-tasks?show=mine&amp;q=zz-no-such-order-zz">Only orders I own');
    expect(html).toContain('No task matches — clear the search to see the whole queue.');
    expect(html).toContain('<input type="hidden" name="show" value="mine">');

    const list = view('coordination/my_tasks.njk');
    expect(list).toContain('<tr><th></th><th>Order</th><th>Task</th><th>Due</th><th>Owner</th></tr>');
    expect(list).toContain('{{ t.due_on | shortDate }}');
    expect(list).toContain('<div class="table-scroll">');
    expect(view('coordination/my_tasks_kanban.njk')).toContain('{% include "coordination/_my_tasks_filters.njk" %}');
  });

  // ---- Approvals ----------------------------------------------------------------------------------------

  it('uses the tab bar and a short intro on Approvals', async () => {
    const agent = await signIn(await createUser('Managing Director'));
    const html = (await agent.get('/approvals')).text;
    expect(html).toContain('<div class="tabs-nav approvals-tabs" role="navigation" aria-label="Approval types">');
    expect(html).toContain('<a class="tab-btn" aria-selected="true" href="/approvals?tab=all">All');
    expect(html).not.toContain('filter-chip');
    expect(html).toContain('Everything waiting for your approval, oldest first.');
    expect(html).toContain('<summary>How it works</summary>');
    expect(html).not.toContain('The older pages still work');
    expect(html).toContain('<div class="table-scroll">');
  });

  // ---- E-mail approvals ---------------------------------------------------------------------------------

  it('shows e-mail approvals as tabs and cards with full-width reasons', async () => {
    const v = view('email/approvals.njk');
    expect(v).not.toContain('width:160px'); // BUG: the reason boxes cut their placeholder off at 160px
    for (const colour of ['btn-success', 'btn-accent', 'btn-warning', 'btn-sm btn-danger"']) expect(v).not.toContain(colour);
    expect(v.split('class="btn-sm btn-danger-outline"').length - 1).toBe(2);
    for (const route of ['/approve', '/reject', '/send-now', '/cancel']) expect(v).toContain(`action="/email-log/{{ row.id }}${route}"`);

    const orderId = await createTestOrder(await createTestClient());
    const ref = (await orderRepository.find(orderId)).order_reference;
    const sales = await createUser('Export Executive', 'Asking Person');
    const ids = [];
    for (const status of ['pending_approval', 'approved']) {
      ids.push((await db.execute(
        `INSERT INTO email_log (order_id, template_key, recipient_email, subject, body_snapshot, status, requested_by, created_at)
         VALUES (:o, 'test', 'buyer@email.com', 'Jest audit', 'Body', :s, :u, '2026-12-04 21:40:00')`,
        { o: orderId, s: status, u: sales.id }
      )).insertId);
    }
    try {
      const html = (await (await signIn(await createUser('Admin'))).get('/email-approvals')).text;
      expect(html).toMatch(/data-tab-target="email-waiting" aria-selected="true">Waiting for you <span class="nav-badge">\d+<\/span>/);
      expect(html).toMatch(/data-tab-target="email-approved" aria-selected="false">Approved, not sent yet <span class="nav-badge">\d+<\/span>/);
      expect(html).toContain(`<h2 style="margin:0">E-mail — ${esc(ref)}</h2>`);
      expect(html).toContain('To buyer@email.com · asked by Asking Person · 04 Dec 2026, 21:40');
      expect(html).toContain('<span class="badge badge-warning">Waiting for you</span>');
      expect(html).toContain('<span class="badge badge-success">Approved, not sent yet</span>');
      const waiting = html.slice(html.indexOf('id="email-waiting"'), html.indexOf('id="email-approved"'));
      expect(waiting).toContain(`id="email-${ids[0]}"`);
      expect(waiting).not.toContain(`id="email-${ids[1]}"`);
    } finally {
      await db.execute(`DELETE FROM email_log WHERE id IN (${ids.join(',')})`);
    }
  });

  // ---- Reviews and the price approval page ------------------------------------------------------------

  it('titles Reviews plainly and shows no decision numbers on the price approval page', async () => {
    const html = (await (await signIn(await createUser('Export Executive'))).get('/reviews')).text;
    expect(html).toContain('<h1>Documents waiting for your review</h1>');
    expect(html).not.toContain('My Review Queue');
    const page = view('orders/price_approval.njk').replace(/\{#[\s\S]*?#\}/g, '');
    expect(page).not.toMatch(/\(D-44[01]/);
    expect(page).not.toContain('(D-440)');
    expect(page).not.toContain('permission "Manage pricing"');
  });
});
