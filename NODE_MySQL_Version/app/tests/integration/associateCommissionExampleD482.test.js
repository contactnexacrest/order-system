'use strict';

/**
 * D-482 (owner 4 Dec 2026: "yes go ahead with example in fold"): "See an example with numbers" — one made-up order, with
 * his own % (Option 2, when he may see %), India / abroad wording, and the payment date from the real settings.
 * PHP twin: tests/Integration/AssociateCommissionExampleD482Test.php.
 */
const bcrypt = require('bcrypt');
const crypto = require('crypto');
const db = require('../../src/config/db');
const incentiveRepository = require('../../src/repositories/incentiveRepository');
const associateRepository = require('../../src/repositories/associateRepository');
const example = require('../../src/services/associateCommissionExample');

const MONTHLY = { run: 'monthly', last_day: true, day: 0, cutoff_day: 20, due_days: 0 };

describe('D-482 commission example', () => {
  let md;
  afterAll(async () => { await db.pool.end(); });
  beforeEach(async () => {
    const role = await db.queryOne("SELECT id FROM roles WHERE name = 'Managing Director'");
    md = (await db.execute(
      `INSERT INTO users (name, email, phone, password_hash, role_id, is_active, force_password_change, two_fa_enabled, is_super_admin)
       VALUES ('Jest D482 MD', :email, NULL, :hash, :r, 1, 0, 0, 0)`,
      { email: `jest-d482-${crypto.randomBytes(4).toString('hex')}@email.com`, hash: await bcrypt.hash('JestD482!12345', 4), r: role.id },
    )).insertId;
    for (const [k, v] of Object.entries({ rc_first_pct: '4.00', rc_repeat_pct: '2.50', rc_earning_months: '24', associate_tds_pct: '2.00' })) {
      await incentiveRepository.setSetting(k, v, md);
    }
  });

  async function associate(fields = {}) {
    const f = { commission_mode: 'rate_card', access_level: 'full', based_in: 'india', ...fields };
    const r = await db.execute(`INSERT INTO associates (name, status, commission_mode, access_level, based_in, currency_code, email, portal_enabled)
      VALUES (:n, 'active', :m, :l, :b, 'INR', :e, 1)`, { n: `D482 Assoc ${crypto.randomBytes(3).toString('hex')}`, m: f.commission_mode, l: f.access_level, b: f.based_in, e: `d482-${crypto.randomBytes(4).toString('hex')}@assoc.test` });
    return associateRepository.find(r.insertId);
  }

  test('Option 2 in India, with his own %', async () => {
    const ex = await example.build(await associate(), MONTHLY);
    expect(ex.lines).toEqual([
      '**10 Jan:** we send your new client the Proforma Invoice. It is their first order, so your % is fixed at **4%**.',
      '**28 Feb:** the goods are shipped. The Commercial Invoice shows an FOB value of **USD 40,000.00**.',
      'Your commission: 4% × USD 40,000.00 = **USD 1,600.00**.',
      '**15 Mar:** the buyer\'s last payment reaches our bank at an exchange rate of ₹84.00 per USD. Your commission is fixed at **₹1,34,400.00** — this will not change.',
      '**31 Mar:** we pay it in our monthly payment (point 4 above): **₹1,34,400.00 less TDS of 2% (₹2,688.00) = ₹1,31,712.00** to your bank account, by bank transfer. TDS is deducted as the law requires. We pay all bank charges.',
      '**Their next order** earns your repeat %, **2.5%**, worked out the same way — for 24 months from their first order.',
    ]);
    expect(ex.note).toBe('Made-up figures, with your own %.');
  });

  test('abroad without the right to see % gets made-up % and SWIFT', async () => {
    const ex = await example.build(await associate({ access_level: 'starter', based_in: 'abroad' }), MONTHLY);
    expect(ex.lines[0]).toContain('fixed at **3%**');
    expect(ex.lines[4]).toContain('we send **₹1,00,800.00 by SWIFT**. Your bank turns it into your currency at its own exchange rate. All charges until the money reaches your bank are ours');
    expect(ex.lines[ex.lines.length - 1]).toBe('A payment below the minimum payout abroad is added to your next payment.');
    expect(ex.note).toBe('Made-up figures and %.');
  });

  test('ladder wording', async () => {
    const ex = await example.build(await associate({ commission_mode: 'ladder' }), MONTHLY);
    expect(ex.lines[0]).toContain('the % of the level you have reached; say **3%**');
    expect(ex.lines[5]).toBe('**Your next orders** are worked out the same way, each with the % of your level when its Proforma Invoice is sent.');
  });

  test('the payment date follows the settings', () => {
    const paid = new Date(Date.UTC(2027, 2, 15));
    const date = (s) => example.payDate(paid, s).toISOString().slice(0, 10);
    expect(date(MONTHLY)).toBe('2027-03-31');
    expect(date({ ...MONTHLY, due_days: 30 })).toBe('2027-04-30');
    expect(date({ ...MONTHLY, due_days: 10 })).toBe('2027-04-30');
    expect(date({ ...MONTHLY, last_day: false, day: 5, cutoff_day: 0 })).toBe('2027-04-05');
    expect(date({ ...MONTHLY, run: 'weekly', day: 5 })).toBe('2027-03-19');
  });

  test('the fold escapes text and bolds the marked parts', () => {
    expect(example.html('**15 Mar:** a <b> & "x"')).toBe('<b>15 Mar:</b> a &lt;b&gt; &amp; &quot;x&quot;');
  });
});
