'use strict';

/**
 * App audit (owner "approve all and fix all bugs too", 5 Dec 2026; mockup docs/mockups/2026-12-05-app-audit a03):
 * below At a glance the staff order page sits in the sitewide tab bar (D-472) — Steps (every step card, in order),
 * Products, Payments, Documents, Communication, Admin — plus the bugs found with it. Layout and words only.
 * PHP twin: tests/Integration/OrderPageTabsTest.php.
 */
const request = require('supertest');
const app = require('../../src/server');
const db = require('../../src/config/db');
const orderProductRepository = require('../../src/repositories/orderProductRepository');
const orderTabsView = require('../../src/services/orderTabsView');
const { TEST_ADMIN_EMAIL, TEST_ADMIN_PASSWORD } = require('../support/globalSetup');
const { createTestClient, createTestOrder, createTestDocument } = require('../support/fixtures');

/** The text between a panel's opening tag and the next panel's (or the end of the tab area). */
function panel(html, id) {
  const start = html.indexOf(`<div id="${id}" data-page-tab-panel`);
  expect(start).toBeGreaterThan(-1);
  const next = html.indexOf('data-page-tab-panel', start + 40);
  const end = html.indexOf('<!-- /order-tabs -->', start);
  return html.slice(start, next !== -1 && next < end ? next : end);
}

describe('Order page tabs (app audit a03) and the bugs fixed with them', () => {
  let agent;
  beforeAll(async () => {
    agent = request.agent(app);
    const csrf = (await agent.get('/login')).text.match(/name="_csrf"\s+value="([^"]+)"/)[1];
    expect((await agent.post('/login').type('form').send({ _csrf: csrf, email: TEST_ADMIN_EMAIL, password: TEST_ADMIN_PASSWORD })).status).toBe(302);
  });
  afterAll(async () => { await db.pool.end(); });

  it('the tabs, words and people helpers', () => {
    expect(orderTabsView.tabs(true, 0, 0).map((t) => t.id)).toEqual(['order-tab-steps', 'order-tab-products', 'order-tab-payments', 'order-tab-documents', 'order-tab-communication', 'order-tab-admin']);
    expect(orderTabsView.tabs(false, 0, 0).map((t) => t.id)).not.toContain('order-tab-admin');
    expect(Object.fromEntries(orderTabsView.tabs(false, 2, 3).map((t) => [t.id, t.count]))).toEqual({
      'order-tab-steps': 0, 'order-tab-products': 2, 'order-tab-payments': 0, 'order-tab-documents': 3, 'order-tab-communication': 0,
    });
    expect(orderTabsView.statusWord('in_review')).toBe('In review');
    expect(orderTabsView.statusWord('pending_approval')).toBe('Pending approval');
    expect(orderTabsView.statusBadge('approved')).toBe('<span class="badge badge-success">Approved</span>');
    expect(orderTabsView.statusBadge('draft')).toBe('<span class="badge badge-muted">Draft</span>');
    expect(orderTabsView.personLabel('Executive Director', 'Executive Director')).toBe('Executive Director');
    expect(orderTabsView.personLabel('Asha', 'Export Executive')).toBe('Asha (Export Executive)');
    expect(orderTabsView.personLabel('Asha', null)).toBe('Asha');
    expect(orderTabsView.personLabel('MM Executive Director', 'Executive Director')).toBe('MM Executive Director');
    expect(orderTabsView.currentStage([{ stage_number: 1, status: 'gate_passed' }, { stage_number: 2, status: 'in_progress' }]).stage_number).toBe(2);
  });

  it('the panels sit in their tabs and the steps keep their order', async () => {
    const orderId = await createTestOrder(await createTestClient());
    await orderProductRepository.add(orderId, 1, 'Granite Slab', null, null, '10', false, 'sqm', '50', '680222');
    const html = (await agent.get(`/orders/${orderId}`)).text;
    expect(html).toContain('<div class="staff-tabs order-tabs" id="order-tabs" data-page-tabs data-order-tabs>');
    expect([...html.matchAll(/data-tab-target="(order-tab-[a-z]+)"/g)].map((m) => m[1])).toEqual(['order-tab-steps', 'order-tab-products', 'order-tab-payments', 'order-tab-documents', 'order-tab-communication', 'order-tab-admin']);
    expect(html).toContain('data-tab-target="order-tab-steps" aria-controls="order-tab-steps" aria-selected="true">Steps</button>');
    expect(panel(html, 'order-tab-products')).toContain('id="step-products"');
    expect(panel(html, 'order-tab-payments')).toContain('id="payment-overview"');
    expect(panel(html, 'order-tab-documents')).toContain('id="document-review-approval"');
    expect(panel(html, 'order-tab-communication')).toContain('id="order-updates"');
    expect(panel(html, 'order-tab-admin')).toContain('<h2>Admin Override</h2>');
    expect(panel(html, 'order-tab-admin')).toContain('Force-Generate a Document');
    const steps = panel(html, 'order-tab-steps');
    let last = -1;
    for (const id of ['phase-booking', 'step-1-quotation-prepare', 'step-group-stage-2', 'step-group-stage-4', 'phase-production', 'phase-shipment', 'order-financials', 'step-group-stage-9', 'step-complete', 'phase-aftersales', 'step-additional-documents', 'disputes']) {
      const pos = steps.indexOf(`id="${id}"`);
      expect([id, pos > last]).toEqual([id, true]);
      last = pos;
    }
    expect(html).toContain('data-subtab-target="payment-overview-snapshot"');
    expect(html).not.toContain('data-tab-target="payment-overview-');
    expect(html).toContain('function showTabOf(el)');
    expect(html).toContain('showTabOf(el);');
    expect(html).toContain('showTab(stepsPanel);');
    expect(html).toContain('Next step — Step 1: Prepare Quotation.</b> <span class="muted small" data-next-stage>(stage 1 of 9 on the line above:');
  });

  it('wording fixes and the Products card', async () => {
    const orderId = await createTestOrder(await createTestClient());
    await orderProductRepository.add(orderId, 1, 'Granite Slab', null, null, '10', false, 'sqm', '50', '680222');
    const html = (await agent.get(`/orders/${orderId}`)).text;
    expect(html).not.toContain('listed in the sidebar');
    expect(html).not.toContain('(D-449)');
    expect(html).not.toContain('Rule D-212');
    expect(html).not.toContain('(show removed)');
    expect(html).toContain('Every generated document for this order is listed in the Documents tab.');
    expect(html).toContain('are attached in the Steps tab, at <a href="#step-additional-documents">Step 14 &middot; Additional Documents</a>.</p>');
    expect(html).toContain('additional-documents/removed">Show removed documents</a>');
    expect(html).toContain('<h3>Goods (1 line)</h3>');
    expect(html).not.toContain('<h3>Products (');
    expect(html).toContain('class="btn-sm btn-danger-outline">Delete</button>');
    expect(html).toContain('<details class="how-it-works" data-communication-how><summary>How it works</summary>');
    expect(html).toContain('<details class="how-it-works" data-step-note><summary>How it works</summary>');
    expect(html).not.toContain('Executive Director (Executive Director)');
  });

  it('the locked gates say what unlocks them (was missing on Node)', async () => {
    const orderId = await createTestOrder(await createTestClient());
    const html = (await agent.get(`/orders/${orderId}`)).text;
    expect(html).toContain('<p class="muted">Generate the Quotation first to unlock this gate.</p>');
    expect(html).toContain('<p class="muted">Clear the advance payment first to unlock this gate.</p>');
  });

  it('an approved document is never also "Not sent for review"', async () => {
    const orderId = await createTestOrder(await createTestClient());
    await createTestDocument(orderId, 'QT', 'approved'); // approved, no reviewer row (as on order 44 / 55)
    const docs = panel((await agent.get(`/orders/${orderId}`)).text, 'order-tab-documents');
    expect(docs).toContain('<span class="review-pill good">✓ Approved</span>');
    expect(docs).not.toContain('Not sent for review');
    expect(docs).not.toContain('Not yet sent for review');
    expect(docs).toContain('<span class="badge badge-success">Approved</span>');
    const orderId2 = await createTestOrder(await createTestClient());
    await createTestDocument(orderId2, 'QT', 'draft');
    const docs2 = panel((await agent.get(`/orders/${orderId2}`)).text, 'order-tab-documents');
    expect(docs2).toContain('⚠ Not sent for review');
    expect(docs2).toContain('<span class="badge badge-muted">Draft</span>');
  });
});
