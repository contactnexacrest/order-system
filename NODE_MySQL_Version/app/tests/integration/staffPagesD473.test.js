'use strict';

/**
 * D-473 (owner 4 Dec 2026: "approve staff mockups, go with recommendation"; layout only — every step
 * and gate unchanged). PHP twin: tests/Integration/StaffPagesD473Test.php.
 */
const request = require('supertest');
const app = require('../../src/server');
const db = require('../../src/config/db');
const orderProductRepository = require('../../src/repositories/orderProductRepository');
const { nextStep } = require('../../src/services/orderTopView');
const clientStaffView = require('../../src/services/clientStaffView');
const { TEST_ADMIN_EMAIL, TEST_ADMIN_PASSWORD } = require('../support/globalSetup');
const { createTestClient, createTestOrder } = require('../support/fixtures');

describe('D-473 staff order page top and client page', () => {
  let agent;
  beforeAll(async () => {
    agent = request.agent(app);
    const csrf = (await agent.get('/login')).text.match(/name="_csrf"\s+value="([^"]+)"/)[1];
    expect((await agent.post('/login').type('form').send({ _csrf: csrf, email: TEST_ADMIN_EMAIL, password: TEST_ADMIN_PASSWORD })).status).toBe(302);
  });
  afterAll(async () => { await db.pool.end(); });

  it('the next step names the current step and what it waits on', () => {
    expect(nextStep('1', 'active', false, 1)).toEqual({ step: '1', title: 'Prepare Quotation', anchor: 'step-1-quotation-prepare',
      waiting: '1 line is below the lowest price for this order — raise the price or ask the MD to approve it.' });
    expect(nextStep('s7', 'active', false, 2)).toEqual({ step: '7', title: 'Supplier PO', anchor: 'step-group-stage-5', waiting: null });
    expect(nextStep('5', 'active', false, 2).waiting).toBe('2 lines are below the lowest price for this order — raise the price or ask the MD to approve it.');
    expect(nextStep('3', 'lost', false, 0)).toBeNull();
    expect(nextStep('13', 'active', true, 0)).toBeNull();
  });

  it('the client summary facts and needs attention', async () => {
    const orders = [{ id: 1, status: 'active' }, { id: 2, status: 'complete' }, { id: 3, status: 'shipped_docs_sent' }];
    let sv = await clientStaffView.summary(orders, false, { limit: null, open_orders: 1, warning: null }, null, 0);
    expect(sv.facts).toEqual([
      { k: 'Orders', v: '3', s: '1 active · 2 shipped', tab: 'client-orders' },
      { k: 'ECGC credit limit', v: 'Not recorded', s: 'open orders not covered', alert: true, tab: 'ecgc' },
      { k: 'Portal login', v: 'Not created yet', s: 'made when the first advance clears', tab: 'client-portal' },
      { k: 'Agreements', v: 'None', s: 'add one if signed', tab: 'client-documents' },
    ]);
    expect(sv.attention).toEqual([{ text: 'No ECGC credit limit recorded — 1 open order not covered', button: 'Record limit', tab: 'ecgc' }]);
    sv = await clientStaffView.summary([], false, null, { is_active: 1, last_login_at: '2026-12-04 10:20:00' }, null);
    expect(sv.facts.map((f) => f.k)).toEqual(['Orders', 'Portal login']);
    expect(sv.facts[1].s).toBe('last login 04 Dec 2026');
    expect(clientStaffView.money({ USD: 1250, EUR: 90, GBP: 0 })).toBe('USD 1,250.00 + EUR 90.00');
  });

  it('the order page top is laid out as approved, with the actions under More', async () => {
    const orderId = await createTestOrder(await createTestClient());
    await orderProductRepository.add(orderId, 1, 'Granite Slab', null, null, '10', false, 'sqm', '50', '680222');
    const html = (await agent.get(`/orders/${orderId}`)).text;
    expect(html).toContain('data-order-next');
    expect(html).toContain('Next step — Step 1: Prepare Quotation.');
    expect(html).toContain('href="#step-1-quotation-prepare">Open step 1</a>');
    expect(html).toContain('<button type="submit" form="order-archive-form">Archive order</button>');
    expect(html).toContain('onclick="openMarkLost()">Mark as lost&hellip;</button>');
    expect(html).toContain('id="order-archive-form" hidden');
    expect(html).toContain('id="order-mark-lost" hidden');
    expect(html).toContain('class="assignee-add"');
    expect(html).toContain('data-glance-facts');
    expect(html).toContain('<details class="glance-more" open>');
  });

  it('the client page has the summary and tabs', async () => {
    const clientId = await createTestClient();
    await createTestOrder(clientId);
    const html = (await agent.get(`/clients/${clientId}`)).text;
    expect(html).toContain('data-client-facts');
    for (const tab of ['client-overview', 'client-orders', 'client-documents', 'client-portal', 'client-admin']) {
      expect(html).toContain(`data-tab-target="${tab}"`);
    }
    expect(html).toContain('Needs attention');
    expect(html).toContain('Same as everyone (currently');
    expect(html).not.toContain('Inherit global default');
    expect(html).toContain('+ New Order for this client');
    expect(html).toContain('<details class="open-form"><summary>Change buyer inquiry ref&hellip;</summary>');
  });
});
