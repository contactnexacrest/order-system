'use strict';

/**
 * Owner decision D-442 (2 Dec 2026): keeping the top rate.
 *
 *  - The rule starts when the associate reaches the top rate of HIS ladder (own ladder → brand ladder → company ladder;
 *    order 21 on the company ladder): the date of the counted order that starts the top step.
 *  - From then on, years of 12 months. A new client counts in a year when the client's first order (its advance cleared,
 *    i.e. its step moment reached) has its buyer PO date in that year. Clients, not orders.
 *  - Target: the associate's own number, else his brand's, else the company setting (default 4).
 *  - A year with 1 … target−1 new clients: down one step of his ladder; at the lowest step he stays.
 *    A year with no new client: straight to the lowest step; already at the lowest step: the agreement ends
 *    (no commission on orders whose PI is issued after the end date).
 *  - After a slip, reaching the target within the current year: up one step straight away (at most to the top).
 *  - The year starts again after every change of step.
 *  - A fixed % associate (no ladder) has no new-client rule.
 * Port of PHP App\Services\AssociateTopRate (same steps).
 */
const db = require('../config/db');
const incentiveRepository = require('../repositories/incentiveRepository');
const pricingRepository = require('../repositories/pricingRepository');

const DEFAULT_TARGET = 4;
const DEFAULT_REMINDER_MONTHS = 3;
const DEFAULT_MAX_PCT = 10;
const commission = () => require('./associateCommission');
const rules = () => require('./associateRules');
const brands = () => require('./associateBrands');
const ymd = (v) => (v instanceof Date ? v.toISOString().slice(0, 10) : String(v || '').slice(0, 10));
const today = () => require('../helpers/dbDateTime').todayIst();

async function companyTarget() {
  const v = parseInt((await incentiveRepository.settings()).associate_new_client_target ?? DEFAULT_TARGET, 10);
  return v > 0 ? v : DEFAULT_TARGET;
}

async function reminderMonths() {
  const v = (await incentiveRepository.settings()).associate_new_client_reminder_months;
  return v === undefined || v === null || v === '' ? DEFAULT_REMINDER_MONTHS : Math.max(0, parseInt(v, 10));
}

/** D-442 (a): the highest commission % any level, ladder or own ladder may pay (MD only). */
async function maxPct() {
  const v = (await incentiveRepository.settings()).associate_max_commission_pct;
  return v === undefined || v === null || v === '' ? DEFAULT_MAX_PCT : Number(v);
}

/** The associate's target: his own, else his brand's, else the company's. Returns [target, from]. */
async function targetFor(associate) {
  if (associate.new_client_target !== undefined && associate.new_client_target !== null && parseInt(associate.new_client_target, 10) > 0) {
    return [parseInt(associate.new_client_target, 10), 'associate'];
  }
  const b = await brands().rule(associate.id ? Number(associate.id) : null, 'new_client_target');
  if (b !== null && parseInt(b, 10) > 0) return [parseInt(b, 10), 'brand'];
  return [await companyTarget(), 'company'];
}

/** PHP date('Y-m-d', strtotime("$d +N months")): the day overflows into the next month like PHP. */
function addMonths(date, months) {
  const [y, m, d] = ymd(date).split('-').map(Number);
  return new Date(Date.UTC(y, m - 1 + months, d)).toISOString().slice(0, 10);
}

/** The associate's ladder as ordered steps with their level, lowest first. */
async function steps(associate) {
  const out = [];
  for (const s of await commission().ladderFor(associate)) {
    out.push({ from: Number(s.from_order), to: s.to_order === null || s.to_order === '' || s.to_order === undefined ? null : Number(s.to_order),
      level: await pricingRepository.findLevel(Number(s.level_id)) });
  }
  return out.sort((a, b) => a.from - b.from);
}

/** The dates (buyer PO date of the first order) of the associate's new clients, oldest first. */
async function newClientDates(associateId) {
  const seen = new Set();
  const dates = [];
  for (const r of await rules().history(associateId)) {
    const c = Number(r.client_id);
    if (seen.has(c)) continue;
    seen.add(c); // the client's first order decides; it counts once its step moment is reached
    if (r.status !== 'not_yet') dates.push(ymd(r.po_date));
  }
  return dates.sort();
}

/** The new-clients rule as pure dates (unit-tested on both stacks); see the PHP twin. */
function simulate(top, reachedOn, datesIn, target, todayStr) {
  const dates = [...datesIn].sort();
  const countIn = (from, to) => dates.filter((d) => d >= from && d < to).length;
  let band = top;
  let ys = reachedOn;
  const events = [{ date: reachedOn, band: top, text: 'reached the top rate' }];
  let ended = null;
  for (let guard = 0; guard < 200; guard += 1) {
    const ye = addMonths(ys, 12);
    if (band < top) {
      // After a slip: up one step as soon as the target is reached within this year.
      const inYear = dates.filter((d) => d >= ys && d < ye && d <= todayStr);
      if (inYear.length >= target) {
        const hit = inYear[target - 1];
        band += 1;
        events.push({ date: hit, band, text: `${target} new clients — up one step` });
        ys = hit;
        continue;
      }
    }
    if (ye > todayStr) break;
    const n = countIn(ys, ye);
    if (n >= target) {
      events.push({ date: ye, band, text: `${n} new clients — rate kept` });
    } else if (n >= 1) {
      if (band > 0) {
        band -= 1;
        events.push({ date: ye, band, text: `${n} new client${n === 1 ? '' : 's'} — down one step` });
      } else {
        events.push({ date: ye, band, text: `${n} new client${n === 1 ? '' : 's'} — stays at the lowest step` });
      }
    } else if (band > 0) {
      band = 0;
      events.push({ date: ye, band, text: 'no new client — to the lowest step' });
    } else {
      ended = ye;
      events.push({ date: ye, band, text: 'no new client at the lowest step — the agreement ends' });
      break;
    }
    ys = ye;
  }
  return { band, year_start: ys, ended_on: ended, events, dates };
}

/** Where the associate stands, or null for a fixed-% associate / an empty ladder. */
async function status(associate, todayIn = null) {
  const t = ymd(todayIn || today());
  const id = Number(associate.id || 0);
  if (!id || !['ladder', 'own_ladder'].includes(associate.commission_mode || 'ladder')) return null; // D-450: not fixed % or Option 2
  const st = await steps(associate);
  if (!st.length) return null;
  const top = st.length - 1;
  const topFrom = st[top].from;
  const [target, targetFrom] = await targetFor(associate);
  let reachedOn = null;
  for (const r of await rules().history(id)) {
    if (r.status === 'counted' && Number(r.step) === topFrom) { reachedOn = ymd(r.po_date); break; }
  }
  const base = { steps: st, top_index: top, top_from: topFrom, target, target_from: targetFrom, reached_on: reachedOn, band_index: top,
    year_start: null, year_end: null, count: 0, ended_on: null, events: [], today: t };
  if (reachedOn === null || reachedOn > t) return { ...base, reached: false };
  const sim = simulate(top, reachedOn, await newClientDates(id), target, t);
  const ye = addMonths(sim.year_start, 12);
  return { ...base, reached: true, band_index: sim.band, year_start: sim.year_start, year_end: ye,
    count: sim.ended_on === null ? sim.dates.filter((d) => d >= sim.year_start && d < ye).length : 0, ended_on: sim.ended_on, events: sim.events };
}

/** The level an order of this associate earns now, given the ladder level his order count reaches (null = ended). */
async function applyTo(associate, ladderLevel, todayIn = null) {
  const st = await status(associate, todayIn);
  if (!st || !st.reached || !ladderLevel) return ladderLevel;
  if (st.ended_on !== null) return null; // the agreement ended: no commission on new orders
  const topLevel = st.steps[st.top_index].level;
  if (!topLevel || Number(ladderLevel.id || 0) !== Number(topLevel.id ?? -1) || st.band_index === st.top_index) return ladderLevel;
  return st.steps[st.band_index].level;
}

function rate(level) {
  return level ? commission().rateLabel(level) : '—';
}

/** What the screens show (rates as labels), or null; the PHP views work the same out of status(). */
async function viewModel(associate, todayIn = null) {
  const st = await status(associate, todayIn);
  if (!st) return null;
  const lvl = (i) => rate(st.steps[i].level);
  return {
    reached: st.reached, top_rate: lvl(st.top_index), top_from: st.top_from, now_rate: lvl(st.band_index), slipped: st.band_index < st.top_index,
    count: st.count, target: st.target, target_from: st.target_from, more: Math.max(0, st.target - st.count),
    reached_on: st.reached_on, year_end: st.year_end, ended_on: st.ended_on,
    events: st.events.map((e) => ({ date: e.date, text: e.text, rate: lvl(e.band) })),
  };
}

/**
 * Daily job: records each associate's step, tells the people with "Manage associate rules" (and the associate) of a
 * change and reminds an associate whose year ends within the reminder months while short of the target.
 */
async function runDaily(todayIn = null) {
  const t = ymd(todayIn || today());
  const rows = await db.query("SELECT * FROM associates WHERE status = 'active' AND commission_mode IN ('ladder','own_ladder')");
  const remindMonths = await reminderMonths();
  let sent = 0;
  for (const a of rows) {
    const st = await status(a, t);
    if (!st || !st.reached) continue;
    const state = st.ended_on !== null ? 'ended' : (st.band_index < st.top_index ? 'slipped' : 'top');
    const level = st.steps[st.band_index].level;
    const pct = level && (level.kind || 'pct') === 'pct' ? Number(level.value).toFixed(2) : null;
    const storedPct = a.top_rate_band_pct === null || a.top_rate_band_pct === undefined ? null : Number(a.top_rate_band_pct).toFixed(2);
    if (String(a.top_rate_state || '') !== state || storedPct !== pct) {
      await db.execute('UPDATE associates SET top_rate_state = :s, top_rate_band_pct = :p, top_rate_checked_on = :d WHERE id = :id',
        { s: state, p: pct, d: t, id: Number(a.id) });
      if (a.top_rate_state) { // not the first record
        const last = st.events[st.events.length - 1];
        const text = state === 'ended'
          ? `Associate ${a.name}: no new client in a year at the lowest step — the agreement ends on ${st.ended_on} (D-442).`
          : `Associate ${a.name}: commission rate now ${rate(level)} (${last.text}, D-442).`;
        for (const uid of await require('../repositories/permissionRepository').usersWithPermission(rules().MANAGE_PERMISSION)) {
          await require('../repositories/notificationRepository').create(Number(uid), null, 'associate_rate_changed', null, text);
        }
        await require('./associateService').notify(a, 'rate_changed', state === 'ended'
          ? `No new client in a year at the lowest step: your agreement ends on ${st.ended_on}. Orders whose proforma invoice is issued after that day earn no commission.`
          : `Your commission rate is now ${rate(level)} (${last.text}).`);
        sent += 1;
      }
    }
    const remindFrom = addMonths(st.year_end, -remindMonths);
    if (state !== 'ended' && remindMonths > 0 && t >= remindFrom && st.count < st.target && ymd(a.top_rate_reminded_for) !== st.year_end) {
      await db.execute('UPDATE associates SET top_rate_reminded_for = :y WHERE id = :id', { y: st.year_end, id: Number(a.id) });
      await require('./associateService').notify(a, 'new_client_reminder', `New clients this year: ${st.count} of ${st.target} — by ${st.year_end}`
        + `. With fewer, your rate goes down one step; bring ${st.target - st.count} more to keep it.`);
      sent += 1;
    }
  }
  return sent;
}

module.exports = {
  DEFAULT_TARGET, DEFAULT_REMINDER_MONTHS, DEFAULT_MAX_PCT,
  companyTarget, reminderMonths, maxPct, targetFor, addMonths, steps, newClientDates, simulate, status, applyTo, rate, viewModel, runDaily,
};
