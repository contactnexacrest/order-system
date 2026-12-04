'use strict';

const db = require('../config/db');

/**
 * Port of PartPaymentService.php. Gap list G-5 (owner, 1 Nov 2026): part
 * payments and short payments from the buyer. Every remittance of the
 * advance, the freight Debit Note, the balance and each payment milestone is
 * its own receipt. The leg's existing columns keep the total received, the
 * latest date, the amount-weighted rate and the receipts' bank references —
 * so documents, CAFIN, Zoho and reports read what they always read. A leg
 * cannot be cleared while money is still owed, unless a manager with
 * "Approve short payment" gives a written reason; the shortfall is then
 * recorded.
 */

const LEGS = ['advance', 'freight', 'balance'];
const TOLERANCE = 0.01;
/** D-310: added to the refusal once the short payment waits in Approvals. */
const SENT_TO_APPROVALS = ' It now waits in Approvals for them.';
const { round2, round4, format2 } = require('../helpers/money'); // QA batch 4, MON-3: PHP-compatible rounding

function label(leg, milestone = null) {
  return { advance: 'Advance', freight: 'Freight', balance: 'Balance' }[leg] || `Milestone ${Number((milestone && milestone.seq) || 0)}`;
}

function money(currency, amount) {
  return `${currency} ${format2(amount)}`.trim();
}

/** Oldest first, with who recorded it. `c` is an optional transaction connection. */
async function receipts(orderId, leg, milestoneId = null, c = db) {
  return c.query(
    `SELECT r.*, DATE_FORMAT(r.received_on, '%Y-%m-%d') AS received_on, u.name AS recorded_by_name
       FROM order_payment_receipts r LEFT JOIN users u ON u.id = r.recorded_by
      WHERE r.order_id = :o AND r.leg = :l AND r.milestone_id <=> :m ORDER BY r.received_on, r.id`,
    { o: orderId, l: leg, m: milestoneId }
  );
}

/** The remittance held on the leg's own columns when it has no receipt rows (sample data, before receipts were kept). */
async function legacyReceipt(orderId, leg, milestoneId, c = db) {
  if (leg === 'milestone') {
    const m = milestoneId !== null ? await c.queryOne("SELECT received_amount, DATE_FORMAT(received_on, '%Y-%m-%d') AS received_on, exchange_rate, bank_reference FROM order_payment_milestones WHERE id = :id", { id: milestoneId }) : null;
    return m && m.received_amount !== null && m.received_on !== null
      ? { amount: m.received_amount, received_on: m.received_on, exchange_rate: m.exchange_rate, bank_reference: m.bank_reference } : null;
  }
  const ops = await c.queryOne(`SELECT ${leg}_amount AS amount, DATE_FORMAT(${leg}_remittance_received_at, '%Y-%m-%d') AS received_on, ${leg}_exchange_rate AS exchange_rate, ${leg}_bank_reference AS bank_reference FROM order_payment_status WHERE order_id = :o`, { o: orderId });
  return ops && ops.amount !== null && ops.received_on !== null ? ops : null;
}

/**
 * HNT-003 (QA 13 Nov 2026): one payment recording per order at a time — see
 * PHP PartPaymentService::claimOrderPayments(). A MySQL named lock held on its
 * own pool connection (a named lock belongs to one connection) from before the
 * amounts are read until the save is done.
 *
 * @returns {Promise<{release: function(): Promise<void>}|null>} null when it could not be taken in time
 */
async function claimOrderPayments(orderId, waitSeconds = 15) {
  const conn = await db.pool.getConnection();
  const name = "CONCAT('nx_pay_', DATABASE(), '_', ?)";
  try {
    const [[row]] = await conn.query(`SELECT GET_LOCK(${name}, ?) AS got`, [Number(orderId), Number(waitSeconds)]);
    if (Number(row.got) !== 1) {
      conn.release();
      return null;
    }
  } catch (err) {
    conn.release();
    throw err;
  }
  return {
    async release() {
      try {
        await conn.query(`SELECT RELEASE_LOCK(${name})`, [Number(orderId)]);
      } finally {
        conn.release();
      }
    },
  };
}

/** HNT-003: what the recording actions say when the order's payment lock could not be taken. */
const BUSY_MESSAGE = 'Another payment is being recorded on this order right now — wait a moment, refresh the page and check what is still due.';

/**
 * HNT-003: wraps an Express handler for a /orders/:id/payment/... recording action so it runs
 * while the order's payment lock is held.
 */
function withOrderPaymentLock(handler) {
  return async function lockedPaymentHandler(req, res) {
    const orderId = parseInt(req.params.id, 10);
    const lock = await claimOrderPayments(orderId);
    if (!lock) {
      require('../helpers/flash').set(req, 'error', BUSY_MESSAGE);
      res.redirect(`/orders/${orderId}`);
      return;
    }
    try {
      await handler(req, res);
    } finally {
      await lock.release();
    }
  };
}

async function receivedTotal(orderId, leg, milestoneId = null) {
  // Owner 2 Nov 2026 ("18 yes"): bank charges the banks deducted count as paid by the buyer.
  const row = await db.queryOne('SELECT COUNT(*) AS n, COALESCE(SUM(amount + COALESCE(bank_charges, 0)), 0) AS t FROM order_payment_receipts WHERE order_id = :o AND leg = :l AND milestone_id <=> :m', { o: orderId, l: leg, m: milestoneId });
  if (!row || Number(row.n) === 0) {
    // A remittance written to the leg itself counts as its one receipt.
    const legacy = await legacyReceipt(orderId, leg, milestoneId);
    return legacy ? round2(legacy.amount) : 0;
  }
  return round2(row.t);
}

/**
 * QA batch 2 (ORD-03/04): everything the buyer has paid on the order so far, in the order's currency —
 * the advance, freight and balance legs plus every payment milestone (bank charges deducted count as paid).
 */
async function orderReceivedTotal(orderId) {
  const paymentMilestoneRepository = require('../repositories/paymentMilestoneRepository');
  let total = 0;
  for (const leg of LEGS) total += await receivedTotal(orderId, leg);
  for (const m of await paymentMilestoneRepository.forOrder(orderId)) total += await receivedTotal(orderId, 'milestone', Number(m.id));
  return round2(total);
}

/** What the buyer owes on the leg; null when not known yet. */
async function expected(orderId, leg, milestone = null) {
  const orderRepository = require('../repositories/orderRepository');
  const orderProductRepository = require('../repositories/orderProductRepository');
  const orderPaymentStatusRepository = require('../repositories/orderPaymentStatusRepository');
  const paymentMilestoneRepository = require('../repositories/paymentMilestoneRepository');
  const paymentActionService = require('./paymentActionService');
  const order = await orderRepository.find(orderId);
  if (!order) {
    return null;
  }
  const fob = parseFloat(await orderProductRepository.totalFobValue(orderId)) || 0;
  if (leg === 'advance') {
    return round2(fob * (parseFloat(order.advance_pct) || 0) / 100);
  }
  if (leg === 'freight') {
    return paymentActionService.amountDue(order, 'freight');
  }
  if (leg === 'balance') {
    return orderPaymentStatusRepository.balanceDue(fob, order.advance_pct, await orderPaymentStatusRepository.find(orderId), await paymentMilestoneRepository.balanceDeduction(orderId, fob, true)); // QA batch 4, ORD-09
  }
  return milestone ? round2(fob * parseFloat(milestone.pct) / 100) : null;
}

async function summary(orderId, leg, milestone = null) {
  const milestoneId = milestone ? Number(milestone.id) : null;
  const exp = await expected(orderId, leg, milestone);
  const received = await receivedTotal(orderId, leg, milestoneId);
  const shortfall = await db.queryOne(
    `SELECT s.*, DATE_FORMAT(s.approved_at, '%Y-%m-%d') AS approved_on, u.name AS approved_by_name FROM order_payment_shortfalls s LEFT JOIN users u ON u.id = s.approved_by
      WHERE s.order_id = :o AND s.leg = :l AND s.milestone_id <=> :m ORDER BY s.id DESC LIMIT 1`,
    { o: orderId, l: leg, m: milestoneId }
  );
  return {
    expected: exp,
    received,
    owed: exp !== null && exp !== undefined ? round2(exp - received) : null,
    receipts: await (async () => {
      const rows = await receipts(orderId, leg, milestoneId);
      if (rows.length) {
        return rows;
      }
      const legacy = await legacyReceipt(orderId, leg, milestoneId);
      return legacy ? [legacy] : [];
    })(),
    shortfall: shortfall || null,
  };
}

/** The receipts' bank references, each once, joined ", " (cut to the column's 100 characters). */
function joinReferences(rows) {
  const refs = [];
  for (const r of rows) {
    const ref = String(r.bank_reference || '').trim();
    if (ref !== '' && !refs.includes(ref)) {
      refs.push(ref);
    }
  }
  const joined = refs.join(', ');
  return [...joined].length > 100 ? `${[...joined].slice(0, 99).join('')}…` : joined;
}

/**
 * Adds a receipt to the advance, freight or balance and puts the leg's totals
 * back on order_payment_status, in one transaction. Returns false (nothing
 * recorded) for a second click with the same amount, day and rate.
 */
async function addLegReceipt(orderId, leg, amount, receivedOn, rate, bankReference, userId, differenceReason = null, bankCharges = 0, inr = null) {
  if (!LEGS.includes(leg)) {
    throw new Error(`Unknown payment leg ${leg}`);
  }
  const remittanceInr = require('./remittanceInr');
  const newInr = inr && inr.inr !== null && inr.inr !== undefined ? Number(inr.inr) : null;
  const result = await db.transaction(async (c) => {
    const locked = await c.queryOne(`SELECT order_id, ${leg}_inr_actual AS inr_actual FROM order_payment_status WHERE order_id = :o FOR UPDATE`, { o: orderId });
    const dup = await c.queryOne(
      `SELECT 1 AS x FROM order_payment_receipts WHERE order_id = :o AND leg = :l AND milestone_id IS NULL
          AND ABS(amount - :a) < 0.005 AND received_on = :d AND ${duplicateRateClause(newInr)} LIMIT 1`,
      { o: orderId, l: leg, a: round2(amount), d: String(receivedOn).slice(0, 10), r: newInr !== null ? round2(newInr) : round4(rate) }
    );
    if (dup) {
      return false;
    }
    const previousInr = locked && locked.inr_actual !== null && locked.inr_actual !== undefined ? Number(locked.inr_actual) : null;
    const existing = await c.queryOne('SELECT COUNT(*) AS n FROM order_payment_receipts WHERE order_id = :o AND leg = :l AND milestone_id IS NULL', { o: orderId, l: leg });
    const legacy = Number(existing.n) === 0 ? await legacyReceipt(orderId, leg, null, c) : null;
    if (legacy) {
      // The remittance already on the leg becomes its first receipt, so the new one adds to it.
      await c.execute('INSERT INTO order_payment_receipts (order_id, leg, amount, received_on, exchange_rate, bank_reference, staff_note) VALUES (:o, :l, :a, :d, :r, :b, :n)',
        { o: orderId, l: leg, a: legacy.amount, d: legacy.received_on, r: legacy.exchange_rate, b: legacy.bank_reference, n: 'Recorded before part payments were kept separately' });
    }
    const charges = Number(bankCharges) > 0 ? round2(bankCharges) : null;
    const inserted = await c.execute(
      `INSERT INTO order_payment_receipts (order_id, leg, amount, received_on, exchange_rate, bank_reference, difference_reason, bank_charges, bank_charges_inr,
         inr_credited, bank_rate, rate_gap_inr, rate_gap_choice, rate_gap_reason, recorded_by)
       VALUES (:o, :l, :a, :d, :r, :b, :dr, :bc, :bci, :ic, :br, :gi, :gc, :gr, :u)`,
      { o: orderId, l: leg, a: round2(amount), d: String(receivedOn).slice(0, 10), r: round4(rate), b: String(bankReference || '').trim(),
        dr: differenceReason || null, bc: charges, bci: charges !== null ? round2(charges * rate) : null, ...remittanceInr.inrParams(inr), u: userId }
    );
    const rows = await receipts(orderId, leg, null, c);
    // The leg holds what the buyer paid: received plus any bank charges the banks deducted (owner, 2 Nov 2026).
    const credited = (r) => Number(r.amount) + Number(r.bank_charges || 0);
    const total = round2(rows.reduce((t, r) => t + credited(r), 0));
    const latest = rows.map((r) => String(r.received_on)).sort().pop();
    const weighted = rows.reduce((t, r) => t + credited(r) * Number(r.exchange_rate !== null ? r.exchange_rate : rate), 0);
    const avgRate = total > 0 ? round4(weighted / total) : round4(rate);
    await c.execute(`UPDATE order_payment_status SET ${leg}_amount = :amount, ${leg}_remittance_received_at = :received_at, ${leg}_bank_reference = :ref WHERE order_id = :o`,
      { amount: total, received_at: latest, ref: joinReferences(rows), o: orderId });
    await c.execute(`UPDATE order_payment_status SET ${leg}_exchange_rate = :rate, ${leg}_exchange_rate_set_at = NOW(), ${leg}_exchange_rate_set_by = :u WHERE order_id = :o`,
      { rate: avgRate, u: userId, o: orderId });
    // D-244: the leg's INR actual comes from the rupees the bank credited — the sum of the receipts' INR
    // when every receipt has it (or the INR actual already on the leg plus this receipt's), else not known yet.
    const legInr = previousInr !== null && newInr !== null ? round2(previousInr + newInr) : remittanceInr.legInrActual(rows);
    if (legInr !== null) {
      await c.execute(`UPDATE order_payment_status SET ${leg}_inr_actual = :amount, ${leg}_inr_actual_recorded_at = NOW(), ${leg}_inr_actual_recorded_by = :u WHERE order_id = :o`,
        { amount: legInr, u: userId, o: orderId });
    } else if (previousInr !== null) {
      await c.execute(`UPDATE order_payment_status SET ${leg}_inr_actual = NULL, ${leg}_inr_actual_recorded_at = NULL, ${leg}_inr_actual_recorded_by = NULL WHERE order_id = :o`, { o: orderId });
    }
    return { id: Number(inserted.insertId), previousInr, legInr };
  });
  if (!result) {
    return false;
  }
  const auditLogRepository = require('../repositories/auditLogRepository');
  if (result.legInr !== null) {
    await auditLogRepository.log(userId, 'CA_INR_ACTUAL_RECORDED', 'order_payment_status', orderId, `${leg}_inr_actual`, result.previousInr !== null ? String(result.previousInr) : null, String(result.legInr), 'From the INR credited on the receipts (D-244)');
  } else if (result.previousInr !== null) {
    await auditLogRepository.log(userId, 'CA_INR_ACTUAL_DELETED', 'order_payment_status', orderId, `${leg}_inr_actual`, String(result.previousInr), null, 'A receipt without the INR credited was added — enter the INR actual again once known (D-244)');
  }
  await remittanceInr.afterReceipt(orderId, leg, null, result.id, inr, amount, receivedOn, bankReference, userId);
  return result.id || true;
}

/** D-244: a receipt recorded with the INR credited is the same receipt when the INR is the same (its rate is worked out from it). */
function duplicateRateClause(inrCredited) {
  return inrCredited !== null && inrCredited !== undefined
    ? 'ABS(COALESCE(inr_credited, -1) - :r) < 0.005'
    : 'inr_credited IS NULL AND ABS(COALESCE(exchange_rate, 0) - :r) < 0.00005';
}

/** A second click of the same form: this exact receipt is already there (checked before the reason is). */
async function receiptExists(orderId, leg, amount, receivedOn, rate, inrCredited = null, bankReference = null) {
  // QA batch 4, MON-8: two genuine remittances of the same amount on the same day differ by their bank reference.
  const byRef = bankReference !== null && bankReference !== undefined;
  const row = await db.queryOne(
    `SELECT 1 AS x FROM order_payment_receipts WHERE order_id = :o AND leg = :l AND milestone_id IS NULL
        AND ABS(amount - :a) < 0.005 AND received_on = :d AND ${duplicateRateClause(inrCredited)}${byRef ? " AND TRIM(COALESCE(bank_reference, '')) = :br" : ''} LIMIT 1`,
    { o: orderId, l: leg, a: round2(amount), d: String(receivedOn).slice(0, 10), r: inrCredited !== null && inrCredited !== undefined ? round2(inrCredited) : round4(rate), ...(byRef ? { br: String(bankReference).trim() } : {}) }
  );
  return !!row;
}

/** Adds a milestone receipt to the history (the milestone row itself holds its one remittance). */
async function addMilestoneReceipt(milestone, amount, receivedOn, rate, bankReference, note, userId, differenceReason = null, bankCharges = 0, inr = null) {
  const remittanceInr = require('./remittanceInr');
  const charges = Number(bankCharges) > 0 ? round2(bankCharges) : null;
  const result = await db.execute(
    `INSERT INTO order_payment_receipts (order_id, leg, milestone_id, amount, received_on, exchange_rate, bank_reference, staff_note, difference_reason, bank_charges, bank_charges_inr,
       inr_credited, bank_rate, rate_gap_inr, rate_gap_choice, rate_gap_reason, recorded_by)
     VALUES (:o, 'milestone', :m, :a, :d, :r, :b, :n, :dr, :bc, :bci, :ic, :br, :gi, :gc, :gr, :u)`,
    { o: milestone.order_id, m: milestone.id, a: round2(amount), d: String(receivedOn).slice(0, 10), r: round4(rate), b: String(bankReference || '').trim(), n: note && String(note).trim() !== '' ? String(note).trim() : null,
      dr: differenceReason || null, bc: charges, bci: charges !== null ? round2(charges * rate) : null, ...remittanceInr.inrParams(inr), u: userId }
  );
  const receiptId = Number(result.insertId);
  await remittanceInr.afterReceipt(Number(milestone.order_id), 'milestone', milestone, receiptId, inr, amount, receivedOn, bankReference, userId);
  return receiptId;
}

/**
 * Before a leg is marked cleared. Returns { error } to refuse, or { short } —
 * the shortfall to record once cleared (null when nothing is owed).
 */
/**
 * D-076 / D-497 (owner 4 Dec 2026, "A, MD/ED can be the second person"): buyer payments are Finance only, so one Finance
 * person records a remittance and ANOTHER person clears it — a second Accounts / Finance person, or the MD or ED.
 */
const SAME_PERSON = 'You recorded this payment yourself — another person must clear it: a second Accounts / Finance person, or the MD or ED (D-076).';

async function clearCheck(orderId, leg, milestone, canApprove, reason, userId = null, kind = '') {
  const s = await summary(orderId, leg, milestone);
  if (s.owed === null || s.owed <= TOLERANCE) {
    // D-497: paid in full — the one who recorded it does not also clear it (Admin › Self-approval rules, D-221).
    // A short payment keeps its own rule below (short_payment, through Approvals).
    if (userId !== null && userId !== undefined && await recordedBy(orderId, leg, milestone ? milestone.id : null, userId)
      && !(await require('./makerCheckerGuard').selfApprovalAllowed('payment_clear', userId))) return { error: SAME_PERSON };
    return { short: null };
  }
  const order = await require('../repositories/orderRepository').find(orderId);
  const currency = String((order && order.currency_code) || '');
  const lbl = label(leg, milestone);
  if (!canApprove) {
    // D-310: the request now waits in the Approvals page of every manager who may clear it short.
    if (userId !== null && userId !== undefined) {
      await require('./approvalsInbox').recordShortPaymentRequest(orderId, leg, milestone, Number(userId), Number(s.owed), currency);
    }
    return { error: `${lbl} received so far: ${money(currency, s.received)} of ${money(currency, s.expected)} due — ${money(currency, s.owed)} is still owed. Record the rest when it arrives, or ask a manager with "Approve short payment" to clear it with a written reason.${SENT_TO_APPROVALS}` };
  }
  // QA Round 8, R8-N09: a manager who recorded this payment's receipts clears it short only if their role is ticked.
  if (userId !== null && userId !== undefined
    && await recordedBy(orderId, leg, milestone ? milestone.id : null, userId)
    && !(await require('./makerCheckerGuard').selfApprovalAllowed('short_payment', userId))) {
    await require('./approvalsInbox').recordShortPaymentRequest(orderId, leg, milestone, Number(userId), Number(s.owed), currency);
    return { error: `You recorded this payment's receipts, so a different manager with "Approve short payment" must clear it short.${SENT_TO_APPROVALS}` };
  }
  const why = String(reason || '').trim();
  if ([...why].length < 10 || [...why].length > 500) {
    return { error: `${money(currency, s.owed)} of the ${lbl.toLowerCase()} is still owed. To clear it short, give the reason (10 to 500 characters) — it is recorded and shown on the order.` };
  }
  // Owner decision D-245 P3: say what the shortfall is — an agreed discount or a settled claim
  // lowers the associate's commission basis; an unpaid amount means no commission on the order.
  const { SETTLEMENT_KINDS } = require('./associateCommission');
  if (leg !== 'advance' && !Object.prototype.hasOwnProperty.call(SETTLEMENT_KINDS, String(kind || ''))) {
    return { error: `Say what the ${money(currency, s.owed)} short is: an agreed discount, a settled buyer claim, or not paid by the buyer.` };
  }
  return { short: { expected: Number(s.expected), received: s.received, owed: s.owed, reason: why, currency, label: lbl, kind: leg !== 'advance' ? String(kind) : null } };
}

/** Records the approved shortfall after the leg is cleared; returns the sentence for the flash message. */
async function recordShortfall(orderId, leg, milestone, short, user) {
  const treatment = leg === 'advance' ? 'carried_to_balance' : 'written_off';
  await db.execute(
    `INSERT INTO order_payment_shortfalls (order_id, leg, milestone_id, expected_amount, received_amount, shortfall_amount, treatment, reason, approved_by, settlement_kind)
     VALUES (:o, :l, :m, :e, :r, :s, :t, :reason, :u, :k)`,
    { o: orderId, l: leg, m: milestone ? milestone.id : null, e: short.expected, r: short.received, s: short.owed, t: treatment, reason: short.reason, u: user.id,
      k: treatment === 'written_off' ? (short.kind || null) : null }
  );
  await require('../repositories/auditLogRepository').log(user.id, 'PAYMENT_SHORTFALL_APPROVED', 'orders', orderId, leg + (milestone ? `:${milestone.seq}` : ''), String(short.expected), String(short.received), short.reason);
  if (await recordedBy(orderId, leg, milestone ? milestone.id : null, user.id)) {
    await require('../repositories/auditLogRepository').log(user.id, 'SHORT_PAYMENT_SELF_APPROVED', 'orders', orderId, leg + (milestone ? `:${milestone.seq}` : ''), null, null, 'Cleared short a payment whose receipts they recorded themselves (Admin → Self-approval rules).');
  }
  return `Short by ${money(short.currency, short.owed)}: approved by ${user.name} — ${treatment === 'carried_to_balance' ? 'carried into the balance.' : `written off${short.kind ? ` (${require('./associateCommission').SETTLEMENT_KINDS[short.kind].split('—')[0].trim().toLowerCase()})` : ''}.`}`;
}

/** Whether this person recorded any receipt of the leg (QA Round 8, R8-N09). */
async function recordedBy(orderId, leg, milestoneId, userId) {
  const rows = await db.query('SELECT 1 AS x FROM order_payment_receipts WHERE order_id = :o AND leg = :l AND milestone_id <=> :m AND recorded_by = :u LIMIT 1', { o: orderId, l: leg, m: milestoneId === undefined ? null : milestoneId, u: userId });
  return rows.length > 0;
}

function clearedMessage(leg, milestone = null) {
  return `The ${label(leg, milestone).toLowerCase()} is already cleared — no more receipts can be added to it.`;
}

/** Everything the order page shows for the legs (the view cannot query): keyed 'advance' | 'freight' | 'balance' | 'milestone:<id>'. */
async function pageData(orderId, milestones) {
  const out = {};
  for (const leg of LEGS) {
    out[leg] = await summary(orderId, leg);
  }
  for (const m of milestones || []) {
    out[`milestone:${m.id}`] = await summary(orderId, 'milestone', m);
  }
  return out;
}

module.exports = {
  receiptExists,
  claimOrderPayments, withOrderPaymentLock, BUSY_MESSAGE,
  LEGS, TOLERANCE, SENT_TO_APPROVALS, label, money, receipts, receivedTotal, orderReceivedTotal, expected, summary, joinReferences, addLegReceipt, addMilestoneReceipt,
  clearCheck, recordShortfall, recordedBy, SAME_PERSON, clearedMessage, pageData,
};
