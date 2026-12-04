'use strict';

/**
 * Owner decision D-245 (4 Nov 2026), phase P3: an associate's commission.
 *
 * - Basis: the final invoiced FOB of the goods, line by line (goods lines only —
 *   no freight, insurance, services or charges). A line the MD approved below
 *   the floor earns nothing and does not count toward the ladder.
 * - Rate: the commission level fixed on the order when its Proforma Invoice was
 *   issued (fixed level, or the ladder step for the associate's counting orders).
 * - Converted to rupees at the rate the buyer's money actually realised (INR
 *   credited ÷ foreign amount, D-244); rupees the bank kept are added back, so
 *   bank charges never lower it.
 * - Only an agreed discount or a settled claim lowers it (an approved shortfall
 *   marked so); an unpaid shortfall means the order was not paid in full and
 *   earns nothing (no pro rata).
 * - Due N days after full payment, held while a buyer claim opened on or before
 *   the due date is open, paid in the payout run (monthly day N or weekly).
 * - GST on top for a GST-registered associate once their tax invoice is on file.
 *
 * PHP twin: src/Services/AssociateCommission.php.
 */
const db = require('../config/db');
const { short } = require('../helpers/dates');
const incentiveRepository = require('../repositories/incentiveRepository');
const pricingRepository = require('../repositories/pricingRepository');
const rules = () => require('./associateRules'); // D-410 (lazy: associateRules requires this module)

const SETTLEMENT_KINDS = {
  agreed_discount: 'Agreed discount — lowers the associate commission basis',
  claim_settled: 'Settled buyer claim — lowers the associate commission basis',
  unpaid: 'Not paid by the buyer — no associate commission on this order',
};
const WEEKDAYS = { 1: 'Monday', 2: 'Tuesday', 3: 'Wednesday', 4: 'Thursday', 5: 'Friday', 6: 'Saturday', 7: 'Sunday' };

/** PHP round(x, 2) — the shared money helper (fresh-eyes review M3). */
const { round2 } = require('../helpers/money');
const money = (v) => Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const ymd = (v) => (v instanceof Date ? v.toISOString().slice(0, 10) : String(v || '').slice(0, 10));

function addDays(date, days) {
  const d = new Date(`${ymd(date)}T00:00:00Z`);
  d.setUTCDate(d.getUTCDate() + days);
  return d.toISOString().slice(0, 10);
}

async function settings() {
  const s = await incentiveRepository.settings();
  const run = (s.associate_payout_run || 'monthly') === 'weekly' ? 'weekly' : 'monthly';
  // D-292 (owner 11 Nov 2026): monthly on day 1–28 or 'last' (the last day of the month), weekly 1–7 (Monday–Sunday);
  // a run day on a Sunday or a Holiday Calendar day moves to the working day before (default) or after.
  const rawDay = String(s.associate_payout_day ?? 'last');
  const lastDay = run === 'monthly' && rawDay === 'last';
  let day = parseInt(rawDay, 10);
  if (!(day > 0)) day = 5;
  const months = parseInt(s.associate_protection_months ?? '6', 10);
  return {
    due_days: Math.max(0, parseInt(s.associate_commission_due_days ?? '30', 10) || 0),
    // Owner decision D-421 (25 Nov 2026): monthly run cut-off day (1–28; 0 = none). Ready on or before it → this
    // month's run; after it → next month's run.
    cutoff_day: Math.max(0, Math.min(28, parseInt(s.associate_payout_cutoff_day ?? '0', 10) || 0)),
    claim_hold: (s.associate_claim_hold ?? '1') === '1',
    run,
    last_day: lastDay,
    holiday_rule: (s.associate_payout_holiday_rule || 'before') === 'after' ? 'after' : 'before',
    day: run === 'weekly' ? Math.max(1, Math.min(7, day)) : (lastDay ? 0 : Math.max(1, Math.min(28, day))),
    threshold_inr: Number(s.associate_counting_threshold_inr ?? 1300000),
    gst_pct: Number(s.associate_gst_pct ?? 18),
    zoho_gst_tax_id: String(s.zoho_gst_commission_tax_id ?? '').trim(),
    // D-264: the Zoho Books account the associate payout costs go to (empty = they are not sent).
    zoho_payout_costs_account_id: String(s.zoho_payout_costs_account_id ?? '').trim(),
    registration_months: months > 0 ? months : 6,
    portal_months: portalMonths(s),
    // D-264: who pays the bank charges of a transfer abroad (OUR = NexaCrest pays its own and the intermediary bank's; SHA = the
    // associate's bank may charge on receipt) and the smallest amount sent abroad (smaller amounts carry to the next run).
    abroad_charges: 'OUR', // D-470 (owner 4 Dec 2026): SHA removed — NexaCrest always pays all charges until the money reaches his bank
    abroad_min_usd: Math.max(0, Number(s.associate_abroad_min_payout_usd ?? 100) || 0),
  };
}

/** D-263: the commission period an associate sees in the portal (totals and list). */
const PORTAL_MONTH_CHOICES = [3, 6, 9, 12, 15, 18, 24];

function portalMonths(s) {
  const m = parseInt((s || {}).associate_portal_commission_months ?? '12', 10);
  return PORTAL_MONTH_CHOICES.includes(m) ? m : 12;
}

async function dueOn(fullyPaidOn, set = null) {
  set = set || await settings();
  return addDays(fullyPaidOn, set.due_days);
}

/** The first payout run on or after the due date. */
/** The calendar day of the first run on or after `from`, before any Sunday / holiday move. */
function scheduledRunOn(from, set) {
  const d = new Date(`${ymd(from)}T00:00:00Z`);
  if (set.run === 'weekly') {
    const w = d.getUTCDay() === 0 ? 7 : d.getUTCDay();
    return addDays(from, (set.day - w + 7) % 7);
  }
  const pad = (n) => String(n).padStart(2, '0');
  const dayIn = (y, m) => `${y}-${pad(m + 1)}-${pad(set.last_day ? new Date(Date.UTC(y, m + 1, 0)).getUTCDate() : set.day)}`;
  let candidate = dayIn(d.getUTCFullYear(), d.getUTCMonth());
  if (candidate < ymd(from)) {
    const next = new Date(Date.UTC(d.getUTCFullYear(), d.getUTCMonth() + 1, 1));
    candidate = dayIn(next.getUTCFullYear(), next.getUTCMonth());
  }
  return candidate;
}

/** D-292: `date`, or the nearest working day before / after it when it is a Sunday or in the Holiday Calendar. */
async function workingDay(date, rule = 'before') {
  const holidays = new Set((await require('../repositories/companyHolidayRepository').datesBetween(addDays(date, -40), addDays(date, 40))).map((h) => ymd(h)));
  let d = ymd(date);
  for (let i = 0; i < 40 && (new Date(`${d}T00:00:00Z`).getUTCDay() === 0 || holidays.has(d)); i += 1) {
    d = addDays(d, rule === 'after' ? 1 : -1);
  }
  return d;
}

/**
 * The first payout run on or after the due date. D-292: on a Sunday or a Holiday Calendar day the run moves to
 * the working day before (default) or after; if "before" would land before the due date, it goes in the next run.
 */
async function payoutRunOn(due, set = null) {
  set = set || await settings();
  const rule = set.holiday_rule || 'before';
  const candidate = scheduledRunOn(due, set);
  let run = await workingDay(candidate, rule);
  if (run < ymd(due)) run = await workingDay(scheduledRunOn(addDays(candidate, 1), set), rule);
  return run;
}

/**
 * Owner decision D-421 (25 Nov 2026): the payout run of an associate commission that is ready on `readyOn` (the day
 * the client's last payment was cleared + the waiting days). Monthly run with a cut-off day: ready on or before the
 * cut-off → this month's run; after it → next month's run (Sunday / holiday rule as before; a run that would move
 * before the ready day goes to the next month). Weekly run or no cut-off: the first run on or after the ready day.
 */
async function associateRunOn(readyOn, set = null) {
  set = set || await settings();
  const cutoff = Number(set.cutoff_day || 0);
  if (set.run !== 'monthly' || cutoff < 1) return payoutRunOn(readyOn, set);
  const ready = ymd(readyOn);
  const d = new Date(`${ready}T00:00:00Z`);
  let y = d.getUTCFullYear();
  let m = d.getUTCMonth() + (d.getUTCDate() > cutoff ? 1 : 0);
  const pad = (n) => String(n).padStart(2, '0');
  const runIn = (yy, mm) => {
    const first = new Date(Date.UTC(yy, mm, 1));
    const fy = first.getUTCFullYear();
    const fm = first.getUTCMonth();
    return `${fy}-${pad(fm + 1)}-${pad(set.last_day ? new Date(Date.UTC(fy, fm + 1, 0)).getUTCDate() : set.day)}`;
  };
  const rule = set.holiday_rule || 'before';
  let run = await workingDay(runIn(y, m), rule);
  if (run < ready) run = await workingDay(runIn(y, m + 1), rule);
  return run;
}

/**
 * D-421: the settings page's "How it works with these settings" rows — four example days of this month on which the
 * client's last payment is cleared (the 10th, the cut-off day, the day after it, the 28th), the day the commission
 * is ready (+ the waiting days) and the day it is paid.
 */
async function payExamples(set = null, today = null) {
  set = set || await settings();
  const t = ymd(today || require('../helpers/dbDateTime').todayIst());
  const month = t.slice(0, 8);
  const cutoff = Number(set.cutoff_day || 0);
  const days = [...new Set([10, cutoff, cutoff > 0 ? cutoff + 1 : 0, 28])].filter((x) => x >= 1 && x <= 28).sort((a, b) => a - b);
  const rows = [];
  for (const x of days) {
    const cleared = `${month}${String(x).padStart(2, '0')}`;
    const ready = await dueOn(cleared, set);
    const byCutoff = set.run === 'monthly' && cutoff > 0 ? Number(ready.slice(8, 10)) <= cutoff : null;
    rows.push({ cleared, ready, by_cutoff: byCutoff, paid: await associateRunOn(ready, set) });
  }
  return rows;
}

/** "1st", "2nd", "23rd", "28th". */
function ordinal(n) {
  const suffix = (n % 100 >= 11 && n % 100 <= 13) ? 'th' : (['th', 'st', 'nd', 'rd'][n % 10] || 'th');
  return `${n}${suffix}`;
}

function runLabel(set) {
  const move = (set.holiday_rule || 'before') === 'after' ? 'the working day after' : 'the working day before';
  return `${set.run === 'weekly' ? `weekly, every ${WEEKDAYS[set.day]}` : (set.last_day ? 'monthly, on the last day of the month' : `monthly, on day ${set.day}`)}; on a Sunday or holiday, ${move}`;
}

/** D-292: the associate's wording — "monthly payment on the last day of the month" / "on the 5th" / "weekly payment every Friday". */
function payDayText(set) {
  if (set.run === 'weekly') return `weekly payment every ${WEEKDAYS[set.day]}`;
  return `monthly payment on the ${set.last_day ? 'last day of the month' : ordinal(Number(set.day))}`;
}

/**
 * Owner 25 Nov 2026 (D-421 follow-up): step 4 of the associate's "How it works" — when the commission is paid,
 * in plain words, with the waiting days and the cut-off day as set (never "0 days later"). PHP: AssociateCommission::whenPaidText.
 */
function whenPaidText(set) {
  const days = Number(set.due_days || 0);
  const cutoff = Number(set.cutoff_day || 0);
  const after = days > 0 ? `${days} day${days === 1 ? '' : 's'} after the buyer's last payment reached our bank, ` : '';
  if (set.run === 'monthly' && cutoff > 0) {
    const when = days > 0 ? `if that day is on or before the ${ordinal(cutoff)}` : `if the buyer's last payment reached our bank by the ${ordinal(cutoff)}`;
    return `We pay it ${after}in our ${payDayText(set)}: ${when}, in that month's payment; if later, in the next month's.`;
  }
  return `We pay it ${after || "after the buyer's last payment has reached our bank, "}in our ${payDayText(set)}.`;
}

/** A buyer complaint or claim opened on or before the due date and not resolved. */
async function claimOpen(orderId, due) {
  const row = await db.queryOne("SELECT 1 AS x FROM order_complaints WHERE order_id = :o AND status <> 'resolved' AND DATE(created_at) <= :d LIMIT 1", { o: orderId, d: ymd(due) });
  return !!row;
}

/** Whether a payout may be paid on `on`: due date reached and no buyer claim holding it. Returns the reason it may not, or null. */
async function payBlockReason(payout, on) {
  if ((payout.payee_kind || '') !== 'associate' || !payout.due_on || Number(payout.amount_inr) < 0) return null;
  const set = await settings();
  if (ymd(on) < ymd(payout.due_on)) {
    return `This commission is due on ${short(ymd(payout.due_on))} (${set.due_days > 0 ? `${set.due_days} waiting days after the client's last payment was cleared` : "the day the client's last payment was cleared"}) — it cannot be paid before that.`;
  }
  if (set.claim_hold && await claimOpen(Number(payout.order_id), payout.due_on)) {
    return 'A buyer claim on this order is open — the commission waits until it is resolved.';
  }
  // Owner decision D-252 (A3): no commission is paid until the associate's KYC is complete.
  const a = payout.associate_id ? await require('../repositories/associateRepository').find(Number(payout.associate_id)) : null;
  if (a) {
    const miss = await require('./associateKyc').missingForPayout(a, ymd(on)); // D-290: address proof waits until address_proof_due_on
    if (miss.length) return `The associate's KYC is not complete — still to be accepted: ${miss.join(', ')}.`;
  }
  return null;
}

/** The associate who earns on this order (client's associate, mode not "no", first-order window or forced "yes"), or null. */
async function earningAssociate(order, incentiveRow = null) {
  const client = order.client_id ? await require('../repositories/clientRepository').find(Number(order.client_id)) : null;
  if (!client || !client.associate_id) return null;
  const row = incentiveRow || (order.id ? await incentiveRepository.forOrder(Number(order.id)) : null);
  const mode = String((row && row.associate_mode) || 'auto');
  if (mode === 'no') return null;
  // D-410 (24 Nov 2026): every order of the client earns; the old "client's first 10 days only" rule still decides
  // orders whose PI was issued before the cut-over date (owner choice 2A).
  if (mode !== 'yes' && order.id && !(await rules().newRules(order)) && !(await require('./incentiveService').withinFirstTenDays(order))) return null;
  const a = await require('../repositories/associateRepository').find(Number(client.associate_id));
  if (!a || Number(a.no_commission || 0) === 1) return null;
  return a;
}

/** D-410: the associate's ladder steps counted so far (associateRules works the history out again each time), leaving one order out. */
async function countingOrders(associateId, excludeOrderId = null) {
  return rules().stepsCounted(associateId, excludeOrderId);
}

/**
 * The associate's level: their fixed level, or the ladder step. For the ladder, an
 * order expected to count (or not yet known: orderInRangeInr null) takes the step
 * for its place (counting orders + 1); a smaller order earns the current step and
 * does not count. Returns [level, counting orders so far (ladder only)].
 */
async function levelForAssociate(associate, excludeOrderId, orderInRangeInr = null) {
  // D-450 (3 Dec 2026): Option 2 — the client's first-order or repeat %, from the rate card he was registered under.
  const rateCard = require('./associateRateCard');
  if (rateCard.isRateCard(associate)) return [await rateCard.levelFor(associate, excludeOrderId ?? null), null];
  if ((associate.commission_mode || 'ladder') === 'fixed') {
    return [associate.commission_level_id ? await pricingRepository.findLevel(Number(associate.commission_level_id)) : null, null];
  }
  // D-410: an order of the same client within the group days of a counted order shares that order's step and level.
  if (excludeOrderId !== null && excludeOrderId !== undefined) {
    const orderRepository = require('../repositories/orderRepository');
    const order = await orderRepository.find(Number(excludeOrderId));
    const group = order ? await rules().groupCovering(Number(associate.id), order) : null;
    if (group) {
      const first = await orderRepository.find(Number(group.order_id));
      const fx = first ? fixedLevel(first, Number(associate.id)) : null;
      if (fx) {
        const level = fx.id !== null ? await pricingRepository.findLevel(Number(fx.id)) : null;
        return [{ ...(level || {}), id: fx.id, name: fx.name, kind: fx.kind, value: fx.value }, Number(group.step) - 1];
      }
    }
  }
  const count = await countingOrders(Number(associate.id), excludeOrderId);
  const set = await settings();
  const position = (orderInRangeInr === null || orderInRangeInr >= (await rules().minOrderInr(Number(associate.id)))) ? count + 1 : Math.max(count, 1); // D-431: the brand's minimum
  for (const step of await ladderFor(associate)) { // D-291: their own ladder overrides the standard one
    if (position >= Number(step.from_order) && (step.to_order === null || position <= Number(step.to_order))) {
      // D-442: at the top step the associate's new-client record may lower the rate (or end it).
      return [await require('./associateTopRate').applyTo(associate, await pricingRepository.findLevel(Number(step.level_id))), count];
    }
  }
  return [null, count];
}

/** D-291: the commission rules an associate can have (the MD sets it; the standard ladder is the default). */
const RULE_LABELS = { rate_card: 'Option 2 — per-client rate card', ladder: 'Standard ladder', own_ladder: 'Own ladder', fixed: 'Fixed %' }; // D-450: Option 2 added

/** D-291: their own ladder when that is their rule (and it has steps), else the standard ladder. */
async function ladderFor(associate) {
  if ((associate.commission_mode || 'ladder') === 'own_ladder' && associate.id) {
    const own = await pricingRepository.ownLadder(Number(associate.id));
    if (own.length) return own;
  }
  const brand = await require('./associateBrands').ladderFor(associate); // D-431: the brand's own ladder, else the company ladder
  return brand.length ? brand : pricingRepository.ladder();
}

function stepLabel(step) {
  const from = Number(step.from_order);
  if (step.to_order === null || step.to_order === undefined || step.to_order === '') return `Orders ${from} onwards`;
  const to = Number(step.to_order);
  return to === from ? `Order ${from}` : `Orders ${from}–${to}`;
}

function ladderSummary(steps) {
  return steps.map((s) => `${(s.to_order === null || s.to_order === undefined || s.to_order === '') ? `Orders ${Number(s.from_order)}+` : stepLabel(s)}: ${rateLabel({ kind: s.kind, value: s.value })}`).join(' · ');
}

/**
 * D-292 (point 9): the staff progress view of an associate's commission — seen only with "See associate
 * commission rules": the rule, the % and level of their next order, the counting orders so far ("3 of 5"),
 * how many more reach the next step, and the steps.
 */
async function ruleProgress(a) {
  let mode = String(a.commission_mode || 'ladder');
  if (!RULE_LABELS[mode]) mode = 'ladder';
  const [level, count] = await levelForAssociate(a, null);
  const set = await settings();
  const changedBy = a.commission_rule_changed_by ? await require('../repositories/userRepository').findById(Number(a.commission_rule_changed_by)) : null;
  const out = {
    mode, rule: RULE_LABELS[mode], level, rate: rateLabel(level), level_name: level ? level.name : null, count: Number(count || 0), of: null, more: null, next_rate: null, steps: [],
    standard: ladderSummary(await pricingRepository.ladder()), threshold_inr: Number(set.threshold_inr),
    changed_at: a.commission_rule_changed_at || null, reason: a.commission_rule_reason || null, changed_by: changedBy ? changedBy.name : null,
    own_on_file: mode === 'own_ladder' && (await pricingRepository.ownLadder(Number(a.id))).length > 0,
  };
  if (mode === 'fixed' || mode === 'rate_card') return out; // D-450: Option 2 has no ladder steps
  const position = out.count + 1;
  const steps = (await ladderFor(a)).map((s) => ({ ...s }));
  for (const s of steps) {
    const current = position >= Number(s.from_order) && (s.to_order === null || position <= Number(s.to_order));
    s.label = stepLabel(s);
    s.rate = rateLabel({ kind: s.kind, value: s.value });
    s.current = current;
    if (current) out.of = s.to_order !== null ? Number(s.to_order) : null;
    if (out.next_rate === null && Number(s.from_order) > position) {
      out.next_rate = s.rate;
      out.more = Number(s.from_order) - 1 - out.count;
    }
  }
  out.steps = steps;
  return out;
}

/** Task #80 / D-263: the rate alone, without the level name (what an associate may see). */
function rateLabel(level) {
  if (!level) return 'no commission level';
  const v = Number(level.value).toFixed(2).replace(/0+$/, '').replace(/\.$/, '');
  return (level.kind || 'pct') === 'pct' ? `${v}%` : `USD ${money(level.value)} per unit`;
}

function levelLabel(level) {
  if (!level) return 'no level';
  const v = Number(level.value).toFixed(2).replace(/0+$/, '').replace(/\.$/, '');
  return `${level.name} — ${(level.kind || 'pct') === 'pct' ? `${v}%` : `USD ${money(level.value)} per unit`}`;
}

/**
 * The level fixed on the order at PI, or null when not fixed yet.
 *
 * Fresh-eyes review M2 (5 Nov 2026): given an associate, the fixed level
 * applies only when it was fixed for that associate (orders.associate_id).
 * After the MD moves the client to another associate, the new associate
 * earns at their own live level — the same rule the order-line price
 * check (orderLinePricing.levelForAssociate) already uses.
 */
function fixedLevel(order, associateId = null) {
  if (!order.associate_level_fixed_at || order.associate_level_kind === null || order.associate_level_kind === undefined) return null;
  if (associateId !== null && associateId !== undefined && Number(order.associate_id || 0) !== Number(associateId)) return null;
  return { id: order.associate_level_id !== null ? Number(order.associate_level_id) : null, name: String(order.associate_level_name),
    kind: String(order.associate_level_kind), value: Number(order.associate_level_value), fixed: true };
}

/**
 * The order's in-range goods value in rupees as estimated at PI, for the ladder's counting threshold.
 * Fresh-eyes review H1: the pricing exchange rate is a USD rate, so it converts a USD order only;
 * another currency uses the rate expected on its receipts (unknown → null, treated as an order that counts).
 */
async function estimateInr(order, inRange) {
  const currency = String(order.currency_code || '').toUpperCase();
  if (currency === 'INR') return inRange;
  if (currency === 'USD') {
    const fx = await require('./fxRateService').rate(await pricingRepository.settings());
    return fx > 0 ? inRange * fx : null;
  }
  const orderRate = await require('./incentiveService').productRate(order);
  return orderRate > 0 ? inRange * orderRate : null;
}

/** Whether the MD approved this line below the floor (no commission, not in range). */
/**
 * Whether the MD approved this line below the floor before D-440 (no commission, not in range). Lines approved
 * since D-440 store the associate's lowest price (price_approval_assoc_floor) and earn a reduced commission instead.
 */
function belowFloorApproved(line) {
  return Number(line.price_approval_commission_zero || 0) === 1 && !!line.price_approved_by
    && (line.price_approval_assoc_floor === null || line.price_approval_assoc_floor === undefined);
}

/**
 * D-440 (26 Nov 2026): the associate's lowest price (per unit, order currency) when the MD/ED approved this line
 * below it; null otherwise. The extra discount below it comes out of the commission on this line (never below 0).
 */
function belowLowestFloor(line) {
  if (!line.price_approved_by || line.price_approval_assoc_floor === null || line.price_approval_assoc_floor === undefined
    || line.unit_price === null || line.unit_price === undefined) return null;
  const floor = Number(line.price_approval_assoc_floor);
  return Number(line.unit_price) < floor - 0.00001 ? floor : null;
}

async function goodsLines(orderId) {
  return (await require('../repositories/orderProductRepository').forOrder(orderId)).filter((l) => (l.line_type || 'goods') === 'goods');
}

/** FOB of the goods lines not approved below the floor, order currency. */
async function inRangeValue(orderId) {
  let sum = 0;
  for (const l of await goodsLines(orderId)) {
    if (!belowFloorApproved(l)) sum += Number(l.fob_value);
  }
  return round2(sum);
}

/** Called when the PI is issued: fixes the associate's commission level on the order (once). */
async function fixLevelAtPi(orderId) {
  const orderRepository = require('../repositories/orderRepository');
  const order = await orderRepository.find(orderId);
  if (!order || order.associate_level_fixed_at) return;
  const a = await earningAssociate(order);
  if (!a) return;
  const [level] = await levelForAssociate(a, orderId, await estimateInr(order, await inRangeValue(orderId)));
  if (!level) return;
  await db.execute(
    `UPDATE orders SET associate_id = :a, associate_level_id = :l, associate_level_name = :n, associate_level_kind = :k, associate_level_value = :v,
            associate_level_fixed_at = NOW(), associate_rate_pct = :r, associate_rate_source = :s, associate_included_pct = :inc
      WHERE id = :id AND associate_level_fixed_at IS NULL`,
    { a: a.id, l: level.id, n: level.name, k: level.kind, v: level.value, r: level.kind === 'pct' ? level.value : null,
      s: require('./associateRateCard').isRateCard(a) ? 'rate_card' : ((a.commission_mode || 'ladder') === 'fixed' ? 'fixed' : 'ladder'),
      // D-410: the % included in the client's price, fixed with the PI (the margin box and "paid from our margin" read it).
      inc: await rules().includedPct(a, level), id: orderId }
  );
  if (require('./associateRateCard').isRateCard(a)) {
    await require('./associateRateCard').recordAtPi(a, order, require('../helpers/dbDateTime').todayIst()); // D-450: the first order starts the earning period
  }
  if (Number(order.is_test_data) !== 1 && Number(order.is_sample_data) !== 1) {
    // D-292: the associate is told only their %, never a level name.
    await require('./associateService').notify(a, 'order_created', `We have sent the proforma invoice for order ${order.order_reference}. Your commission rate on this order is now final: ${rateLabel(level)}.`,
      Number(order.client_id), orderId);
  }
}

/** Approved shortfalls on the goods payments: agreed reductions and whether any amount was left unpaid. */
async function settlements(orderId) {
  let reduction = 0;
  let unpaid = false;
  for (const r of await db.query("SELECT leg, shortfall_amount, settlement_kind FROM order_payment_shortfalls WHERE order_id = :o AND treatment = 'written_off'", { o: orderId })) {
    const kind = String(r.settlement_kind || '');
    if (kind === 'agreed_discount' || kind === 'claim_settled') {
      if (r.leg !== 'freight') reduction += Number(r.shortfall_amount);
    } else {
      unpaid = true;
    }
  }
  return { reduction: round2(reduction), unpaid };
}

/** Rupees per unit of the order currency the buyer's goods payments realised (rupees the bank kept added back). */
async function realisedRate(order) {
  if (String(order.currency_code || 'INR').toUpperCase() === 'INR') return { rate: 1, estimated: false };
  let inr = 0;
  let foreign = 0;
  let estimated = false;
  for (const r of await db.query("SELECT amount, exchange_rate, inr_credited, rate_gap_choice, rate_gap_inr FROM order_payment_receipts WHERE order_id = :o AND leg IN ('advance','balance','milestone')", { o: order.id })) {
    const amount = Number(r.amount);
    if (r.inr_credited !== null && r.inr_credited !== undefined) {
      inr += Number(r.inr_credited);
      if (r.rate_gap_choice === 'bank_charges' && Number(r.rate_gap_inr) > 0) inr += Number(r.rate_gap_inr);
    } else {
      inr += amount * Number(r.exchange_rate);
      estimated = true;
    }
    foreign += amount;
  }
  if ((order.payment_method || '') === 'LC') {
    const lc = await require('../repositories/orderLcDetailRepository').find(Number(order.id));
    if (lc && Number(lc.lc_received_amount || 0) > 0) {
      inr += Number(lc.lc_inr_credited) + Number(lc.lc_bank_charges_inr || 0); // QA batch 4, MON-6: plus the rupees the bank kept as LC charges
      foreign += Number(lc.lc_received_amount);
    }
  }
  if (foreign > 0) return { rate: inr / foreign, estimated };
  // Nothing received yet: the rate expected on the receipts, else the Admin pricing exchange rate (estimated either way).
  let rate = await require('./incentiveService').productRate(order);
  if (!(rate > 0)) rate = await require('./fxRateService').rate(await pricingRepository.settings());
  return { rate, estimated: true };
}

/**
 * Rupees per US dollar for a fixed USD amount (fresh-eyes review H1): on a USD order
 * the rate its receipts realised (estimated until received); on any other order the
 * Admin pricing exchange rate, which is the company's USD rate.
 */
async function usdRate(order) {
  if (String(order.currency_code || '').toUpperCase() === 'USD') return (await realisedRate(order)).rate;
  // D-262 / D-245: the pricing exchange rate frozen with the order when its PI was approved.
  if (order.pricing_fx_rate_at_pi !== null && order.pricing_fx_rate_at_pi !== undefined && Number(order.pricing_fx_rate_at_pi) > 0) return Number(order.pricing_fx_rate_at_pi);
  return await require('./fxRateService').rate(await pricingRepository.settings());
}

/** The order's associate commission as it stands, or null when no associate earns on it. */
async function forOrder(orderId, order = null, incentiveRow = null) {
  order = order || await require('../repositories/orderRepository').find(orderId);
  if (!order) return null;
  const a = await earningAssociate(order, incentiveRow);
  if (!a) return null;
  const set = await settings();
  let level = fixedLevel(order, Number(a.id));
  const fixed = level !== null;
  if (!level) [level] = await levelForAssociate(a, orderId);
  const currency = String(order.currency_code || 'INR');
  // D-264: once the commission is fixed, the rate it was fixed at is used for ever (also after a settlement);
  // an MD correction before payment replaces the amount in the order currency.
  const fixedRow = await incentiveRepository.forOrder(orderId);
  const fixedRate = fixedRow && fixedRow.associate_fixed_at && fixedRow.associate_fixed_rate !== null ? Number(fixedRow.associate_fixed_rate) : null;
  const realised = fixedRate !== null ? { rate: fixedRate, estimated: false } : await realisedRate(order);
  // Fresh-eyes review H1: a "USD x per unit" level is in US dollars whatever the order
  // currency. On a non-USD order it is converted at the USD rate (usdRate) to rupees,
  // and from there to the order currency for the figures shown in it.
  const usdLevel = !!level && (level.kind || 'pct') !== 'pct';
  const convertUsd = usdLevel && currency.toUpperCase() !== 'USD';
  const usdRateValue = convertUsd ? await usdRate(order) : null;
  const usdToFc = convertUsd ? (realised.rate > 0 ? usdRateValue / realised.rate : 0) : 1;
  const lines = [];
  let inRange = 0;
  let linesCommission = 0;
  let total = 0;
  for (const l of await goodsLines(orderId)) {
    const value = Number(l.fob_value);
    total += value;
    const zero = belowFloorApproved(l);
    const lowest = zero ? null : belowLowestFloor(l);
    let below = null;
    let commission = 0;
    if (!zero) {
      inRange += value;
      if (level) {
        commission = level.kind === 'pct' ? value * Number(level.value) / 100 : Number(l.quantity) * Number(level.value) * usdToFc;
        if (lowest !== null) {
          // D-440: commission at the associate's lowest price, less the extra discount below it — never below 0.
          const qty = Number(l.quantity);
          const atFloor = level.kind === 'pct' ? qty * lowest * Number(level.value) / 100 : qty * Number(level.value) * usdToFc;
          const extra = qty * (lowest - Number(l.unit_price)) * (level.kind === 'pct' ? 1 : usdToFc);
          commission = Math.max(0, atFloor - extra);
          below = { lowest: round2(lowest), at_floor: round2(atFloor), extra: round2(Math.min(extra, atFloor)) };
        }
      }
    }
    linesCommission += commission;
    lines.push({ line_no: Number(l.line_no), description: String(l.description), fob: round2(value),
      in_range: !zero && below === null, commission: round2(commission), below_lowest: below });
  }
  const settle = await settlements(orderId);
  const basis = Math.max(0, inRange - settle.reduction);
  let commissionFc = inRange > 0 ? round2(linesCommission * basis / inRange) : 0;
  let commissionInr = convertUsd
    ? (inRange > 0 && usdToFc > 0 ? round2(linesCommission / usdToFc * basis / inRange * usdRateValue) : 0)
    : round2(commissionFc * realised.rate);
  const override = fixedRate !== null && fixedRow.associate_override_fc !== null && fixedRow.associate_override_fc !== undefined ? round2(Number(fixedRow.associate_override_fc)) : null;
  if (override !== null) {
    commissionFc = override;
    commissionInr = round2(override * fixedRate);
  }
  const fullyPaidOn = await require('./incentiveService').fullyPaidOn(orderId);
  const state = settle.unpaid ? 'unpaid' : (fullyPaidOn !== null ? 'paid' : 'awaiting');
  const due = fullyPaidOn !== null ? await dueOn(fullyPaidOn, set) : null;
  const basisInr = round2(basis * realised.rate);
  // D-410: below the minimum value an order earns nothing — except the client's first order (orders under the new rules).
  const isNew = await rules().newRules(order);
  // The minimum applies to every order, also one the MD set to "associate: yes" (owner, 24 Nov 2026).
  const belowMin = isNew && !(await rules().earnsOnValue(order, basisInr, Number(a.id)));
  if (belowMin && override === null) {
    commissionFc = 0;
    commissionInr = 0;
  }
  const ladder = await rules().stepFor(Number(a.id), orderId);
  const counts = !!ladder && ladder.status === 'counted';
  // D-410: the % the client's price includes — fixed at the PI, before that today's choice for this associate.
  const included = order.associate_included_pct !== null && order.associate_included_pct !== undefined ? Number(order.associate_included_pct)
    : (fixed ? null : await rules().includedPct(a, level));
  const ratePct = level && level.kind === 'pct' ? Number(level.value) : null;
  const mPct = rules().marginPct(ratePct, included);
  return {
    id: Number(a.id), name: String(a.name), status: String(a.status), gstin: String(a.gstin || ''), mode: String(a.commission_mode || 'ladder'),
    level, level_label: levelLabel(level), level_fixed: fixed,
    rate: level && level.kind === 'pct' ? Number(level.value) : null,
    currency, lines,
    goods_fc: round2(total), in_range_fc: round2(inRange), reduction_fc: settle.reduction, basis_fc: round2(basis),
    rate_inr: realised.rate, rate_estimated: realised.estimated, basis_inr: basisInr,
    amount_fc: state === 'unpaid' ? 0 : commissionFc,
    amount_inr: state === 'unpaid' ? 0 : commissionInr,
    usd_rate: usdRateValue,
    state, fully_paid_on: fullyPaidOn,
    due_on: due, payout_run_on: due !== null ? await associateRunOn(due, set) : null,
    claim_hold: due !== null && set.claim_hold && await claimOpen(orderId, due),
    counts, threshold_inr: await rules().minOrderInr(Number(a.id)),
    counting_number: counts ? Number(ladder.step) : null,
    // D-410
    new_rules: isNew, below_min: belowMin, ladder, ladder_text: await rules().stepText(ladder, Number(a.id)),
    included_pct: included, margin_pct: mPct,
    margin_fc: ratePct > 0 && mPct > 0 ? round2(commissionFc * mPct / ratePct) : 0,
    margin_inr: ratePct > 0 && mPct > 0 ? round2(commissionInr * mPct / ratePct) : 0,
    gst_pct: set.gst_pct,
    fixed: fixedRate !== null, fixed_at: fixedRate !== null ? fixedRow.associate_fixed_at : null, fixed_rate: fixedRate,
    override: override !== null, override_reason: override !== null ? String(fixedRow.associate_override_reason || '') : null,
  };
}

/**
 * The rupees of GST on top of a payout: only for a GST-registered associate whose tax invoice for it is on file.
 * Fresh-eyes review L2: once paid, on the gross actually billed (paid + TDS) — the bill line Zoho taxes — so the
 * GST paid equals the GST on the Zoho bill and the payment never exceeds the bill.
 */
async function gstFor(payout) {
  if ((payout.payee_kind || '') !== 'associate' || Number(payout.amount_inr) <= 0) return 0;
  // D-262: the GSTIN and GST % frozen on the payout when it was locked; live only for payouts made before that.
  let gstin;
  if (payout.associate_gstin !== null && payout.associate_gstin !== undefined) gstin = String(payout.associate_gstin);
  else {
    const a = await require('../repositories/associateRepository').find(Number(payout.associate_id));
    gstin = String((a && a.gstin) || '');
  }
  if (gstin.trim() === '' || !(await require('../repositories/associateDocumentRepository').invoiceForPayout(Number(payout.id)))) return 0;
  const base = payout.paid_inr !== null && payout.paid_inr !== undefined
    ? Number(payout.paid_inr) + Number(payout.tds_inr || 0)
    : Number(payout.amount_inr);
  const pct = payout.gst_pct !== null && payout.gst_pct !== undefined ? Number(payout.gst_pct) : (await settings()).gst_pct;
  return round2(base * pct / 100);
}

/** Owner rule D-212: what a commission payout is — for which order and associate, what it settles, and the bank reference once paid. */
async function payoutDescription(payout, order = null, associate = null) {
  order = order || await require('../repositories/orderRepository').find(Number(payout.order_id));
  associate = associate || await require('../repositories/associateRepository').find(Number(payout.associate_id));
  let s = `Associate commission to ${associate ? associate.name : 'associate'} on order ${order ? order.order_reference : payout.order_id}`
    + ` (payout no. ${payout.id}, settles their commission invoice for this order): ₹${money(payout.amount_inr)}`;
  if (Number(payout.gst_inr || 0) > 0) s += ` + GST ₹${money(payout.gst_inr)}`;
  if (Number(payout.tds_inr || 0) > 0) s += `, TDS ₹${money(payout.tds_inr)}`;
  if (payout.paid_reference) s += ` · bank ref ${payout.paid_reference}`;
  return s;
}

/** Daily: a buyer registration whose period has ended with no order from the buyer lapses (unlinked, associate told). */
async function lapseRegistrations(today = null) {
  today = today || new Date(Date.now() + 5.5 * 3600 * 1000).toISOString().slice(0, 10);
  const rows = await db.query(
    `SELECT c.id, c.company_legal_name, c.associate_id, c.associate_locked_until FROM clients c
      WHERE c.associate_id IS NOT NULL AND c.associate_locked_until IS NOT NULL AND c.associate_locked_until < :t
        AND NOT EXISTS (SELECT 1 FROM orders o WHERE o.client_id = c.id AND o.status NOT IN ('cancelled','lost'))`,
    { t: today }
  );
  let n = 0;
  for (const c of rows) {
    const r = await db.execute('UPDATE clients SET associate_id = NULL, associate_registered_on = NULL, associate_locked_until = NULL, associate_source = NULL, associate_invitation_id = NULL WHERE id = :id AND associate_id = :a',
      { id: c.id, a: c.associate_id });
    if (!r || !r.affectedRows) continue;
    const until = ymd(c.associate_locked_until);
    await require('../repositories/auditLogRepository').log(null, 'ASSOCIATE_REGISTRATION_LAPSED', 'clients', Number(c.id), 'associate_id', String(c.associate_id), null,
      `Registration ended ${until} with no order from the buyer.`);
    const a = await require('../repositories/associateRepository').find(Number(c.associate_id));
    if (a) {
      await require('./associateService').notify(a, 'registration_lapsed', `${c.company_legal_name} did not place an order by ${short(until)}, so they are no longer your client.`,
        Number(c.id), null);
    }
    n++;
  }
  return n;
}

module.exports = {
  associateRunOn, payExamples,
  SETTLEMENT_KINDS, WEEKDAYS, round2, addDays, settings, dueOn, payoutRunOn, runLabel, claimOpen, payBlockReason,
  RULE_LABELS, ladderFor, stepLabel, ladderSummary, ruleProgress, scheduledRunOn, workingDay, ordinal, payDayText, whenPaidText,
  earningAssociate, countingOrders, levelForAssociate, levelLabel, rateLabel, PORTAL_MONTH_CHOICES, portalMonths, fixedLevel, fixLevelAtPi, belowFloorApproved, belowLowestFloor, goodsLines, inRangeValue,
  settlements, realisedRate, usdRate, estimateInr, forOrder, gstFor, payoutDescription, lapseRegistrations,
};
