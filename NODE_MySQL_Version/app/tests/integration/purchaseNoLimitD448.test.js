'use strict';

/** Owner decision D-448 (QA R11-N09). Port of PHP tests/Integration/PurchaseNoLimitD448Test.php. */
const db = require('../../src/config/db');
const purchasingService = require('../../src/services/purchasingService');
const { createTestClient, createTestOrder } = require('../support/fixtures');

describe('D-448 no purchase price limit', () => {
  afterAll(async () => { await db.pool.end(); });

  it('no limit for the line means MD / ED approval', async () => {
    const orderId = await createTestOrder(await createTestClient());
    const r = await db.execute("INSERT INTO order_products (order_id, line_no, description, quantity, unit, unit_price, fob_value) VALUES (:o, 1, 'Hand-typed line', 10, 'pcs', 100, 1000)", { o: orderId });
    expect(await purchasingService.priceLimitCheck({ order_product_id: r.insertId }, 250000)).toEqual({ limit: null, above: true, no_limit: true });
    expect(await purchasingService.priceLimitCheck({ order_product_id: null }, 250000)).toEqual({ limit: null, above: false, no_limit: false });
  });
});
