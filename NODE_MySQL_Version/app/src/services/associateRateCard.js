'use strict';

/**
 * Owner decisions D-450 and D-454 (3 Dec 2026): associate commission Option 2, the "per-client rate card".
 * Port of PHP App\Services\AssociateRateCard — same rules, same texts (see that file for the full description).
 *  - First order → first-order %, later orders → repeat %, for the earning period counted from the first order's PI.
 *  - Each agreement period has its rate card; a client is given (copied) the card of the period he was registered in.
 *  - Three levels: associate (his periods) → brand → company. Agreements renew automatically (D-454) with two notices.
 *  - Ended for cause (associates.ended_for_cause_on): nothing earns from that day.
 * Highest % and the minimum order are company policy: never shown to the associate (D-452).
 */
const db = require('../config/db');
const incentiveRepository = require('../repositories/incentiveRepository');

const MODE = 'rate_card';
const MODES = { rate_card: 'Option 2 — per-client rate card', ladder: 'Option 1 — ladder' };
const DEFAULTS = { rc_first_pct: '3.00', rc_repeat_pct: '2.00', rc_earning_months: '36', rc_agreement_months: '12', rc_max_pct: '5.00', rc_min_order_inr: '0', associate_default_mode: 'rate_card' };
const FIELDS = {
  rc_first_pct: ["Commission on a client's first order (%)", 0, null, 'pct'],
  rc_repeat_pct: ["Commission on a client's repeat orders (%)", 0, null, 'pct'],
  rc_earning_months: ['How long a client earns commission (months)', 1, 120, 'int'],
  rc_agreement_months: ['Length of one agreement (months)', 1, 60, 'int'],
};

const brands = () => require('./associateBrands');
const todayIst = () => require('../helpers/dbDateTime').todayIst();
const ymd = (v) => {
  if (!v) return '';
  if (v instanceof Date) {
    const p = (n) => String(n).padStart(2, '0');
    return `${v.getFullYear()}-${p(v.getMonth() + 1)}-${p(v.getDate())}`;
  }
  return String(v).slice(0, 10);
};

function isRateCard(associate) {
  return !!associate && String(associate.commission_mode || '') === MODE;
}

async function company() {
  return { ...DEFAULTS, ...(await incentiveRepository.settings()) };
}

async function maxPct() {
  const v = Number((await company()).rc_max_pct);
  return v > 0 ? v : 5;
}

async function defaultMode(brandId = null) {
  if (brandId) {
    const own = (await brands().settings(Number(brandId))).default_mode;
    if (own && MODES[String(own)]) return String(own);
  }
  const c = String((await company()).associate_default_mode);
  return MODES[c] ? c : 'rate_card';
}

async function value(associate, key) {
  const brand = associate ? await brands().forAssociate(associate) : null;
  if (brand) {
    const own = (await brands().settings(Number(brand.id)))[key];
    if (own !== null && own !== undefined && own !== '') return String(own);
  }
  return String((await company())[key]);
}

async function minOrderInr(associate) {
  return Math.max(0, Number(await value(associate, 'rc_min_order_inr')) || 0);
}

async function defaultCard(associate) {
  return { first_pct: Number(await value(associate, 'rc_first_pct')), repeat_pct: Number(await value(associate, 'rc_repeat_pct')),
    earning_months: parseInt(await value(associate, 'rc_earning_months'), 10), agreement_months: parseInt(await value(associate, 'rc_agreement_months'), 10) };
}

/**
 * D-493 (owner 4 Dec 2026, mockup 2): the Option 2 rows of a product's Associates table — the company rate card at the
 * same lowest and quote price as the ladder (D-440), and what we keep / pay from our margin against the included %.
 * Port of AssociateRateCard::productRows.
 */
async function productRows(levels, includedPct) {
  if (!levels || !levels.length || includedPct === null || includedPct === undefined) return [];
  const card = await defaultCard(null);
  const r2 = (v) => require('../helpers/money').phpRound(v, 2);
  return [['first order of a client', card.first_pct], [`repeat orders (within ${card.earning_months} months)`, card.repeat_pct]].map(([label, p]) => ({
    label, pct: Number(p), floor: Number(levels[0].floor), quote: Number(levels[0].quote),
    keep: Math.max(0, r2(Number(includedPct) - Number(p))), paid: Math.max(0, r2(Number(p) - Number(includedPct))) }));
}

/**
 * D-494 (owner 4 Dec 2026): every level of Option 2 in one place for the "Option 2 — rate cards" tab. Internal (D-452).
 * Port of AssociateRateCard::overview (same rows).
 */
async function overview(today = null) {
  const n = new Date();
  const t = today ? String(today).slice(0, 10) : `${n.getFullYear()}-${String(n.getMonth() + 1).padStart(2, '0')}-${String(n.getDate()).padStart(2, '0')}`;
  const co = await company();
  const keys = { rc_first_pct: 'first', rc_repeat_pct: 'repeat', rc_earning_months: 'earning', rc_agreement_months: 'agreement' };
  const comp = { first: Number(co.rc_first_pct), repeat: Number(co.rc_repeat_pct), earning: parseInt(co.rc_earning_months, 10),
    agreement: parseInt(co.rc_agreement_months, 10), min_order_inr: Number(co.rc_min_order_inr), default_mode: String(co.associate_default_mode) };
  const brandList = [];
  for (const b of await require('../repositories/associateBrandRepository').allUnscoped()) {
    const s = await brands().settings(Number(b.id));
    const row = { id: Number(b.id), name: String(b.name) };
    for (const [k, short] of Object.entries(keys)) {
      const own = s[k] !== null && s[k] !== undefined && String(s[k]) !== '';
      row[short] = own ? (k.endsWith('_pct') ? Number(s[k]) : parseInt(s[k], 10)) : comp[short];
      row[`${short}_own`] = own;
    }
    brandList.push(row);
  }
  const ymd = (v) => (v instanceof Date ? `${v.getFullYear()}-${String(v.getMonth() + 1).padStart(2, '0')}-${String(v.getDate()).padStart(2, '0')}` : String(v || '').slice(0, 10));
  const associates = [];
  for (const a of await require('../repositories/associateRepository').all()) {
    if (!isRateCard(a)) continue;
    const clients = await clientsOf(a); // also brings the agreement periods up to date (as the associate's page does)
    let current = null; let next = null;
    for (const p of await periods(Number(a.id))) {
      const s = ymd(p.starts_on); const e = ymd(p.ends_on);
      if (s <= t && t <= e) current = p; else if (s > t && next === null) next = p;
    }
    const groups = {};
    for (const c of clients) { const label = `${pct(c.first_pct)} / ${pct(c.repeat_pct)}`; groups[label] = (groups[label] || 0) + 1; }
    const brand = await brands().forAssociate(a);
    const short = require('../helpers/dates').short;
    const card = (p) => (p ? { first: Number(p.first_pct), repeat: Number(p.repeat_pct), starts_on: ymd(p.starts_on), ends_on: ymd(p.ends_on), auto: String(p.source || '') === 'auto',
      rates: `${pct(p.first_pct)} / ${pct(p.repeat_pct)}`, period: `${short(ymd(p.starts_on))} – ${short(ymd(p.ends_on))}` } : null);
    associates.push({ id: Number(a.id), name: String(a.name), brand: String((brand && brand.name) || ''), status: String(a.status || ''), current: card(current), next: card(next), clients: groups });
  }
  return { company: comp, brands: brandList, associates };
}

function pct(v) {
  return `${String(Number(v).toFixed(2)).replace(/\.?0+$/, '')}%`;
}

async function validateCard(first, repeat, earning, agreement) {
  const max = await maxPct();
  for (const [v, label] of [[first, FIELDS.rc_first_pct[0]], [repeat, FIELDS.rc_repeat_pct[0]]]) {
    if (!/^\d+(\.\d{1,2})?$/.test(String(v ?? '').trim()) || Number(v) > max + 1e-9) return `${label}: enter 0 to ${pct(max)} with at most 2 decimals.`;
  }
  const int = (v) => /^\d+$/.test(String(v ?? '').trim()) ? parseInt(String(v).trim(), 10) : NaN;
  const e = int(earning);
  if (!(e >= 1 && e <= 120)) return `${FIELDS.rc_earning_months[0]}: enter 1 to 120 months.`;
  const g = int(agreement);
  if (!(g >= 1 && g <= 60)) return `${FIELDS.rc_agreement_months[0]}: enter 1 to 60 months.`;
  return null;
}

/** $date plus (or minus) whole months, kept inside the month: 31 Jan + 1 month = 28/29 Feb (never 3 Mar). */
function addMonths(date, months) {
  const [y, m, d] = ymd(date).split('-').map(Number);
  const total = y * 12 + (m - 1) + months;
  const ny = Math.floor(total / 12);
  const nm = (total % 12) + 1;
  const last = new Date(Date.UTC(ny, nm, 0)).getUTCDate();
  const p = (n) => String(n).padStart(2, '0');
  return `${String(ny).padStart(4, '0')}-${p(nm)}-${p(Math.min(d, last))}`;
}

function addDays(date, n) {
  const [y, m, d] = ymd(date).split('-').map(Number);
  const t = new Date(Date.UTC(y, m - 1, d + n));
  const p = (x) => String(x).padStart(2, '0');
  return `${t.getUTCFullYear()}-${p(t.getUTCMonth() + 1)}-${p(t.getUTCDate())}`;
}
const dayBefore = (date) => addDays(date, -1);

/** Whole months from start to the day after end (12 for 1 Jan – 31 Dec). Same as PHP DateTime::diff. */
function monthsBetween(start, end) {
  const [sy, sm, sd] = ymd(start).split('-').map(Number);
  const [ey, em, ed] = addDays(end, 1).split('-').map(Number);
  let months = (ey - sy) * 12 + (em - sm);
  let days = ed - sd;
  if (days < 0) {
    months -= 1;
    days += new Date(Date.UTC(ey, em - 1, 0)).getUTCDate();
  }
  return Math.max(1, months + (days > 15 ? 1 : 0));
}

const NICE = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
function niceDate(date) {
  const s = ymd(date);
  if (!s) return '';
  const [y, m, d] = s.split('-').map(Number);
  return `${String(d).padStart(2, '0')} ${NICE[m - 1]} ${y}`;
}

function sentence(text) {
  const t = String(text || '').trim();
  return t !== '' && !/[.!?]$/.test(t) ? `${t}.` : t;
}

function cardText(first, repeat, months) {
  return `${pct(first)} first order, ${pct(repeat)} repeat orders, ${months} months`;
}

// ------------------------------------------------------------------ agreement periods

async function periods(associateId) {
  return (await db.query('SELECT * FROM associate_agreement_periods WHERE associate_id = :a ORDER BY period_no', { a: associateId }))
    .map((p) => ({ ...p, starts_on: ymd(p.starts_on), ends_on: ymd(p.ends_on) }));
}

function firstStart(associate) {
  return ymd(associate.agreement_signed_on) || ymd(associate.created_at) || todayIst();
}

async function ensurePeriods(associate, today = null) {
  today = ymd(today || todayIst());
  const id = Number(associate.id);
  let list = await periods(id);
  if (list.length === 0) {
    const c = await defaultCard(associate);
    const start = firstStart(associate);
    await db.execute(`INSERT INTO associate_agreement_periods (associate_id, period_no, starts_on, ends_on, first_pct, repeat_pct, earning_months, source, reason)
                      VALUES (:a, 1, :s, :e, :f, :r, :m, 'set', :why)`,
    { a: id, s: start, e: dayBefore(addMonths(start, c.agreement_months)), f: c.first_pct, r: c.repeat_pct, m: c.earning_months, why: 'First agreement — default rates' });
    list = await periods(id);
  }
  let guard = 0;
  while (list[list.length - 1].ends_on < today && guard++ < 200) {
    const last = list[list.length - 1];
    const start = addDays(last.ends_on, 1);
    const len = monthsBetween(last.starts_on, last.ends_on);
    await db.execute(`INSERT INTO associate_agreement_periods (associate_id, period_no, starts_on, ends_on, first_pct, repeat_pct, earning_months, source, reason)
                      VALUES (:a, :n, :s, :e, :f, :r, :m, 'auto', :why)`,
    { a: id, n: Number(last.period_no) + 1, s: start, e: dayBefore(addMonths(start, len)), f: last.first_pct, r: last.repeat_pct, m: last.earning_months,
      why: 'Renewed automatically on the same rates (D-454)' });
    list = await periods(id);
  }
  return list;
}

async function periodOn(associate, date) {
  const d = ymd(date);
  const t = todayIst();
  const list = await ensurePeriods(associate, d > t ? d : t);
  let found = list[0] || null;
  for (const p of list) if (p.starts_on <= d) found = p;
  return found;
}

async function currentPeriod(associate, today = null) {
  return periodOn(associate, ymd(today || todayIst()));
}

async function setNextPeriod(associate, startsOn, months, first, repeat, earning, reason, userId) {
  const err = await validateCard(String(first), String(repeat), String(earning), String(months));
  if (err) return err;
  const why = String(reason || '');
  if ([...why.trim()].length < 10 || [...why].length > 300) return 'Give the reason (10 to 300 characters) — it is kept in the Audit Log.';
  if (!/^\d{4}-\d{2}-\d{2}$/.test(String(startsOn || ''))) return 'Enter the date the next agreement starts.';
  const list = await ensurePeriods(associate);
  const last = list[list.length - 1];
  if (startsOn < last.starts_on) return `The next agreement cannot start before the current one (${last.starts_on}).`;
  let no;
  await db.transaction(async (conn) => {
    if (startsOn === last.starts_on) {
      await conn.execute('UPDATE associate_agreement_periods SET first_pct = :f, repeat_pct = :r, earning_months = :m, ends_on = :e, source = :src, reason = :why, set_by = :u WHERE id = :id',
        { f: first, r: repeat, m: earning, e: dayBefore(addMonths(startsOn, months)), src: 'set', why, u: userId, id: last.id });
      no = Number(last.period_no);
    } else {
      await conn.execute('UPDATE associate_agreement_periods SET ends_on = :e WHERE id = :id', { e: dayBefore(startsOn), id: last.id });
      no = Number(last.period_no) + 1;
      await conn.execute(`INSERT INTO associate_agreement_periods (associate_id, period_no, starts_on, ends_on, first_pct, repeat_pct, earning_months, source, reason, set_by)
                          VALUES (:a, :n, :s, :e, :f, :r, :m, 'set', :why, :u)`,
      { a: Number(associate.id), n: no, s: startsOn, e: dayBefore(addMonths(startsOn, months)), f: first, r: repeat, m: earning, why, u: userId });
    }
  });
  await require('../repositories/auditLogRepository').log(userId, 'ASSOCIATE_RATE_CARD_SET', 'associates', Number(associate.id), `agreement_${no}`,
    cardText(last.first_pct, last.repeat_pct, Number(last.earning_months)), `from ${startsOn}: ${cardText(first, repeat, earning)}, ${months} months`, why);
  return null;
}

// ------------------------------------------------------------------ clients

const rowOf = (r) => (r ? { ...r, first_order_on: r.first_order_on ? ymd(r.first_order_on) : null, earns_until: r.earns_until ? ymd(r.earns_until) : null } : null);

async function clientRates(clientId, associate = null) {
  const row = rowOf(await db.queryOne('SELECT * FROM associate_client_rates WHERE client_id = :c', { c: clientId }));
  const client = await require('../repositories/clientRepository').find(Number(clientId));
  if (!client || !client.associate_id) return row;
  if (row && Number(row.associate_id) === Number(client.associate_id)) return row;
  const a = associate || await require('../repositories/associateRepository').find(Number(client.associate_id));
  if (!a || !isRateCard(a)) return row;
  return stampClient(clientId, a, ymd(client.associate_registered_on) || todayIst());
}

async function stampClient(clientId, associate, registeredOn) {
  if (!isRateCard(associate)) return null;
  const p = await periodOn(associate, ymd(registeredOn));
  if (!p) return null;
  await db.execute(`INSERT INTO associate_client_rates (client_id, associate_id, period_id, first_pct, repeat_pct, earning_months, status)
                    VALUES (:c, :a, :p, :f, :r, :m, 'active')
                    ON DUPLICATE KEY UPDATE associate_id = VALUES(associate_id), period_id = VALUES(period_id), first_pct = VALUES(first_pct), repeat_pct = VALUES(repeat_pct),
                      earning_months = VALUES(earning_months), first_order_id = NULL, first_order_on = NULL, earns_until = NULL, status = 'active', reason = NULL,
                      changed_by = NULL, changed_at = NULL`,
  { c: clientId, a: Number(associate.id), p: Number(p.id), f: p.first_pct, r: p.repeat_pct, m: p.earning_months });
  return rowOf(await db.queryOne('SELECT * FROM associate_client_rates WHERE client_id = :c', { c: clientId }));
}

const gone = (o) => !o || ['cancelled', 'lost'].includes(String(o.status || ''));

async function firstOrder(rates) {
  if (rates && rates.first_order_id) {
    const o = await require('../repositories/orderRepository').find(Number(rates.first_order_id));
    if (!gone(o)) return o;
  }
  return null;
}

async function rateForOrder(associate, order, onDate = null) {
  onDate = ymd(onDate || todayIst());
  if (associate.ended_for_cause_on && onDate >= ymd(associate.ended_for_cause_on)) return { pct: null, why: 'agreement ended for cause' };
  const rates = order.client_id ? await clientRates(Number(order.client_id), associate) : null;
  if (!rates || Number(rates.associate_id) !== Number(associate.id)) return { pct: null, why: 'not their client' };
  if (String(rates.status) === 'removed') return { pct: null, why: 'client removed' };
  const first = await firstOrder(rates);
  if (!first || (order.id && Number(first.id) === Number(order.id))) {
    return { pct: Number(rates.first_pct), kind: 'first', earns_until: first ? rates.earns_until : null };
  }
  const until = rates.earns_until || '';
  if (until !== '' && onDate > until) return { pct: null, why: `earning period ended on ${until}` };
  return { pct: Number(rates.repeat_pct), kind: 'repeat', earns_until: until || null };
}

function level(p, kind) {
  return { id: null, name: kind === 'first' ? "Client's first order" : 'Repeat order', kind: 'pct', value: Number(p) };
}

async function levelFor(associate, orderId) {
  if (orderId === null || orderId === undefined) {
    const p = await currentPeriod(associate);
    return p ? level(p.first_pct, 'first') : null;
  }
  const order = await require('../repositories/orderRepository').find(Number(orderId));
  if (!order) return null;
  const on = order.associate_level_fixed_at ? ymd(order.associate_level_fixed_at) : todayIst();
  const r = await rateForOrder(associate, order, on);
  return r.pct !== null ? level(r.pct, r.kind) : null;
}

async function recordAtPi(associate, order, piDate) {
  const rates = order.client_id ? await clientRates(Number(order.client_id), associate) : null;
  if (!rates || (await firstOrder(rates))) return;
  const until = dayBefore(addMonths(piDate, Number(rates.earning_months)));
  await db.execute('UPDATE associate_client_rates SET first_order_id = :o, first_order_on = :d, earns_until = :u WHERE client_id = :c',
    { o: Number(order.id), d: ymd(piDate), u: until, c: Number(order.client_id) });
}

async function changeClient(clientId, action, first, repeat, earnsUntil, reason, userId) {
  const rates = await clientRates(clientId);
  if (!rates) return 'This client has no rates with an associate.';
  const why = String(reason || '').trim();
  if ([...why].length < 10 || [...why].length > 300) return 'Give the reason (10 to 300 characters) — the associate is told and it is kept in the Audit Log.';
  const a = await require('../repositories/associateRepository').find(Number(rates.associate_id));
  const client = await require('../repositories/clientRepository').find(Number(clientId));
  const name = String((client && client.company_legal_name) || 'the client');
  const audit = require('../repositories/auditLogRepository');
  const notify = (ev, msg) => require('./associateService').notify(a, ev, msg, Number(clientId));
  const old = cardText(rates.first_pct, rates.repeat_pct, Number(rates.earning_months)) + (rates.earns_until ? `, until ${rates.earns_until}` : '');
  if (action === 'remove') {
    await db.execute("UPDATE associate_client_rates SET status = 'removed', reason = :w, changed_by = :u, changed_at = NOW() WHERE client_id = :c", { w: why, u: userId, c: clientId });
    await audit.log(userId, 'ASSOCIATE_CLIENT_REMOVED', 'clients', Number(clientId), 'associate_id', String(rates.associate_id), null, why);
    if (a) await notify('client_removed', `${name} is no longer your client from today. Reason: ${sentence(why)} Orders whose proforma invoice was already sent keep their commission.`);
    return null;
  }
  const max = await maxPct();
  for (const v of [first, repeat]) {
    if (!/^\d+(\.\d{1,2})?$/.test(String(v ?? '').trim()) || Number(v) > max + 1e-9) return `Enter each rate as 0 to ${pct(max)} with at most 2 decimals.`;
  }
  const eu = String(earnsUntil || '').trim();
  if (eu !== '' && !/^\d{4}-\d{2}-\d{2}$/.test(eu)) return 'Enter the last day this client earns as a date.';
  const until = eu || rates.earns_until;
  await db.execute('UPDATE associate_client_rates SET first_pct = :f, repeat_pct = :r, earns_until = :e, reason = :w, changed_by = :u, changed_at = NOW() WHERE client_id = :c',
    { f: Number(first), r: Number(repeat), e: until || null, w: why, u: userId, c: clientId });
  const neu = cardText(Number(first), Number(repeat), Number(rates.earning_months)) + (until ? `, until ${until}` : '');
  await audit.log(userId, 'ASSOCIATE_CLIENT_RATES_CHANGED', 'clients', Number(clientId), 'associate_client_rates', old, neu, why);
  if (a) {
    await notify('client_rates_changed', `Your rates for ${name} from today: ${pct(Number(first))} on the first order, ${pct(Number(repeat))} on repeat orders`
      + (until ? `, until ${niceDate(until)}` : '') + `. Reason: ${sentence(why)}`);
  }
  return null;
}

async function clientsOf(associate) {
  const rows = await db.query('SELECT id FROM clients WHERE associate_id = :a ORDER BY associate_registered_on, id', { a: Number(associate.id) });
  const byId = {};
  for (const p of await ensurePeriods(associate)) byId[Number(p.id)] = Number(p.period_no);
  const out = [];
  for (const { id } of rows) {
    const r = await clientRates(Number(id), associate);
    if (!r) continue;
    const c = await require('../repositories/clientRepository').find(Number(id));
    const first = await firstOrder(r);
    out.push({ ...r, client_name: String((c && c.company_legal_name) || ''), registered_on: ymd(c && c.associate_registered_on),
      agreement_no: byId[Number(r.period_id || 0)] ?? null, has_first: !!first });
  }
  return out;
}

// ------------------------------------------------------------------ daily job (D-454)

async function runDaily(today = null) {
  today = ymd(today || todayIst());
  let sent = 0;
  const rows = await db.query("SELECT * FROM associates WHERE status = 'active' AND commission_mode = 'rate_card' AND ended_for_cause_on IS NULL");
  const managers = await require('../repositories/permissionRepository').usersWithPermission(require('./associateRules').MANAGE_PERMISSION);
  const notifyAssociate = (a, ev, msg) => require('./associateService').notify(a, ev, msg);
  const notifyStaff = async (type, msg) => {
    for (const uid of managers) await require('../repositories/notificationRepository').create(Number(uid), null, type, null, msg);
  };
  for (const a of rows) {
    const list = await ensurePeriods(a, today);
    for (const p of list) {
      if (Number(p.period_no) > 1 && p.starts_on <= today && p.renewed_notice_at === null) {
        await db.execute('UPDATE associate_agreement_periods SET renewed_notice_at = NOW() WHERE id = :id', { id: p.id });
        await notifyAssociate(a, 'agreement_renewed', `Your agreement has been renewed until ${niceDate(p.ends_on)}. For clients you register from ${niceDate(p.starts_on)}: `
          + `${pct(p.first_pct)} on the first order, ${pct(p.repeat_pct)} on repeat orders, for ${Number(p.earning_months)} months.`);
        await notifyStaff('associate_agreement_renewed', `Associate ${a.name}'s agreement renewed (${p.source === 'auto' ? 'same rates' : 'rates set'}).`);
        sent++;
      }
    }
    const last = list[list.length - 1];
    if (today >= addMonths(last.ends_on, -1) && today <= last.ends_on && last.reminded_at === null) {
      await db.execute('UPDATE associate_agreement_periods SET reminded_at = NOW() WHERE id = :id', { id: last.id });
      const renews = addDays(last.ends_on, 1);
      await notifyAssociate(a, 'agreement_renews_soon', `Your agreement renews on ${niceDate(renews)}. All your clients keep their rates and earning periods.`);
      await notifyStaff('associate_agreement_review', `Review ${a.name}'s rates for the next agreement (renews on ${niceDate(renews)}).`);
      sent++;
    }
  }
  return sent;
}

/**
 * D-450 / D-454: what views/associates/_rate_card.njk shows (the PHP twin computes the same inside _rate_card.php):
 * agreements with their client counts, the next agreement's suggested values, and the clients with their rates.
 */
async function viewModel(associate) {
  const list = await ensurePeriods(associate);
  const current = await currentPeriod(associate);
  const clients = await clientsOf(associate);
  const today = todayIst();
  const soon = addMonths(today, 2);
  const count = {};
  for (const c of clients) count[Number(c.period_id || 0)] = (count[Number(c.period_id || 0)] || 0) + 1;
  const max = await maxPct();
  const last = list.length ? list[list.length - 1] : null;
  const groups = Object.keys(count).length > 1
    ? list.map((p) => (count[Number(p.id)] ? `${count[Number(p.id)]} at ${pct(p.first_pct)} / ${pct(p.repeat_pct)}` : '')).join(', ')
    : null;
  return {
    max, maxText: pct(max), groups, groupCount: Object.keys(count).length,
    periods: list.map((p) => ({ ...p, isCurrent: !!current && Number(p.id) === Number(current.id), firstText: pct(p.first_pct), repeatText: pct(p.repeat_pct),
      clients: count[Number(p.id)] || 0 })),
    last: last ? { ...last, firstNum: String(Number(last.first_pct)), repeatNum: String(Number(last.repeat_pct)), firstText: pct(last.first_pct), repeatText: pct(last.repeat_pct),
      nextStart: addDays(last.ends_on, 1), months: monthsBetween(last.starts_on, last.ends_on) } : null,
    clients: clients.map((c) => {
      const ends = ymd(c.earns_until);
      let state = 'earning';
      if (String(c.status) === 'removed') state = 'removed';
      else if (!c.has_first) state = 'waiting';
      else if (ends !== '' && ends < today) state = 'ended';
      else if (ends !== '' && ends <= soon) state = 'soon';
      return { ...c, ends, state, first_order_on: ymd(c.first_order_on), firstText: pct(c.first_pct), repeatText: pct(c.repeat_pct),
        firstNum: String(Number(c.first_pct)), repeatNum: String(Number(c.repeat_pct)) };
    }),
  };
}

module.exports = {
  viewModel,
  MODE, MODES, DEFAULTS, FIELDS, isRateCard, maxPct, defaultMode, value, minOrderInr, defaultCard, productRows, overview, validateCard, pct, addMonths, addDays, monthsBetween,
  niceDate, sentence, cardText, periods, firstStart, ensurePeriods, periodOn, currentPeriod, setNextPeriod, clientRates, stampClient, firstOrder, rateForOrder,
  level, levelFor, recordAtPi, changeClient, clientsOf, runDaily,
};
