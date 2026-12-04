'use strict';

/**
 * D-482 (owner 4 Dec 2026: "should we explain with example... how it gets set/fixed and what we send and what he may get";
 * "yes go ahead with example in fold"): one made-up order from Proforma Invoice to payment, on My profile → How commission
 * works and under the "How we set your commission" box, in a fold. His own % when he may see it (Option 2 rate card); his
 * India / abroad wording; the payment date follows the real payment settings. PHP twin: Services/AssociateCommissionExample.php.
 */
const { indian } = require('../helpers/moneyFormat');
const { round2 } = require('../helpers/money'); // PHP round() (HNT-L01)

const FOB_USD = 40000;
const FX = 84;
const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

const ymd = (y, m, d) => new Date(Date.UTC(y, m, d));
const addDays = (dt, n) => new Date(dt.getTime() + n * 86400000);
const lastDay = (y, m) => new Date(Date.UTC(y, m + 1, 0)).getUTCDate();
const label = (dt) => `${dt.getUTCDate()} ${MONTHS[dt.getUTCMonth()]}`;

/** The payment date for commission whose buyer paid in full on `paid`, by the commission settings. */
function payDate(paid, settings) {
  const due = addDays(paid, Number(settings.due_days || 0));
  if ((settings.run || 'monthly') === 'weekly') {
    const want = Number(settings.day || 5); // 1 = Monday … 7 = Sunday
    const iso = due.getUTCDay() === 0 ? 7 : due.getUTCDay();
    return addDays(due, (want - iso + 7) % 7);
  }
  const dayOf = (y, m) => ymd(y, m, settings.last_day ? lastDay(y, m) : Number(settings.day));
  const y = due.getUTCFullYear();
  const m = due.getUTCMonth();
  const cutoff = Number(settings.cutoff_day || 0);
  if (cutoff > 0) return due.getUTCDate() <= cutoff ? dayOf(y, m) : dayOf(m === 11 ? y + 1 : y, (m + 1) % 12);
  const payThis = dayOf(y, m);
  return payThis >= due ? payThis : dayOf(m === 11 ? y + 1 : y, (m + 1) % 12);
}

async function build(me, settings = null) {
  const associateCommission = require('./associateCommission');
  const rc = require('./associateRateCard');
  const access = require('./associateAccess');
  settings = settings || await associateCommission.settings();
  const isRc = rc.isRateCard(me);
  let own = isRc && await access.allows(me, 'commission_pct');
  const p = own ? await rc.currentPeriod(me) : null;
  own = own && !!p;
  const first = p ? Number(p.first_pct) : 3;
  const repeat = p ? Number(p.repeat_pct) : 2;
  const months = p ? Number(p.earning_months) : 36;
  const pct = (v) => `${round2(v)}%`;
  const usd = (v) => `USD ${v.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
  const inr = (v) => `₹${indian(v)}`;
  const fc = round2(FOB_USD * first / 100);
  const rupees = round2(fc * FX);
  const paid = ymd(2027, 2, 15);
  const pay = payDate(paid, settings);
  const run = settings.run === 'weekly' ? 'weekly' : 'monthly';
  const india = (me.based_in || 'india') === 'india';
  const lines = [];
  lines.push(!isRc
    ? `**10 Jan:** we send the buyer the Proforma Invoice. Your % for this order is fixed then — the % of the level you have reached; say **${pct(first)}**.`
    : `**10 Jan:** we send your new client the Proforma Invoice. It is their first order, so your % is fixed at **${pct(first)}**.`);
  lines.push(`**28 Feb:** the goods are shipped. The Commercial Invoice shows an FOB value of **${usd(FOB_USD)}**.`);
  lines.push(`Your commission: ${pct(first)} × ${usd(FOB_USD)} = **${usd(fc)}**.`);
  lines.push(`**${label(paid)}:** the buyer's last payment reaches our bank at an exchange rate of ${inr(FX)} per USD. Your commission is fixed at **${inr(rupees)}** — this will not change.`);
  if (india) {
    const tdsPct = Number((await require('../repositories/incentiveRepository').settings()).associate_tds_pct ?? 2);
    const tds = round2(rupees * tdsPct / 100);
    lines.push(`**${label(pay)}:** we pay it in our ${run} payment (point 4 above): **${inr(rupees)} less TDS of ${pct(tdsPct)} (${inr(tds)}) = ${inr(round2(rupees - tds))}** to your bank account, by bank transfer. TDS is deducted as the law requires. We pay all bank charges.`);
  } else {
    lines.push(`**${label(pay)}:** we pay it in our ${run} payment (point 4 above): we send **${inr(rupees)} by SWIFT**. Your bank turns it into your currency at its own exchange rate. All charges until the money reaches your bank are ours; your own bank's charges for receiving and converting it are yours.`);
  }
  lines.push(!isRc
    ? '**Your next orders** are worked out the same way, each with the % of your level when its Proforma Invoice is sent.'
    : `**Their next order** earns your repeat %, **${pct(repeat)}**, worked out the same way — for ${months} months from their first order.`);
  if (!india) lines.push('A payment below the minimum payout abroad is added to your next payment.');
  return { lines, note: own ? 'Made-up figures, with your own %.' : 'Made-up figures and %.' };
}

/** **bold** markers → <b>, after escaping (the lines are app text). */
function html(line) {
  const esc = String(line).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  return esc.replace(/\*\*(.+?)\*\*/g, '<b>$1</b>');
}

module.exports = { FOB_USD, FX, build, payDate, html };
