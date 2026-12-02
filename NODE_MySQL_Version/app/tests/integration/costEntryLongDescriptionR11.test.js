'use strict';

/**
 * QA Round 11, R11-N06: the associate commission cost line can pass 255 characters; it must be saved in full.
 * Port of PHP tests/Integration/CostEntryLongDescriptionR11Test.php.
 */
const db = require('../../src/config/db');
const incentiveRepository = require('../../src/repositories/incentiveRepository');
const { createTestClient, createTestOrder } = require('../support/fixtures');

describe('R11-N06 long cost entry description', () => {
  afterAll(async () => { await db.pool.end(); });

  it('the column is TEXT', async () => {
    const r = await db.queryOne("SELECT DATA_TYPE AS t FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'order_cost_entries' AND column_name = 'description'");
    expect(String(r.t).toLowerCase()).toBe('text');
  });

  it('a long associate description is saved in full', async () => {
    const role = await db.queryOne("SELECT id FROM roles WHERE name = 'Managing Director'");
    const u = await db.execute(`INSERT INTO users (name, email, phone, password_hash, role_id, is_active, force_password_change, two_fa_enabled)
      VALUES ('Jest R11 N06', :email, NULL, 'x', :role, 1, 0, 0)`, { email: `jest-r11n06-${Math.random().toString(16).slice(2, 10)}@nexacrest.test`, role: role.id });
    const orderId = await createTestOrder(await createTestClient());
    const text = "Associate commission, line 2 approved below the associate's lowest price: USD 812.40 less; ".repeat(5);
    expect(text.length).toBeGreaterThan(255);
    const id = await incentiveRepository.addCostEntry(orderId, 'associate', text, 1000, new Date().toISOString().slice(0, 10), u.insertId);
    expect((await db.queryOne('SELECT description FROM order_cost_entries WHERE id = :id', { id })).description).toBe(text);
  });
});
