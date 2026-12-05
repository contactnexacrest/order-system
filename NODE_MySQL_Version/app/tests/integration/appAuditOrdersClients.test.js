'use strict';

const crypto = require('crypto');
const bcrypt = require('bcrypt');
const request = require('supertest');
const app = require('../../src/server');
const db = require('../../src/config/db');
const orderRepository = require('../../src/repositories/orderRepository');
const clientIntakeRepository = require('../../src/repositories/clientIntakeRepository');
const disputeRepository = require('../../src/repositories/disputeRepository');
const reorderRepository = require('../../src/repositories/orderReorderRequestRepository');
const { TEST_ADMIN_EMAIL, TEST_ADMIN_PASSWORD } = require('../support/globalSetup');
const { createTestClient, createTestOrder } = require('../support/fixtures');

/**
 * Port of AppAuditOrdersClientsTest.php — app audit 5 Dec 2026 (owner "approve all and fix all bugs too"; mockups
 * a03 Orders and a04 Clients): the Orders and Clients pages in the one standard style, layout only.
 */
describe('App audit: Orders and Clients pages', () => {
  let agent;
  let adminId;

  function csrfOf(html) {
    return html.match(/name="_csrf"\s+value="([^"]+)"/)[1];
  }

  async function createUser(roleName) {
    const role = await db.queryOne('SELECT id FROM roles WHERE name = :n', { n: roleName });
    const result = await db.execute(
      `INSERT INTO users (name, email, phone, password_hash, role_id, is_active, force_password_change, two_fa_enabled)
       VALUES (:name, :email, NULL, :hash, :role_id, 1, 0, 0)`,
      { name: `Audit User ${crypto.randomBytes(3).toString('hex')}`, email: `jest-audit-${crypto.randomBytes(4).toString('hex')}@nexacrest.test`, hash: await bcrypt.hash('x', 4), role_id: role.id }
    );
    return result.insertId;
  }

  beforeAll(async () => {
    agent = request.agent(app);
    const csrf = csrfOf((await agent.get('/login')).text);
    await agent.post('/login').type('form').send({ _csrf: csrf, email: TEST_ADMIN_EMAIL, password: TEST_ADMIN_PASSWORD });
    adminId = (await db.queryOne('SELECT id FROM users WHERE email = :e', { e: TEST_ADMIN_EMAIL })).id;
  });

  afterAll(async () => {
    await db.pool.end();
  });

  // ---------------------------------------------------------------- Orders list

  it('the Orders Find box searches the order ref, and the status filters are tabs', async () => {
    const orderId = await createTestOrder(await createTestClient());
    const ref = (await orderRepository.find(orderId)).order_reference;
    const html = (await agent.get(`/orders?view=list&status=all&q=${encodeURIComponent(ref)}`)).text;
    expect(html).toContain(`href="/orders/${orderId}"`);
    expect(html).toContain(`<input type="search" name="q" value="${ref}"`);
    expect(html).toMatch(/class="tab-btn" aria-selected="true" href="\/orders\?status=all&amp;q=[^"]+">All <span class="nav-badge">1<\/span>/);
    expect(html).not.toContain('a card for every order');
    expect(html).not.toContain('View Archived Orders');
    expect(html).not.toContain('btn-accent');
    const none = (await agent.get(`/orders?view=list&status=all&q=no-such-order-${crypto.randomBytes(4).toString('hex')}`)).text;
    expect(none).toContain('No order matches this search');
  });

  it('an order card shows at most three assignees, then +N', async () => {
    const users = [];
    for (let i = 0; i < 5; i++) users.push(await createUser('Export Executive'));
    const orderId = await createTestOrder(await createTestClient(), 'FOB', 'Standard — New Buyer', 'USD', null, null, users);
    const ref = (await orderRepository.find(orderId)).order_reference;
    const html = (await agent.get(`/orders?view=list&status=all&q=${encodeURIComponent(ref)}`)).text;
    expect(html.split('data-assignee-chip').length - 1).toBe(3);
    expect(html).toMatch(/data-assignee-more title="[^"]+">\+2<\/span>/);
  });

  it('archived orders: Restore is not green', async () => {
    const orderId = await createTestOrder(await createTestClient());
    await orderRepository.archive(orderId, adminId);
    const html = (await agent.get('/orders/archived')).text;
    expect(html).toContain('<h1>Archived orders</h1>');
    expect(html).toContain('class="btn-sm btn-secondary">Restore</button>');
    expect(html).not.toContain('btn-success');
  });

  // ---------------------------------------------------------------- Order forms (bug: "40.00% adv" on Node)

  it('BUG: the New order preset shows whole percentages, as PHP ("40% adv", not "40.00% adv")', async () => {
    const html = (await agent.get('/orders/create')).text;
    expect(html).toContain('Standard — New Buyer (40% adv / 60% bal)');
    expect(html).not.toContain('.00% adv');
  });

  it('the edit form legends are sentence case and Freight / Insurance are the same width', async () => {
    const orderId = await createTestOrder(await createTestClient());
    const html = (await agent.get(`/orders/${orderId}/edit`)).text;
    expect(html).toContain('<legend>Commercial terms</legend>');
    expect(html).toContain('<legend>Indicative freight / insurance');
    expect(html).toContain('<label id="insurance-field">Insurance');
    expect(html).not.toContain('id="insurance-field" class="full"');
  });

  // ---------------------------------------------------------------- Quotation requests / PI-stage details

  it('Quotation requests are cards with Waiting and Resolved tabs', async () => {
    const id = await clientIntakeRepository.create({
      company_legal_name: 'Audit Card Buyer Ltd', billing_address: '1 Audit Street', billing_address_line1: null, billing_address_line2: null,
      billing_city: null, billing_postcode: null, billing_country: 'Netherlands', vat_eori_tax_no: null, contact_person: 'Chief Buyer',
      email: `audit-${crypto.randomBytes(4).toString('hex')}@intake-audit.example`, phone: null, country_of_destination: 'Netherlands',
      port_of_discharge_text: null, coo_type: null, incoterm_preference: 'CIF', container_type_text: null, buyer_own_reference: null, notes: null,
    }, '127.0.0.1');
    const html = (await agent.get('/client-intake?view=list')).text;
    expect(html).toContain('<h1>Quotation requests</h1>');
    expect(html).not.toContain('/quotation-details</code>');
    expect(html).toMatch(/data-tab-target="waiting" aria-selected="true">Waiting <span class="nav-badge">\d+<\/span>/);
    expect(html).toContain('Resolved (last 20)');
    expect(html).toContain('href="/client-intake?resolved=all#resolved"');
    expect(html).toContain(`action="/client-intake/${id}/accept"`);
    expect(html).toContain('<button type="submit" class="btn-sm">Accept</button>');
    expect(html).toContain('class="btn-sm btn-danger-outline">Reject&hellip;</button>');
    expect(html).toContain('name="reason" class="reason-field"');
    expect(html).not.toContain('btn-success');
  });

  it('PI-stage details has the menu name and no path', async () => {
    const html = (await agent.get('/pi-intake-review?view=list')).text;
    expect(html).toContain('<h1>PI-stage details</h1>');
    expect(html).not.toContain('/pi-details/');
    expect(html).toContain('<details class="how-it-works"><summary>How it works</summary>');
  });

  // ---------------------------------------------------------------- Reorder requests / disputes

  it('a resolved reorder request shows its lines read-only and who resolved it', async () => {
    const clientId = await createTestClient();
    const orderId = await createTestOrder(clientId);
    const id = await reorderRepository.create(clientId, orderId, 'Audit reorder.');
    await reorderRepository.markRejected(id, adminId, 'The client asked for a new design instead.');
    const name = (await db.queryOne('SELECT name FROM users WHERE id = :id', { id: adminId })).name;
    const html = (await agent.get(`/reorder-requests/${id}`)).text;
    expect(html).toContain('data-reorder-resolved');
    expect(html).toContain('<span class="badge badge-danger">Rejected</span>');
    expect(html).toContain(`by ${name} on `);
    expect(html).toContain('Reason: The client asked for a new design instead.');
    expect(html).not.toContain('Back to Reorder Requests');
  });

  it('the order dispute log is cards, not pill summaries', async () => {
    const orderId = await createTestOrder(await createTestClient());
    await disputeRepository.create(orderId, '2026-12-04', 'Buyer', 'Audit dispute card.', null, null);
    const html = (await agent.get(`/orders/${orderId}/disputes`)).text;
    expect(html).toContain('data-dispute-entry');
    expect(html).toContain('<strong>Notice 04 Dec 2026</strong>');
    expect(html).not.toContain('<summary>2026-12-04');
  });

  // ---------------------------------------------------------------- Clients

  it('the Clients list has Find, tabs and 30 a page', async () => {
    const prefix = `Audit Paging ${crypto.randomBytes(3).toString('hex')}`;
    for (let i = 0; i < 31; i++) {
      const id = await createTestClient();
      await db.execute('UPDATE clients SET company_legal_name = :n WHERE id = :id', { n: `${prefix} ${String(i).padStart(2, '0')}`, id });
    }
    const html = (await agent.get(`/clients?q=${encodeURIComponent(prefix)}`)).text;
    // Owner 5 Dec 2026 ("approve 3"): one tab bar All · Clients · Prospects · Deactivated; counts follow the search.
    expect(html).toMatch(/class="tab-btn" aria-selected="true" href="\/clients\?q=[^"]+" data-client-tab="all">All <span class="nav-badge">31<\/span>/);
    expect(html).toContain('data-client-tab="clients">Clients <span class="nav-badge">31</span>');
    expect(html).toContain('data-client-tab="prospects">Prospects <span class="nav-badge">0</span>');
    expect(html).toContain('data-client-tab="inactive">Deactivated <span class="nav-badge">0</span>');
    expect(html).toContain('1&ndash;30 of 31');
    expect(html).toContain('Next &rsaquo;');
    expect(html.split(`${prefix} `).length - 1).toBe(30);
    expect(html).not.toContain('+ New Client');
    expect(html).toContain('<details class="how-it-works" data-quotation-form-link>');
    const page2 = (await agent.get(`/clients?q=${encodeURIComponent(prefix)}&page=2`)).text;
    expect(page2).toContain('31&ndash;31 of 31');
  });

  it('deactivated clients: Reactivate is not green', async () => {
    const id = await createTestClient();
    await db.execute('UPDATE clients SET is_active = 0 WHERE id = :id', { id });
    const ref = (await db.queryOne('SELECT client_unique_number FROM clients WHERE id = :id', { id })).client_unique_number;
    const html = (await agent.get(`/clients/inactive?q=${encodeURIComponent(ref)}`)).text;
    expect(html).toContain('class="tab-btn" aria-selected="true" href="/clients/inactive?q=');
    expect(html).toContain('data-client-tab="inactive">Deactivated <span class="nav-badge">1</span>');
    expect(html).toContain('data-client-tab="all">All <span class="nav-badge">0</span>'); // the active counts follow the search too
    expect(html).toContain('class="btn-sm btn-secondary">Reactivate</button>');
    expect(html).not.toContain('btn-success');
  });

  it('client edit is one form, and the agreement forms are on the client page', async () => {
    const id = await createTestClient();
    const edit = (await agent.get(`/clients/${id}/edit`)).text;
    expect(edit.split('<form method="post" action="/clients/').length - 1).toBe(1); // one form, one Save
    expect(edit).not.toContain('/agreement-footer"');
    expect(edit).not.toContain('/agreement/upload"');
    expect(edit).toContain('#client-documents">Documents &amp; agreements</a>');
    const show = (await agent.get(`/clients/${id}`)).text;
    expect(show).toContain(`action="/clients/${id}/agreement-footer"`);
    expect(show).toContain(`action="/clients/${id}/agreement/upload"`);
    expect(show).toContain(`<a class="btn btn-sm" href="/orders/create?client_id=${id}">+ New order</a>`);
  });

  // ---------------------------------------------------------------- Agreements

  it('agreements have one filter bar and a navy add button', async () => {
    const html = (await agent.get('/agreements?view=list')).text;
    expect(html).toContain('<a class="btn" href="/agreements/new">+ Add agreement</a>');
    expect(html).toContain('data-agreements-filter');
    expect(html).not.toContain('filter-chip');
    const form = (await agent.get('/agreements/new')).text;
    expect(form).toContain('<button type="submit" class="btn-sm">Save agreement</button> <a class="btn-sm btn-secondary" href="/agreements">Cancel</a>');
  });
});
