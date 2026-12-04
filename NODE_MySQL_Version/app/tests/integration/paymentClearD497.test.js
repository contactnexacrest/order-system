'use strict';

const crypto = require('crypto');
const db = require('../../src/config/db');
const partPaymentService = require('../../src/services/partPaymentService');
const makerCheckerGuard = require('../../src/services/makerCheckerGuard');
const selfApprovalRules = require('../../src/services/selfApprovalRules');
const permissionRepository = require('../../src/repositories/permissionRepository');
const { createTestClient, createTestOrder } = require('../support/fixtures');

/**
 * D-497 (4 Dec 2026, owner: "Finance only, sales doesn't need buyers payment" and
 * "A, MD/ED can be the second person"): buyer payments are Finance only, and the
 * person who recorded a buyer payment does not also clear it — a second Accounts /
 * Finance person, or the MD or ED, clears it. Admin › Self-approval rules
 * (payment_clear, default MD and ED as every D-221 rule) decides who may clear their own.
 *
 * The test database also ticks Admin for payment_clear (globalSetup) so older tests that
 * record and clear as one Admin keep working. Jest runs files in parallel on one database,
 * so this file leaves that row alone and checks the rule with roles that are not ticked;
 * PaymentClearD497Test (PHP, run one at a time) removes it and checks Admin too.
 */
describe('D-497: buyer payments are Finance only; the recorder does not clear', () => {
  afterAll(async () => {
    await db.pool.end();
  });

  async function createTestUser(roleName) {
    const role = await db.queryOne('SELECT id FROM roles WHERE name = :name', { name: roleName });
    const email = `jest-d497-${crypto.randomBytes(4).toString('hex')}@nexacrest.test`;
    const result = await db.execute(
      `INSERT INTO users (name, email, phone, password_hash, role_id, is_active, force_password_change, two_fa_enabled)
       VALUES ('Jest D-497 User', :email, NULL, 'x', :role_id, 1, 0, 0)`,
      { email, role_id: role.id }
    );
    return { id: Number(result.insertId), roleId: Number(role.id) };
  }

  /** An order whose advance was received in full, recorded by recorderId. */
  async function advanceRecordedBy(recorderId) {
    const orderId = await createTestOrder(await createTestClient());
    await db.execute(
      `INSERT INTO order_payment_receipts (order_id, leg, amount, received_on, exchange_rate, inr_credited, bank_reference, recorded_by)
       VALUES (:o, 'advance', 1000, '2026-12-01', 90, 90000, :ref, :u)`,
      { o: orderId, ref: `UTR-D497-${orderId}`, u: recorderId }
    );
    return orderId;
  }

  const check = (orderId, userId) => partPaymentService.clearCheck(orderId, 'advance', null, false, '', userId);

  it('the one who recorded does not clear; a second Finance person, the MD or the ED does', async () => {
    const accounts = await createTestUser('Accounts Executive');
    const orderId = await advanceRecordedBy(accounts.id);

    expect(await check(orderId, accounts.id)).toEqual({ error: partPaymentService.SAME_PERSON });
    expect(partPaymentService.SAME_PERSON).toBe('You recorded this payment yourself — another person must clear it: a second Accounts / Finance person, or the MD or ED (D-076).');

    for (const role of ['Accounts Executive', 'Finance Manager', 'Managing Director', 'Executive Director']) {
      expect([role, await check(orderId, (await createTestUser(role)).id)]).toEqual([role, { short: null }]);
    }
  });

  it('the MD and ED may clear what they recorded by default; others only when ticked', async () => {
    expect(Object.keys(selfApprovalRules.RULES)).toContain('payment_clear');
    const names = (await selfApprovalRules.roleNames('payment_clear')).filter((n) => n !== 'Admin'); // Admin: the test-database row only
    expect(names.sort()).toEqual(['Executive Director', 'Managing Director']);

    for (const role of ['Managing Director', 'Executive Director']) {
      const boss = await createTestUser(role);
      expect([role, await check(await advanceRecordedBy(boss.id), boss.id)]).toEqual([role, { short: null }]);
    }
    const fm = await createTestUser('Finance Manager');
    expect(await makerCheckerGuard.selfApprovalAllowed('payment_clear', fm.id)).toBe(false);
    expect(await check(await advanceRecordedBy(fm.id), fm.id)).toEqual({ error: partPaymentService.SAME_PERSON });
  });

  it('buyer payments are Finance only', async () => {
    for (const role of ['Export Executive', 'Sales/Export Manager', 'Sales Director']) {
      const u = await createTestUser(role);
      const p = await permissionRepository.effectivePermissions(u.id, u.roleId);
      expect([role, !!p.view_buyer_payments, !!p.manage_payments, !!p.clear_payments, !!p.view_selling_prices]).toEqual([role, false, false, false, true]);
    }
    for (const role of ['Accounts Executive', 'Finance Manager']) {
      const u = await createTestUser(role);
      const p = await permissionRepository.effectivePermissions(u.id, u.roleId);
      expect([role, !!p.view_buyer_payments, !!p.manage_payments, !!p.clear_payments]).toEqual([role, true, true, true]);
    }
  });
});
