'use strict';

const fs = require('fs');
const path = require('path');
const bcrypt = require('bcrypt');
const request = require('supertest');
const app = require('../../src/server');
const db = require('../../src/config/db');
const navigation = require('../../src/services/navigation');
const reportAccess = require('../../src/services/reportAccess');
const { createTestClient, createTestOrder } = require('../support/fixtures');

/**
 * Port of NavigationMenuD320Test.php. Owner decision D-320 (11 Nov 2026,
 * point 26): the left menu goes from about 60 entries to 13; every page of a
 * section shows that section's menu bar; the order page gets a sticky bar of
 * action buttons. One config, src/config/navigation.json (the same file in
 * the PHP stack), drives both menus.
 */
describe('D-320: the short left menu, the section menu bars and the order action bar', () => {
  // Every page the old left menu linked to, plus the pages it only reached through links inside other pages.
  const OLD_MENU_PAGES = [
    '/approvals', '/getting-started', '/reference-docs', '/sop', '/gallery', '/my-tasks',
    '/ca', '/ca/zoho-sync', '/products', '/clients', '/associates', '/agreements', '/orders', '/orders/archived',
    '/client-intake', '/pi-intake-review', '/reorder-requests', '/disputes', '/complaints', '/procurement', '/import', '/merchant',
    '/reports', '/reports/freight-cost', '/reports/suppliers', '/incentives/payouts', '/my-incentives', '/cockpit', '/audit-log',
    '/admin/setup-checklist', '/settings', '/admin/email-settings', '/holidays', '/hs-codes', '/logistics-partners', '/suppliers',
    '/ports', '/payment-presets', '/compliance-task-types', '/admin/dropdown-options', '/email-templates',
    '/watermarks', '/company-assets', '/signatories', '/admin/divisions', '/admin/gst-rates', '/admin/import-duty-rates',
    '/admin/departments', '/admin/task-types', '/admin/permissions', '/users', '/admin/field-protection', '/incentives/settings',
    '/admin/overrides', '/sample-data', '/admin/data-export', '/admin/backups', '/super-admin',
    '/admin/self-approval', '/test-mode',
    // Reached before only from links inside pages (the TDS register had no link at all).
    '/associates/tds', '/associates/registrations', '/associates/price-requests', '/associates/ladder', '/associates/access-levels',
    '/associates/new', '/reports/associates', '/products/categories', '/pricing/commission-levels',
    '/pricing/specifications', '/pricing/markets', '/products/fix-hs-codes', '/procurement/suppliers', '/admin/sop-access',
    '/settings/document-cleanup', '/port-routes', '/settings/remittance-reasons', '/settings/associate-tds', '/clients/create',
  ];
  // Decided bar (D-320 register): Procurement & suppliers has no "+ Add" entry; + Add supplier stays a button on the
  // Suppliers page, which shows the section's bar.
  const PAGE_BUTTON_ONLY = ['/suppliers/create'];
  // D-362 (13 Nov 2026): reached only from the Products screen's link bar, not from a menu.
  const PRODUCTS_LINK_BAR_ONLY = ['/pricing/settings', '/products/price-rules'];
  // D-361: "Link suppliers" was removed from the Products menu bar and page, and new products come from
  // Procurement › Suppliers › + Add product — both routes are kept, unlinked from the menus.
  const ROUTE_KEPT_UNLINKED = ['/products/link-suppliers', '/products/create'];
  // Settings audit mockup s1 (5 Dec 2026, owner "approve all"): UI templates left Settings › Documents ▾; it is reached
  // from the Company page's Screen layout tab and still shows the Settings bar.
  const SETTINGS_COMPANY_LINK_ONLY = ['/ui-templates'];
  // Sheet a00 (owner "approve all", 5 Dec 2026): Approvals › Documents and E-mails open those tabs of the Approvals page;
  // My Reviews and the e-mail approval page stay reachable from the Review buttons and still show the Approvals bar.
  const APPROVALS_REVIEW_BUTTON_ONLY = ['/reviews', '/email-approvals'];
  const ALL_FLAGS = {
    superAdmin: true, sopOpen: true, approver: true, mod_supplier_purchase: true, mod_import_stock: true,
    mod_merchant_trade: true, mod_associates: true, mod_team_incentive: true, div_gst: true, div_import_duty: true,
  };
  /** D-379: every report-access fact true (an effective Super Admin: All for every report). */
  const allFlags = () => {
    const flags = { ...ALL_FLAGS, 'report:any': true };
    for (const key of Object.keys(reportAccess.REPORTS)) {
      flags[`report:${key}`] = true;
      for (const level of ['own', 'department', 'all']) flags[`report:${key}:${level}`] = true;
    }
    return flags;
  };
  const all = () => true;
  const only = (...keys) => (p) => keys.includes(p);
  const pathOf = (href) => href.split('?')[0].split('#')[0];
  const leaves = () => {
    const out = [];
    for (const section of navigation.config().sections) {
      for (const item of section.items) for (const leaf of (item.children || [item])) out.push({ ...leaf, section: section.key });
    }
    return out;
  };

  afterAll(async () => {
    await db.pool.end();
  });

  async function loginAs(roleName) {
    const role = await db.queryOne('SELECT id FROM roles WHERE name = :name', { name: roleName });
    const email = `jest-nav-${Math.random().toString(16).slice(2, 10)}@nexacrest.test`;
    const password = 'JestNavD320!';
    await db.execute(
      `INSERT INTO users (name, email, phone, password_hash, role_id, is_active, force_password_change, two_fa_enabled)
       VALUES ('Jest Nav User', :email, NULL, :hash, :role_id, 1, 0, 0)`,
      { email, hash: await bcrypt.hash(password, 4), role_id: role.id }
    );
    const agent = request.agent(app);
    const csrf = (await agent.get('/login')).text.match(/name="_csrf"\s+value="([^"]+)"/)[1];
    await agent.post('/login').type('form').send({ _csrf: csrf, email, password });
    return agent;
  }

  it('the config is the same file in both stacks', () => {
    const php = path.join(__dirname, '../../../../PHP_MySQL_Version/app/src/Config/navigation.json');
    if (!fs.existsSync(php)) return; // the PHP stack is not next to this one
    expect(fs.readFileSync(path.join(__dirname, '../../src/config/navigation.json'), 'utf8')).toBe(fs.readFileSync(php, 'utf8'));
  });

  // D-379 (15 Nov 2026): the Overview group gets "Sales targets" after Reports — 14 entries for whoever may open every page.
  it('the left menu has 14 entries in the decided order', () => {
    const sections = navigation.config().sections;
    expect(sections.map((s) => s.key)).toEqual(['dashboard', 'approvals', 'tasks', 'orders', 'clients', 'associates', 'products', 'procurement', 'finance', 'reports', 'sales_targets', 'help', 'users', 'settings']);
    expect(sections.map((s) => s.label)).toEqual(['Dashboard', 'Approvals', 'My tasks', 'Orders', 'Clients', 'Associates', 'Products', 'Procurement & suppliers', 'Finance & accounts', 'Reports', 'Sales targets', 'Help & SOP', 'Users & roles', 'Settings']);
    const built = navigation.build(all, allFlags(), {}, '/', {});
    expect(built.sidebar).toHaveLength(14);
    expect(sections[10].group).toBe('overview'); // Sales targets sits in the Overview group, after Reports
    expect(built.sidebar.map((s) => s.heading).filter(Boolean)).toEqual(['Work', 'Overview', 'Help', 'Admin']);
  });

  it('every old menu page is still reachable from a menu and shows its section bar', () => {
    // A section without a menu bar of its own (Dashboard, My tasks) is reached from its left-menu entry.
    const linked = new Set([...leaves().map((l) => pathOf(l.href)), ...navigation.config().sections.filter((s) => s.href).map((s) => pathOf(s.href))]);
    for (const page of OLD_MENU_PAGES) {
      expect([page, linked.has(page)]).toEqual([page, true]);
      expect([page, navigation.sectionKeyFor(page) !== null]).toEqual([page, true]);
    }
    for (const page of PAGE_BUTTON_ONLY) {
      expect([page, linked.has(page)]).toEqual([page, false]);
      expect([page, navigation.sectionKeyFor(page)]).toEqual([page, 'procurement']);
    }
    for (const page of PRODUCTS_LINK_BAR_ONLY) {
      expect([page, linked.has(page)]).toEqual([page, false]);
      expect([page, navigation.sectionKeyFor(page)]).toEqual([page, 'products']);
    }
    // QA 13 Nov 2026 (D-361 stale test): no longer in any menu bar, but still part of Products.
    for (const page of ROUTE_KEPT_UNLINKED) {
      expect([page, linked.has(page)]).toEqual([page, false]);
      expect([page, navigation.sectionKeyFor(page)]).toEqual([page, 'products']);
    }
    for (const page of APPROVALS_REVIEW_BUTTON_ONLY) {
      expect([page, linked.has(page)]).toEqual([page, false]);
      expect([page, navigation.sectionKeyFor(page)]).toEqual([page, 'approvals']);
    }
    for (const page of SETTINGS_COMPANY_LINK_ONLY) {
      expect([page, linked.has(page)]).toEqual([page, false]);
      expect([page, navigation.sectionKeyFor(page)]).toEqual([page, 'settings']);
    }
    expect(navigation.build(all, allFlags(), {}, '/', {}).currentKey).toBe('dashboard');
  });

  it('every menu link needs exactly what its route needs (the same permissions, or Super Admin)', () => {
    const source = fs.readFileSync(path.join(__dirname, '..', '..', 'src', 'server.js'), 'utf8').split('\n');
    for (const leaf of leaves()) {
      const p = pathOf(leaf.href);
      const line = source.find((l) => l.startsWith(`app.get('${p}',`));
      expect([p, !!line]).toEqual([p, true]);
      const one = line.match(/requirePermission\('([^']+)'\)/);
      const any = line.match(/requirePermissionAny\(\[([^\]]+)\]\)/);
      const route = one ? [one[1]] : (any ? [...any[1].matchAll(/'([^']+)'/g)].map((k) => k[1]) : null);
      if (leaf.href.startsWith('/approvals?tab=')) {
        expect([leaf.href, route]).toEqual([leaf.href, null]); // the Approvals page is open to everyone; a tab shows only to those who approve that kind
        continue;
      }
      const menu = leaf.when && leaf.when.any ? [...leaf.when.any].sort() : null;
      expect([leaf.href, menu]).toEqual([leaf.href, route ? route.sort() : null]);
      // D-379: and the same report-access gate (report key and lowest level).
      const gate = line.match(/requireReport\('([a-z_]+)'(?:,\s*'([a-z]+)')?\)/);
      const routeReport = gate ? [gate[1], gate[2] || null] : (line.includes('requireAnyReport()') ? ['any', null] : [null, null]);
      expect([leaf.href, [(leaf.when || {}).report || null, (leaf.when || {}).reportMin || null]]).toEqual([leaf.href, routeReport]);
      if (((leaf.when || {}).flags || []).includes('superAdmin')) expect([p, line.includes('requireSuperAdmin')]).toEqual([p, true]);
    }
  });

  it('an entry shows only when the person can open a page in it, and links to the first one', () => {
    const nothing = navigation.build(only(), {}, {}, '/', {});
    expect(nothing.sidebar.map((s) => s.key)).toEqual(['dashboard', 'approvals', 'help']);
    expect(nothing.sidebar.map((s) => s.href)).toEqual(['/', '/approvals?tab=documents', '/reference-docs']);

    const ports = navigation.build(only('manage_ports'), {}, {}, '/', {});
    expect(ports.sidebar.map((s) => s.key)).toEqual(['dashboard', 'approvals', 'help', 'settings']);
    expect(ports.sidebar[3].href).toBe('/ports');

    // D-379: the Reports entry also needs report access (the facts the layout takes from reportAccess.navFlags()).
    const viewer = navigation.build(only('view_orders', 'view_clients', 'view_reports', 'view_audit_log'), { 'report:any': true, 'report:audit_log': true }, {}, '/', {});
    expect(viewer.sidebar.map((s) => s.key)).toEqual(['dashboard', 'approvals', 'tasks', 'orders', 'clients', 'reports', 'help']);
    const noReports = navigation.build(only('view_orders', 'view_clients', 'view_reports', 'view_audit_log'), {}, {}, '/', {});
    expect(noReports.sidebar.map((s) => s.key)).not.toContain('reports'); // view_reports alone no longer shows Reports: every report is Off
    const targets = navigation.build(only(), { 'report:sales_targets:department': true }, {}, '/', {});
    expect(targets.sidebar.map((s) => s.key)).toContain('sales_targets'); // Sales targets at the Department level
    expect(targets.sidebar.find((s) => s.key === 'sales_targets').href).toBe('/sales-targets');
    expect(navigation.build(only(), { 'report:sales_targets:own': true }, {}, '/', {}).sidebar.map((s) => s.key)).not.toContain('sales_targets'); // Own is the Dashboard box only

    // A module switched off (D-257) hides its pages; a Super Admin page needs the Super Admin.
    expect(navigation.build(only('view_purchase_prices'), { mod_import_stock: false, mod_merchant_trade: false }, {}, '/', {}).sidebar.map((s) => s.key)).not.toContain('procurement');
    const buyer = navigation.build(only('view_purchase_prices'), { mod_merchant_trade: true }, {}, '/merchant', {});
    expect(buyer.sidebar.find((s) => s.key === 'procurement').href).toBe('/merchant');
    const admin = navigation.build(all, { ...allFlags(), superAdmin: false }, {}, '/users', {});
    const labels = admin.bar.items.map((i) => i.label);
    expect(labels).not.toContain('Self-approval rules');
    expect(labels).toContain('Roles and permissions');
  });

  it('the bar marks the page shown and carries the counts', () => {
    const active = (built) => {
      const out = [];
      for (const item of built.bar.items) {
        if (!item.active) continue;
        out.push(item.label);
        for (const child of item.children || []) if (child.active) out.push(child.label);
      }
      return out;
    };
    expect(active(navigation.build(all, allFlags(), {}, '/orders/12', {}))).toEqual(['Active']);
    expect(active(navigation.build(all, allFlags(), {}, '/orders/archived', {}))).toEqual(['Archived']);
    expect(active(navigation.build(all, allFlags(), {}, '/reports/associates', {}))).toEqual(['Report']); // the longest prefix wins
    // D-362: Global pricing settings is reached only from the Products link bar — no menu item is marked.
    expect(active(navigation.build(all, allFlags(), {}, '/pricing/settings', {}))).toEqual([]);
    expect(active(navigation.build(all, allFlags(), {}, '/approvals', { tab: 'prices' }))).toEqual(['Prices']);
    expect(active(navigation.build(all, allFlags(), {}, '/approvals', {}))).toEqual(['All']);
    expect(navigation.sectionKeyFor('/cafin')).toBeNull(); // "/ca" never covers "/cafin"
    // D-379 cosmetic follow-up (16 Nov 2026): a role's Reports tab, its preview and a person's report extras sit under Users & roles.
    for (const page of ['/admin/roles/3/reports', '/admin/roles/3/reports/preview', '/admin/roles/3/permissions', '/users/5/report-extras']) {
      expect([page, navigation.sectionKeyFor(page)]).toEqual([page, 'users']);
    }

    const built = navigation.build(all, ALL_FLAGS, { associateRegistrations: 2, approvals: 5, myTasks: 3, settingsExpiry: 1 }, '/associates', {});
    expect(built.bar.items.find((i) => i.label === 'Registrations').count).toBe(2);
    const side = Object.fromEntries(built.sidebar.map((s) => [s.key, s.count]));
    expect([side.approvals, side.tasks, side.settings, side.orders]).toEqual([5, 3, 1, 0]);
  });

  it('the pages draw the menus from the config', async () => {
    const admin = await loginAs('Admin');
    const dashboard = (await admin.get('/')).text;
    expect(dashboard.split(' data-nav="').length - 1).toBe(13);
    expect(dashboard).not.toContain('class="section-nav"');
    expect(dashboard).not.toContain('class="nav-group"');

    const associates = (await admin.get('/associates?view=list')).text;
    expect(associates).toContain('<nav class="section-nav" aria-label="Associates menu" data-section="associates">');
    expect(associates).toContain('href="/associates/tds">TDS register');
    expect(associates).toContain('href="/associates" class="active" aria-current="page">All associates');
    expect(associates).toContain('href="/associates" class="active" data-nav="associates"');

    const viewer = await loginAs('Viewer / Auditor');
    const clients = (await viewer.get('/clients')).text;
    expect(clients).toContain('data-section="clients"');
    expect(clients).not.toContain('href="/clients/create"');
  });

  it('the order page has a sticky action bar instead of the grey link', async () => {
    const orderId = await createTestOrder(await createTestClient());
    const admin = await loginAs('Admin');
    const page = (await admin.get(`/orders/${orderId}`)).text;
    const start = page.indexOf('data-testid="order-action-bar"');
    expect(start).toBeGreaterThan(-1);
    const bar = page.slice(start, page.indexOf('<div class="card page-wide">', start));
    expect(bar).toContain(`href="/orders/${orderId}/edit">Edit order</a>`);
    expect(bar).toContain('href="#document-review-approval">Documents</a>');
    expect(bar).toContain(`href="/reports/order/${orderId}">Full report</a>`);
    expect(bar).toContain(`action="/orders/${orderId}/duplicate"`);
    expect(bar).toContain('Request cancellation&hellip;</button>');
    expect(bar).toContain(`href="/orders/${orderId}/audit-log">Audit trail</a>`);
    expect(page).not.toContain('Edit Order Details');
    expect(page.split(`action="/orders/${orderId}/duplicate"`).length - 1).toBe(1);
    expect(page).toContain('id="request-cancellation-btn"');

    const viewer = await loginAs('Viewer / Auditor');
    const seen = (await viewer.get(`/orders/${orderId}`)).text;
    expect(seen).toContain('data-testid="order-action-bar"');
    expect(seen).not.toContain('/edit">Edit order</a>');
    expect(seen).not.toContain('/duplicate"');
    expect(seen).not.toContain('Request cancellation&hellip;</button>');
  });

  it('the main buttons stick to the top (order, client and associate pages)', () => {
    const css = fs.readFileSync(path.join(__dirname, '../../public/css/app.css'), 'utf8');
    expect(css).toMatch(/\.order-action-bar,\.sticky-actions\{position:sticky;top:0;/);
    const views = path.join(__dirname, '../../views');
    expect(fs.readFileSync(path.join(views, 'clients/show.njk'), 'utf8')).toContain('class="btn-row sticky-actions"');
    expect(fs.readFileSync(path.join(views, 'associates/show.njk'), 'utf8')).toContain('class="page-header-row sticky-actions"');
  });

  test('D-487: each left-menu section shows the total of its bar — only what the person can open', () => {
    const counts = { clientIntake: 4, piIntake: 1, reorderRequests: 2, disputesOpen: 1, complaintsOpen: 3, associateRegistrations: 2, priceRequests: 5, approvals: 7 };
    const find = (built, key) => built.sidebar.find((e) => e.key === key);
    const allBuilt = navigation.build(() => true, { ...allFlags(), div_export: true }, counts, '/', {});
    expect(find(allBuilt, 'orders').count).toBe(11);
    expect(find(allBuilt, 'approvals').count).toBe(7);
    expect(find(allBuilt, 'associates').count).toBe(7);
    expect(find(allBuilt, 'products').count).toBe(5);
    expect(find(allBuilt, 'clients').count).toBe(0);
    const sales = navigation.build((p) => ['manage_orders', 'view_orders'].includes(p), { ...allFlags(), div_export: true }, counts, '/', {});
    expect(find(sales, 'orders').count).toBe(7);
  });

  // Sheet a00 fixes (owner "approve all and fix all bugs too", 5 Dec 2026).
  const activeLabels = (p, query = {}) => {
    const bar = navigation.build(() => true, { ...allFlags(), div_export: true }, {}, p, query).bar;
    const out = [];
    for (const item of (bar && bar.items) || []) {
      for (const leaf of item.children || [item]) if (leaf.active) out.push(leaf.label);
    }
    return out;
  };
  const hrefsOf = (section) => Object.fromEntries(leaves().filter((l) => l.section === section).map((l) => [l.label, l.href]));

  it('Approvals › Documents and E-mails open their tabs and stay marked on the review pages', () => {
    expect(hrefsOf('approvals').Documents).toBe('/approvals?tab=documents');
    expect(hrefsOf('approvals')['E-mails']).toBe('/approvals?tab=emails');
    expect(activeLabels('/approvals', { tab: 'documents' })).toEqual(['Documents']);
    expect(activeLabels('/approvals', { tab: 'emails' })).toEqual(['E-mails']);
    expect(activeLabels('/approvals', {})).toEqual(['All']);
    expect(activeLabels('/reviews')).toEqual(['Documents']);
    expect(activeLabels('/email-approvals')).toEqual(['E-mails']);
  });

  it("an order's disputes and complaints pages mark Disputes / Complaints, not Active", () => {
    expect(activeLabels('/orders/42/disputes')).toEqual(['Disputes']);
    expect(activeLabels('/orders/42/complaints')).toEqual(['Complaints']);
    expect(activeLabels('/orders/42')).toEqual(['Active']);
    expect(activeLabels('/orders')).toEqual(['Active']);
    expect(activeLabels('/disputes')).toEqual(['Disputes']);
  });

  it('Associates › Payouts opens the associates tab of the payouts page', () => {
    expect(hrefsOf('associates').Payouts).toBe('/incentives/payouts#payouts-associates');
    expect(hrefsOf('finance')['Incentive payouts']).toBe('/incentives/payouts');
  });
});
