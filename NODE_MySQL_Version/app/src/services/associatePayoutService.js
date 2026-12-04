'use strict';

/**
 * Owner decision D-264 (7 Nov 2026): an associate's commission is fixed by itself
 * the moment the buyer has paid the order in full (the last buyer receipt cleared
 * with the rupees credited recorded) — in the order's currency and in rupees at the
 * rate of ALL the buyer's payments — and never changes afterwards. The payout is
 * created at once, the associate is told, and the order's profit uses the fixed
 * amount. A daily job holds it while a buyer claim is open, works it out again (at
 * the same fixed rate) after an agreed discount or settled claim, and carries an
 * abroad associate's small amounts to the next run. The team incentive keeps the
 * MD's lock (D-245). Paying it records what the payment really cost; the
 * difference is a company cost ("Associate payout costs"), never the order's.
 *
 * PHP twin: app/src/Services/AssociatePayoutService.php.
 */

const db = require('../config/db');
const { short } = require('../helpers/dates');
const incentiveRepository = require('../repositories/incentiveRepository');

const CLAIM_HOLD_REASON = 'A buyer claim on this order is open — the commission waits until it is resolved.';
const UNPAID_HOLD_REASON = 'The buyer did not pay this order in full — no commission is due on it.';

const money = (v) => Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const { round2, round6 } = require('../helpers/money');
const ymd = (v) => (v instanceof Date ? v.toISOString().slice(0, 10) : String(v || '').slice(0, 10));
const today = () => new Date(Date.now() + 5.5 * 3600 * 1000).toISOString().slice(0, 10);
const nowSql = () => new Date(Date.now() + 5.5 * 3600 * 1000).toISOString().slice(0, 19).replace('T', ' ');

function associateCommission() { return require('./associateCommission'); }
function associateRepository() { return require('../repositories/associateRepository'); }
function orderRepository() { return require('../repositories/orderRepository'); }
function associateService() { return require('./associateService'); }

/** Someone to record the fixed commission's cost line as: whoever cleared the last payment, else the first MD / admin. */
async function actingUserId(orderId, userId = null) {
  if (userId && Number(userId) > 0) return Number(userId);
  const r = await db.queryOne('SELECT COALESCE(balance_cleared_by, freight_cleared_by, advance_cleared_by) AS u FROM order_payment_status WHERE order_id = :o', { o: orderId });
  if (r && Number(r.u) > 0) return Number(r.u);
  const u = await db.queryOne('SELECT id FROM users ORDER BY is_super_admin DESC, id LIMIT 1');
  return u ? Number(u.id) : 0;
}

/** Whether the associate is paid in rupees (based in India). */
function isIndia(associate) {
  return ((associate && associate.based_in) || 'india') === 'india';
}

/**
 * D-264 (B): the currency the associate is paid in — India always INR (whatever an old
 * record says); abroad their chosen trading currency, USD when none (INR is refused abroad).
 * The portal's "How it works" and the "How we set your commission" box both use it.
 */
function payCurrency(associate) { // eslint-disable-line no-unused-vars
  // D-469 (owner 4 Dec 2026, confirmed twice; Agreement 7.3 / 7.4): every associate is paid in rupees.
  return 'INR';
}

/** "₹83.45" — the fixed rate, to the paisa. */
function rateText(rate) {
  return `₹${money(rate)}`;
}

/** Once fixed (D-470 wording): "We will pay you ₹104,312.50 (exchange rate ₹83.45 per USD, set on 12 Nov 2026; this will not change)". */
function fixedRupeeLine(inr, rate, currency, fixedOn) {
  return `We will pay you ₹${money(inr)} (exchange rate ${rateText(rate)} per ${currency}, set on ${short(ymd(fixedOn))}; this will not change)`;
}

/** D-470 (owner 4 Dec 2026): who pays which bank charges on a transfer abroad — always OUR (SHA removed). */
const ABROAD_CHARGES_TEXT = "All charges until the money reaches your bank are ours; your own bank's charges for receiving and converting it are yours.";

function currencyName(cur) {
  return { USD: 'US dollars', EUR: 'euros', GBP: 'pounds sterling', INR: 'rupees' }[cur] || cur;
}

/** The "How your commission is fixed" box, worded for India or abroad. */
async function howFixedBox(associate) {
  const title = 'How we set your commission — it does not change later';
  // D-470 (owner 4 Dec 2026): "exchange rate", never just "rate"; one rule for India and abroad (D-469).
  const fixed = "Your commission is a percentage of the value of the goods (FOB), in the order's currency. When the buyer has paid in full, we fix it in Indian rupees at the exchange rate of the buyer's payment — it does not change after that. ";
  if (isIndia(associate)) return { title, text: `${fixed}We pay you that rupee amount. We pay all bank charges.` };
  return { title, text: `${fixed}We send you that rupee amount; your bank turns it into your currency at its own exchange rate. ${ABROAD_CHARGES_TEXT}` };
}

/** The message the associate gets when the commission is fixed (portal notice and e-mail, mockup 7). */
async function fixedMessage(associate, order, a, dueOn, runOn) {
  const cur = String(a.currency);
  const level = associateCommission().rateLabel(a.level || null);
  const head = `Your client ${order.company_legal_name || 'Your client'} has paid order ${order.order_reference} in full. `;
  const when = `It is due on ${short(ymd(dueOn))}. We will pay it on ${short(ymd(runOn))} into your checked bank account`;
  // D-470 (owner 4 Dec 2026): "exchange rate" wording; India by bank transfer, abroad by SWIFT (D-469).
  const amount = `Your commission is ₹${money(a.amount_inr)} (${cur} ${money(a.amount_fc)}: ${level} of the invoice value of the goods, at an exchange rate of ${rateText(a.rate_inr)} per ${cur} — the exchange rate of the buyer's payment). `
    + 'This amount will not change, even if the exchange rate changes. ';
  if (isIndia(associate)) {
    return `${head}${amount}${when} by bank transfer, after deducting tax (TDS) as the law requires. `
      + 'Please upload your invoice for this commission under "My commission". We pay all bank charges.';
  }
  return `${head}${amount}${when} by SWIFT, after deducting any tax (TDS) the law requires; your bank turns it into your currency at its own exchange rate. `
    + `Please upload your invoice for this commission under "My commission". ${ABROAD_CHARGES_TEXT}`;
}

/** Called after a buyer payment is cleared or its rupees recorded: fixes the commission if the order is now fully paid. Never throws. */
async function afterPaymentChange(orderId, userId = null) {
  try {
    await autoFix(orderId, userId);
  } catch (e) {
    console.error(`[D-264] associate commission not fixed for order ${orderId}: ${e.message}`);
  }
}

/** Owner rule D-212: the commission cost line says what it is, and the rate it was fixed at. */
function costDescription(a, fixedOn) {
  return `${require('./incentiveService').associateCostDescription(a)}; fixed on ${short(ymd(fixedOn))} at ${rateText(a.rate_inr)} per ${a.currency}`;
}

/**
 * Fixes the associate's commission when the buyer has paid in full and the rupees of every
 * receipt are recorded. Resolves true when it fixed it now; false when there is nothing to fix.
 */
async function autoFix(orderId, userId = null) {
  orderId = Number(orderId);
  const order = await orderRepository().find(orderId);
  if (!order || ['cancelled', 'lost'].includes(order.status)) return false;
  const row = await incentiveRepository.forOrder(orderId);
  if (row && (row.associate_fixed_at || row.locked_at)) return false;
  const incentiveService = require('./incentiveService');
  const paidOn = await incentiveService.fullyPaidOn(orderId);
  if (paidOn === null) return false;
  const ac = associateCommission();
  const a = await ac.forOrder(orderId, order, row || { associate_mode: 'auto' });
  if (!a || a.state !== 'paid' || Number(a.amount_fc) <= 0 || a.rate_estimated) return false;
  const uid = await actingUserId(orderId, userId);
  const t = today();
  const set = await ac.settings();
  const dueOn = await ac.dueOn(paidOn, set);
  const runOn = await ac.associateRunOn(dueOn, set); // D-421
  const rate = round6(a.rate_inr);
  const done = await db.transaction(async (c) => {
    await c.execute('INSERT IGNORE INTO order_incentives (order_id, updated_by) VALUES (:id, :u)', { id: orderId, u: uid });
    // The order's row is claimed first, so two requests at the same moment fix it once (as the D-245 lock does).
    const claim = await c.queryOne('SELECT associate_fixed_at, locked_at FROM order_incentives WHERE order_id = :id FOR UPDATE', { id: orderId });
    const existing = await c.queryOne("SELECT COUNT(*) AS n FROM incentive_payouts WHERE order_id = :id AND payee_kind = 'associate' AND clawback_of_payout_id IS NULL", { id: orderId });
    if ((claim && (claim.associate_fixed_at || claim.locked_at)) || Number(existing.n) > 0) return false;
    const payoutId = await incentiveRepository.addPayout({
      order_id: orderId, payee_kind: 'associate', associate_id: a.id, role: 'associate',
      amount_inr: a.amount_inr, amount_fc: a.amount_fc, currency_code: a.currency, incentive_month: String(runOn).slice(0, 7),
      payout_run_on: runOn, locked_on: t,
    }, c);
    await c.execute('UPDATE incentive_payouts SET due_on = :d, fixed_rate = :r, fixed_on = :f WHERE id = :id', { d: dueOn, r: rate, f: t, id: payoutId });
    if (a.status === 'suspended') await incentiveRepository.holdPayout(payoutId, 'The associate is suspended.', c);
    const entryId = await incentiveRepository.addCostEntry(orderId, 'associate', costDescription(a, t), a.amount_inr, paidOn, uid, c);
    await incentiveRepository.saveOrder(orderId, {
      fully_paid_on: paidOn,
      associate_id: a.id,
      associate_order_number: a.counts ? a.counting_number : null,
      associate_rate_pct: a.rate,
      associate_amount_fc: a.amount_fc,
      associate_currency: a.currency,
      associate_amount_inr: a.amount_inr,
      associate_basis_fc: a.basis_fc,
      associate_basis_inr: a.basis_inr,
      associate_counts: a.counts ? 1 : 0,
      associate_due_on: dueOn,
      associate_cost_entry_id: entryId,
      associate_fixed_at: nowSql(),
      associate_fixed_rate: rate,
    }, uid, c);
    await incentiveRepository.addHistory(orderId, 'associate_fixed', null, `Associate commission fixed: ${a.currency} ${money(a.amount_fc)} = ₹${money(a.amount_inr)}`
      + ` at ${rateText(rate)} per ${a.currency}; due ${short(ymd(dueOn))}, payout run ${short(ymd(runOn))}`, 'Fixed automatically when the buyer paid in full (D-264).', uid, c);
    return true;
  });
  if (!done) return false;
  const associate = await associateRepository().find(Number(a.id));
  if (associate) {
    await associateService().notify(associate, a.status === 'suspended' ? 'payout_held' : 'commission_earned',
      (await fixedMessage(associate, order, a, dueOn, runOn)) + (a.status === 'suspended' ? ' It is on hold while your account is suspended.' : ''),
      Number(order.client_id), orderId);
  }
  return true;
}

/** Orders of an associate's client, not cancelled or lost, whose commission is neither fixed nor locked. */
async function candidateOrderIds() {
  const rows = await db.query(
    `SELECT o.id FROM orders o JOIN clients c ON c.id = o.client_id
       LEFT JOIN order_incentives oi ON oi.order_id = o.id
      WHERE c.associate_id IS NOT NULL AND oi.locked_at IS NULL AND oi.associate_fixed_at IS NULL
        AND o.status NOT IN ('cancelled','lost') AND o.is_sample_data = 0 ORDER BY o.id`
  );
  return rows.map((r) => Number(r.id));
}

/** Daily: fix what was missed, hold / release for buyer claims, work out again after a settlement, carry small abroad amounts. */
async function daily(t = null) {
  t = t || today();
  const out = { fixed: 0, held: 0, released: 0, recomputed: 0, carried: 0 };
  for (const orderId of await candidateOrderIds()) {
    try {
      if (await autoFix(orderId)) out.fixed++;
    } catch (e) {
      console.error(`[D-264] daily fix failed for order ${orderId}: ${e.message}`);
    }
  }
  const ac = associateCommission();
  const set = await ac.settings();
  const rows = await db.query("SELECT p.* FROM incentive_payouts p WHERE p.payee_kind = 'associate' AND p.status IN ('due','held') AND p.fixed_rate IS NOT NULL AND p.clawback_of_payout_id IS NULL ORDER BY p.id");
  for (let p of rows) {
    if (await recompute(p)) {
      out.recomputed++;
      p = (await incentiveRepository.findPayout(Number(p.id))) || p;
    }
    const claim = set.claim_hold && !!p.due_on && await ac.claimOpen(Number(p.order_id), ymd(p.due_on));
    const associate = await associateRepository().find(Number(p.associate_id));
    const order = await orderRepository().find(Number(p.order_id));
    if (p.status === 'due' && claim && Number(p.amount_inr) > 0) {
      if (await incentiveRepository.holdPayout(Number(p.id), CLAIM_HOLD_REASON)) {
        out.held++;
        if (associate && order) {
          await associateService().notify(associate, 'payout_held', `Your commission on order ${order.order_reference} is on hold. The buyer has an open claim (complaint) about this order. We will pay your commission once it is settled.`, Number(order.client_id), Number(order.id));
        }
      }
    } else if (p.status === 'held' && String(p.hold_reason || '') === CLAIM_HOLD_REASON && !claim) {
      if (await incentiveRepository.releasePayout(Number(p.id))) {
        out.released++;
        if (associate && order) {
          await associateService().notify(associate, 'commission_earned', `The buyer's claim on order ${order.order_reference} is settled. Your commission is no longer on hold. We will pay it on ${short(ymd(p.payout_run_on))}.`, Number(order.client_id), Number(order.id));
        }
      }
    }
  }
  out.carried = await carrySmallAbroad(t);
  return out;
}

function recomputedMessage(associate, order, cur, fc, inr, rate, unpaid) {
  if (unpaid) return `Order ${order.order_reference}: the buyer did not pay the order in full, so no commission is due on it.`;
  return `Order ${order.order_reference}: after an agreed discount or a settled buyer claim, your commission is now ${cur} ${money(fc)}`
    + (isIndia(associate) ? ` = ₹${money(inr)}, at the same fixed rate of ${rateText(rate)} per ${cur}` : '') + '.';
}

/** Writes a new commission amount on the unpaid payout, the order's fixed figures and its cost line. */
async function applyAmount(orderId, p, fc, inr, extra = {}) {
  await db.execute("UPDATE incentive_payouts SET amount_fc = :fc, amount_inr = :inr WHERE id = :id AND status <> 'paid'", { fc, inr, id: p.id });
  const row = await incentiveRepository.forOrder(orderId);
  await incentiveRepository.saveOrder(orderId, { associate_amount_fc: fc, associate_amount_inr: inr, ...extra }, await actingUserId(orderId));
  if (row && row.associate_cost_entry_id) {
    await db.execute('UPDATE order_cost_entries SET amount_inr = :a WHERE id = :id', { a: inr, id: row.associate_cost_entry_id });
  }
}

/**
 * After an agreed discount or a settled claim lowers the goods value, the commission is worked out
 * again at the SAME fixed rate (never a new rate). An MD correction is kept as it is.
 */
async function recompute(p) {
  const orderId = Number(p.order_id);
  const row = await incentiveRepository.forOrder(orderId);
  if (!row || !row.associate_fixed_at || (row.associate_override_fc !== null && row.associate_override_fc !== undefined) || p.status === 'paid') return false;
  const order = await orderRepository().find(orderId);
  const a = order ? await associateCommission().forOrder(orderId, order, row) : null;
  if (!a || Number(a.id) !== Number(p.associate_id)) return false;
  const fc = round2(a.amount_fc);
  const inr = round2(a.amount_inr);
  if (Math.abs(fc - Number(p.amount_fc)) < 0.005 && Math.abs(inr - Number(p.amount_inr)) < 0.005) return false;
  const rate = Number(row.associate_fixed_rate);
  await applyAmount(orderId, p, fc, inr, { associate_basis_fc: a.basis_fc, associate_basis_inr: round2(Number(a.basis_fc) * rate) });
  await incentiveRepository.addHistory(orderId, 'associate_recomputed', `${p.currency_code} ${money(p.amount_fc)} = ₹${money(p.amount_inr)}`,
    `${p.currency_code} ${money(fc)} = ₹${money(inr)} at the same fixed rate ${rateText(rate)}`,
    a.state === 'unpaid' ? 'The buyer did not pay in full.' : 'Agreed discount / settled buyer claim.', await actingUserId(orderId));
  if (a.state === 'unpaid' && p.status === 'due') await incentiveRepository.holdPayout(Number(p.id), UNPAID_HOLD_REASON);
  const associate = await associateRepository().find(Number(p.associate_id));
  if (associate && order) {
    await associateService().notify(associate, 'commission_earned', recomputedMessage(associate, order, String(p.currency_code), fc, inr, rate, a.state === 'unpaid'), Number(order.client_id), orderId);
  }
  return true;
}

/** The MD corrects a fixed commission before it is paid, with a reason (audited; the associate is told). Resolves an error or null. */
async function changeCommission(orderId, amountFc, reason, user) {
  orderId = Number(orderId);
  const why = String(reason || '').trim();
  if ([...why].length < 10 || [...why].length > 500) return 'Say why the commission is changed (10 to 500 characters).';
  const raw = String(amountFc ?? '').trim();
  if (raw === '' || !Number.isFinite(Number(raw)) || Number(raw) < 0 || Number(raw) > 100000000) return 'Enter the new commission in the order currency (0 or more).';
  const row = await incentiveRepository.forOrder(orderId);
  if (!row || !row.associate_fixed_at) return "This order's associate commission is not fixed yet — it is fixed when the buyer has paid in full.";
  const p = (await incentiveRepository.payoutsForOrder(orderId)).find((x) => x.payee_kind === 'associate' && (x.clawback_of_payout_id === null || x.clawback_of_payout_id === undefined));
  if (!p || p.status === 'paid') return 'This commission is already paid, so it can no longer be changed.';
  const rate = Number(row.associate_fixed_rate);
  const fc = round2(Number(raw));
  const inr = round2(fc * rate);
  const before = `${p.currency_code} ${money(p.amount_fc)} = ₹${money(p.amount_inr)}`;
  await applyAmount(orderId, p, fc, inr, { associate_override_fc: fc, associate_override_reason: why });
  await incentiveRepository.addHistory(orderId, 'associate_changed', before, `${p.currency_code} ${money(fc)} = ₹${money(inr)} at the same fixed rate ${rateText(rate)}`, why, Number(user.id));
  await require('../repositories/auditLogRepository').log(Number(user.id), 'ASSOCIATE_COMMISSION_CHANGED', 'incentive_payouts', Number(p.id), 'amount_fc',
    Number(p.amount_fc).toFixed(2), fc.toFixed(2), why);
  const associate = await associateRepository().find(Number(p.associate_id));
  const order = await orderRepository().find(orderId);
  if (associate && order) {
    await associateService().notify(associate, 'commission_earned', `NexaCrest has corrected your commission on order ${order.order_reference} to ${p.currency_code} ${money(fc)}`
      + (isIndia(associate) ? ` = ₹${money(inr)} (at the same fixed rate of ${rateText(rate)} per ${p.currency_code})` : '') + `. Reason: ${why}`, Number(order.client_id), orderId);
  }
  return null;
}

async function usdEquivalent(p) {
  if (String(p.currency_code || '').toUpperCase() === 'USD') return Number(p.amount_fc);
  const usd = await require('./fxRateService').rate(await require('../repositories/pricingRepository').settings());
  return usd > 0 ? Number(p.amount_inr) / usd : Number(p.amount_fc);
}

function carriedNote(min) {
  return `Carried to the next payout run: the amount due is below the USD ${Number(min).toLocaleString('en-US', { maximumFractionDigits: 0 })} minimum for a transfer abroad.`;
}

/**
 * On or after a payout run: an associate abroad whose amount due in that run is below the minimum
 * (default USD 100) is paid in the next run instead. Resolves the payouts carried.
 */
async function carrySmallAbroad(t = null) {
  t = t || today();
  const ac = associateCommission();
  const min = (await ac.settings()).abroad_min_usd;
  if (min <= 0) return 0;
  const rows = await db.query(
    `SELECT p.* FROM incentive_payouts p JOIN associates a ON a.id = p.associate_id
      WHERE p.payee_kind = 'associate' AND p.status = 'due' AND a.based_in = 'abroad' AND p.amount_inr > 0 AND p.payout_run_on IS NOT NULL AND p.payout_run_on <= :t
      ORDER BY p.associate_id, p.id`, { t }
  );
  const byAssociate = new Map();
  for (const p of rows) {
    const k = Number(p.associate_id);
    if (!byAssociate.has(k)) byAssociate.set(k, []);
    byAssociate.get(k).push(p);
  }
  let carried = 0;
  const next = await ac.payoutRunOn(ac.addDays(t, 1));
  for (const list of byAssociate.values()) {
    let total = 0;
    for (const p of list) total += await usdEquivalent(p);
    if (total + 0.005 >= min) continue;
    for (const p of list) {
      await db.execute("UPDATE incentive_payouts SET payout_run_on = :r, incentive_month = :m, note = :n WHERE id = :id AND status = 'due'",
        { r: next, m: String(next).slice(0, 7), n: carriedNote(min), id: p.id });
      carried++;
    }
  }
  return carried;
}

/**
 * What paying an associate really cost against the fixed rupees: abroad, the rupees the bank
 * debited (+ TDS kept) + our and the intermediary bank's charges − the fixed commission;
 * in India, the bank charges. A company cost of the month — never on the order.
 */
function payoutDifference(payout, bankDebitedInr, bankChargesInr, india) {
  const charges = Number(bankChargesInr || 0);
  if (india || bankDebitedInr === null || bankDebitedInr === undefined) return round2(charges);
  return round2(Number(bankDebitedInr) + Number(payout.tds_inr || 0) + charges - Number(payout.amount_inr));
}

async function recordPaymentCosts(payoutId, bankDebitedInr, bankChargesInr) {
  const p = await incentiveRepository.findPayout(Number(payoutId));
  if (!p || p.payee_kind !== 'associate') return;
  // D-469: everyone is paid the fixed rupees, so the only cost is the transfer charges (no exchange difference).
  const diff = payoutDifference(p, null, bankChargesInr, true);
  await db.execute('UPDATE incentive_payouts SET bank_debited_inr = NULL, bank_charges_inr = :c, payout_difference_inr = :x WHERE id = :id',
    { c: bankChargesInr === undefined ? null : bankChargesInr, x: diff, id: payoutId });
  await chargesToOrders(payoutId);
}

const TRANSFER_CHARGES_PREFIX = 'Associate commission — transfer charges';

/**
 * D-470 (owner 4 Dec 2026, confirmed twice): the bank charges of a commission payment are a cost of the order(s) it
 * pays — one "bank charges" line per order (so the order's profit and its CAFIN include them). One bank transfer can pay
 * several orders (same associate, date and reference): the transfer's charges are split by each order's commission, the
 * last order taking the rounding. Category bank_charges is never sent to Zoho as an expense — Zoho Books keeps the one
 * payout-cost journal, so the money is booked once. Worked out again whenever a line of the transfer is recorded.
 */
async function chargesToOrders(payoutId) {
  const p = await incentiveRepository.findPayout(Number(payoutId));
  if (!p || p.payee_kind !== 'associate' || p.status !== 'paid' || (p.bank_debited_inr !== null && p.bank_debited_inr !== undefined)) return;
  const group = await db.query(`SELECT * FROM incentive_payouts WHERE payee_kind = 'associate' AND associate_id = :a AND status = 'paid' AND paid_on <=> :d
                                 AND paid_reference <=> :r AND clawback_of_payout_id IS NULL AND amount_inr > 0 AND bank_debited_inr IS NULL ORDER BY id`,
  { a: p.associate_id, d: p.paid_on, r: p.paid_reference === undefined ? null : p.paid_reference });
  if (!group.length) return;
  const associate = await associateRepository().find(Number(p.associate_id));
  const description = `${TRANSFER_CHARGES_PREFIX} (${isIndia(associate) ? 'UTR ' : 'SWIFT ref '}${p.paid_reference || '—'}) — ${(associate && associate.name) || 'associate'}`;
  const orderIds = [...new Set(group.map((g) => Number(g.order_id)))];
  await db.execute(`DELETE FROM order_cost_entries WHERE category = 'bank_charges' AND incentive_kind IS NULL AND description = :d AND order_id IN (${orderIds.join(',')})`, { d: description });
  const total = round2(group.reduce((t, g) => t + Number(g.bank_charges_inr || 0), 0));
  const basis = group.reduce((t, g) => t + Number(g.amount_inr), 0);
  if (total <= 0 || basis <= 0) return;
  const by = p.paid_by ?? (associate && associate.created_by) ?? null; // who recorded the payment
  if (by === null || by === undefined) return;
  let left = total;
  for (const [i, g] of group.entries()) {
    const share = i === group.length - 1 ? round2(left) : round2((total * Number(g.amount_inr)) / basis);
    left -= share;
    if (share <= 0) continue;
    await db.execute(`INSERT INTO order_cost_entries (order_id, category, description, amount_inr, incurred_at, recorded_by, paid_from, bank_reference)
                      VALUES (:o, 'bank_charges', :d, :a, :i, :u, 'company_account', :r)`,
    { o: g.order_id, d: description, a: share, i: g.paid_on, u: Number(by), r: p.paid_reference === undefined ? null : p.paid_reference });
  }
}

/**
 * Owner rule D-212: the payout-cost line, e.g. "Associate commission payout — NC-EXP-0142 — Demo Associate —
 * USD 1,250.00 sent, SWIFT ref FT2612050001; exchange difference ₹812.50 and transfer charges ₹1,850.00".
 */
async function payoutCostDescription(p, order = null, associate = null, orderLabel = null) {
  order = order || await orderRepository().find(Number(p.order_id));
  associate = associate || await associateRepository().find(Number(p.associate_id));
  const s = `Associate commission payout — ${orderLabel || (order && order.order_reference) || p.order_id} — ${(associate && associate.name) || 'associate'} — `;
  const charges = Number(p.bank_charges_inr || 0);
  // D-469: abroad also paid in rupees (SWIFT); older abroad payouts (rupees debited recorded) keep their wording.
  if (isIndia(associate) || p.bank_debited_inr === null || p.bank_debited_inr === undefined) return `${s}₹${money(p.paid_inr)} paid, ${isIndia(associate) ? 'UTR' : 'SWIFT ref'} ${p.paid_reference || '—'}; transfer charges ₹${money(charges)}`;
  const exchange = round2(Number(p.payout_difference_inr || 0) - charges);
  return `${s}${p.currency_code} ${money(p.amount_fc)} sent, SWIFT ref ${p.paid_reference || '—'}; exchange difference ₹${money(exchange)} and transfer charges ₹${money(charges)}`;
}

/** Paid associate payouts of a payout month with a payout cost, each with its description. */
async function payoutCostsForMonth(month) {
  const rows = await db.query("SELECT p.* FROM incentive_payouts p WHERE p.payee_kind = 'associate' AND p.status = 'paid' AND p.payout_difference_inr IS NOT NULL AND p.incentive_month = :m ORDER BY p.id", { m: month });
  const out = [];
  for (const p of rows) out.push({ ...p, description: await payoutCostDescription(p) });
  return out;
}

module.exports = {
  CLAIM_HOLD_REASON, UNPAID_HOLD_REASON, isIndia, payCurrency, rateText, fixedRupeeLine, howFixedBox, fixedMessage, afterPaymentChange, autoFix, costDescription,
  candidateOrderIds, daily, recompute, recomputedMessage, changeCommission, carrySmallAbroad, carriedNote, payoutDifference, recordPaymentCosts,
  payoutCostDescription, payoutCostsForMonth, usdEquivalent, ABROAD_CHARGES_TEXT, TRANSFER_CHARGES_PREFIX, chargesToOrders,
};
