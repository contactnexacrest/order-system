'use strict';

/**
 * D-471 (owner 4 Dec 2026: "approve buyer mockups, go with recommendation"; mockups
 * docs/mockups/2026-12-04-buyer-portal 1–4). PHP twin: tests/Integration/BuyerPortalD471Test.php.
 */
const request = require('supertest');
const app = require('../../src/server');
const db = require('../../src/config/db');
const v = require('../../src/services/clientPortalView');
const { createTestClient, createTestOrder, createTestClientLogin } = require('../support/fixtures');

function extractCsrf(html) {
  const m = html.match(/name="_csrf"\s+value="([^"]+)"/);
  if (!m) throw new Error('CSRF token not found in response HTML');
  return m[1];
}

describe('D-471 buyer portal', () => {
  afterAll(async () => { await db.pool.end(); });

  it('what waits for the buyer follows the existing rules', () => {
    const o = { id: 1, status: 'active', current_stage_number: 3 };
    const w = v.waiting(o, { acknowledged_at: null }, 0, false, null, [], null);
    expect(w.map((x) => x.key)).toEqual(['confirm', 'po', 'payment']);
    expect(v.nextLine(o, w)).toBe('Please check the Order Confirmation and confirm your order.');
    expect(v.waitingChip(w)).toBe('Waiting for you: confirm, PO, payment');
    expect(v.waiting(o, null, 0, false, 'You can tell us about a payment after we send you the proforma invoice for this order.', [], null).map((x) => x.key)).toEqual(['po']);
    expect(v.waiting(o, { acknowledged_at: '2026-12-04 10:00:00' }, 0, true, null, [], null)).toEqual([]);
    expect(v.waiting(o, null, 0, false, null, [{ payment_type: 'advance' }], null).map((x) => x.key)).toEqual(['po']);
    expect(v.nextLine(o, v.waiting(o, null, 0, false, null, [], null))).toBe('Upload your signed purchase order and pay the advance. Production starts when your advance reaches us.');
    const shipped = { id: 1, status: 'complete', current_stage_number: 9 };
    expect(v.waiting(shipped, null, 1, true, null, [], null).map((x) => x.key)).toEqual(['review']);
    expect(v.waiting(shipped, null, 1, true, null, [], { rating: 5 })).toEqual([]);
    expect(v.waiting({ id: 1, status: 'cancelled' }, null, 0, false, null, [], null)).toEqual([]);
    expect(v.nextLine(shipped, [])).toBe('Your order has shipped. Thank you.');
  });

  it('the track has five steps and none for a cancelled order', () => {
    expect(v.track({ status: 'active', current_stage_number: 3 })).toEqual(['d', 'c', '', '', '']);
    expect(v.track({ status: 'active', current_stage_number: 7 })).toEqual(['d', 'd', 'd', 'c', '']);
    expect(v.track({ status: 'shipped_docs_sent', current_stage_number: 9 })).toEqual(['d', 'd', 'd', 'd', 'd']);
    expect(v.track({ status: 'lost', current_stage_number: 2 })).toEqual([]);
  });

  it('product line, quantity and PO number', () => {
    expect(v.productLine([{ description: 'Black Galaxy Granite Slabs', quantity: '420.000', unit: 'SQM' }, { description: 'X', quantity: 1, unit: 'PCS' }])).toBe('Black Galaxy Granite Slabs, 420 SQM and 1 more');
    expect(v.qty('1250.500')).toBe('1,250.5');
    expect(v.poNumber({ buyers_po_ref: 'NIL' })).toBeNull();
    expect(v.poNumber({ buyers_po_ref: ' PO-2026-0142 ' })).toBe('PO-2026-0142');
  });

  it('latest from us is newest first and leaves out documents when downloads are hidden', () => {
    const per = [{ order: { id: 7, order_reference: 'NC/SC/ORD/26/0312010' },
      documents: [{ id: 3, document_type_name: 'Proforma Invoice', generated_at: '2026-12-03 10:00:00' }],
      comments: [{ author_type: 'staff', body: 'Samples dispatched today.', created_at: '2026-12-04 09:00:00' }, { author_type: 'client', body: 'Thanks', created_at: '2026-12-04 10:00:00' }] }];
    const l = v.latest(per, false);
    expect(l.map((x) => x.text)).toEqual(['Message from NexaCrest on NC/SC/ORD/26/0312010: "Samples dispatched today."', 'Proforma Invoice ready — NC/SC/ORD/26/0312010']);
    expect(l[0].url).toBe('/client/orders/7#order-updates');
    expect(l[1].url).toBe('/client/documents/3/download');
    expect(v.latest(per, true).map((x) => x.text)).toEqual(['Message from NexaCrest on NC/SC/ORD/26/0312010: "Samples dispatched today."']);
  });

  it('dashboard, order page and My account render; "Forget all remembered computers" forgets them', async () => {
    const email = `jest-d471-${Math.random().toString(16).slice(2, 8)}@nexacrest.test`;
    const clientId = await createTestClient(email);
    await createTestClientLogin(clientId, 'JestBuyerD471pw!');
    const orderId = await createTestOrder(clientId);
    const ref = (await db.queryOne('SELECT order_reference FROM orders WHERE id = :id', { id: orderId })).order_reference;
    const agent = request.agent(app);
    const csrf = extractCsrf((await agent.get('/client/login')).text);
    expect((await agent.post('/client/login').type('form').send({ _csrf: csrf, email, password: 'JestBuyerD471pw!' })).status).toBe(302);

    const home = await agent.get('/client');
    expect(home.text).toContain('data-buyer-todo');
    expect(home.text).toContain(`Upload your signed purchase order — ${ref}`);
    expect(home.text).toContain(`href="/client/orders/${orderId}#purchase-order"`);
    expect(home.text).toContain('data-tab-target="orders-active"');
    expect(home.text).toContain('Active (1)');
    expect(home.text).toContain('class="buyer-track"');
    expect(home.text).toContain('Latest from us');

    const order = await agent.get(`/client/orders/${orderId}`);
    expect(order.text).toContain('data-tab-target="purchase-order"');
    expect(order.text).toContain('<b>Next:</b> Upload your signed purchase order.');
    expect(order.text).toContain('id="order-updates"');

    await db.execute("INSERT INTO outside_remembered_devices (party, party_id, selector, validator_hash, password_fp, expires_at) VALUES ('client', :id, :s, :v, :f, DATE_ADD(NOW(), INTERVAL 30 DAY))",
      { id: clientId, s: require('crypto').randomBytes(12).toString('hex'), v: 'a'.repeat(64), f: 'b'.repeat(64) });
    const n = Number((await db.queryOne("SELECT COUNT(*) AS n FROM outside_remembered_devices WHERE party = 'client' AND party_id = :id AND expires_at > NOW()", { id: clientId })).n);
    expect(n).toBeGreaterThanOrEqual(1); // the test login may already have remembered this browser
    const acc = await agent.get('/client/account');
    expect(acc.text).toContain('data-tab-target="company"');
    expect(acc.text).toContain(`Remembered computers: <b>${n}</b>`);
    expect(acc.text).not.toContain('<input type="text"');
    const res = await agent.post('/client/account/forget-devices').type('form').send({ _csrf: extractCsrf(acc.text) });
    expect(res.status).toBe(302);
    expect(res.headers.location).toBe('/client/account#login');
    expect(Number((await db.queryOne("SELECT COUNT(*) AS n FROM outside_remembered_devices WHERE party = 'client' AND party_id = :id", { id: clientId })).n)).toBe(0);
    expect((await agent.get('/client/account')).text).toContain('No computer is remembered');
  });
});
