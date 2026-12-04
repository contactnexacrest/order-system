'use strict';

/**
 * Owner decision D-441 (27 Nov / 2 Dec 2026): prices by destination market.
 *
 *  - Markets: Premium +10 / Standard 0 / Gulf −5 / Value −10 (company, Pricing › Destination markets). Each market may
 *    have its own margin % (empty = the Standard margin). A category (a sub-category follows its main category, D-435)
 *    and a product may set their own % and margin; the most specific wins, empty = the level above.
 *  - The price a market uses: the Standard price × (1 + market %), but never below THAT market's minimum price
 *    = cost ÷ (1 − the market's margin). Nobody goes below it (D-245); no market margin below the lowest margin allowed.
 *  - A country's market: destination_countries (World Bank FY2027 groups + the owner's lists); an unknown country = Standard.
 * Port of PHP App\Services\DestinationMarkets (same steps, same rounding). Read fresh on every call (no cache across requests).
 */
const db = require('../config/db');
const pricingRepository = require('../repositories/pricingRepository');
const { round2 } = require('./pricingEngine');

const STANDARD = 'standard';

/** code => row, highest first (Premium, Standard, Gulf, Value). */
async function markets() {
  const out = {};
  for (const r of await db.query('SELECT * FROM destination_markets ORDER BY sort_order DESC')) out[String(r.code)] = r;
  return out;
}

async function name(code) {
  return String(((await markets())[code || ''] || {}).name || 'Standard');
}

/** The market of a country of destination (the app's country name); unknown or empty = Standard. */
async function forCountry(country) {
  const c = String(country ?? '').trim();
  if (c === '') return STANDARD;
  const row = await db.queryOne('SELECT market FROM destination_countries WHERE LOWER(country) = LOWER(:c)', { c });
  const m = row ? String(row.market) : STANDARD;
  return (await markets())[m] ? m : STANDARD;
}

/** D-443: whether Value prices for this country need secure payment terms (destination_countries.secure_terms). */
async function needsSecureTerms(country) {
  const c = String(country ?? '').trim();
  if (c === '') return false;
  return !!(await db.queryOne('SELECT 1 AS x FROM destination_countries WHERE LOWER(country) = LOWER(:c) AND secure_terms = 1', { c }));
}

/** D-443: secure payment terms — an LC, or the balance paid before shipment. */
function secureTerms(order) {
  return String(order.payment_method ?? '') === 'LC' || String(order.balance_trigger_option ?? '') === 'A_BEFORE_SHIPMENT';
}

/**
 * D-443 (2 Dec 2026): Value prices for a country ticked "secure terms" only on secure payment terms. Returns the note
 * to show when the order must stay on Standard prices (no Value price, no switch to Value), else null.
 */
async function valueHold(order) {
  const country = String(order.country_of_destination ?? '').trim();
  if (!(await needsSecureTerms(country)) || secureTerms(order)) return null;
  return `Value prices for ${country} need secure payment terms — an LC, or the balance paid before shipment (D-443). This order's payment terms are not, so its lines are priced as Standard. To use Value prices, change the payment terms with a Payment Terms Amendment (balance before shipment, or an LC).`;
}

/** The lowest margin any market may have (MD), default 5 %. */
async function lowestMargin() {
  const v = (await pricingRepository.settings()).market_lowest_margin_pct;
  return v === undefined || v === null || v === '' ? 5 : Number(v);
}

/** Whether quotations offer a market drop-down (off = the Standard price only). */
async function quoteChoice() {
  return String((await pricingRepository.settings()).market_quote_choice ?? '0') === '1';
}

/** One scope's own values per market: { market: { price_pct, margin_pct } }. */
async function overrides(scope, id) {
  const out = {};
  for (const r of await db.query('SELECT market, price_pct, margin_pct FROM destination_market_overrides WHERE scope = :s AND scope_id = :i', { s: scope, i: Number(id) })) {
    out[String(r.market)] = { price_pct: r.price_pct !== null ? Number(r.price_pct) : null, margin_pct: r.margin_pct !== null ? Number(r.margin_pct) : null };
  }
  return out;
}

/** The main category a product's category belongs to (D-435: a sub-category follows its main category). */
async function mainCategoryId(categoryId) {
  if (categoryId === null || categoryId === undefined) return null;
  const r = await db.queryOne('SELECT parent_id FROM product_categories WHERE id = :id', { id: Number(categoryId) });
  return r && r.parent_id !== null && r.parent_id !== undefined ? Number(r.parent_id) : Number(categoryId);
}

/** The % and margin a market uses for a product: product → category → company; from = where each came from. */
async function rule(market, productId, categoryId) {
  return rule_(market, productId, categoryId);
}

async function rule_(market, productId, categoryId) {
  const all = await markets();
  if (market === STANDARD) return { price_pct: 0, margin_pct: null, price_from: 'company', margin_from: 'company' };
  const company = all[market] || all[STANDARD] || { price_pct: 0, margin_pct: null };
  let price = Number(company.price_pct);
  let margin = company.margin_pct !== null && company.margin_pct !== undefined ? Number(company.margin_pct) : null;
  let pf = 'company';
  let mf = 'company';
  for (const [scope, id] of [['category', await mainCategoryId(categoryId)], ['product', productId]]) {
    if (id === null || id === undefined) continue;
    const o = (await overrides(scope, id))[market];
    if (o && o.price_pct !== null) { price = o.price_pct; pf = scope; }
    if (o && o.margin_pct !== null) { margin = o.margin_pct; mf = scope; }
  }
  return { price_pct: price, margin_pct: margin, price_from: pf, margin_from: mf };
}

/**
 * Applies a market to unrounded Standard prices (pure maths, the same on both stacks).
 * raw: cost, minimum, staff_floor, staff_quote, floor, quote. Each price = max(market minimum, Standard price × (1 + %));
 * market minimum = cost ÷ (1 − margin) (empty margin = the Standard minimum).
 */
function apply(raw, pricePct, marginPct, assoc = null) {
  const min = marginPct !== null && marginPct !== undefined ? raw.cost / (1 - marginPct / 100) : raw.minimum;
  // D-444 (2 Dec 2026, owner "option B"): an associate's price is held at the market minimum PLUS his commission
  // (minimum ÷ (1 − commission %), or + a fixed amount), so NexaCrest keeps the full minimum after paying it.
  const assocMin = !assoc ? min : (assoc.add !== undefined ? min + Number(assoc.add) : min / (1 - Number(assoc.pct) / 100));
  const out = { minimum: round2(min), held: {} };
  for (const k of ['staff_floor', 'staff_quote', 'floor', 'quote']) {
    const hold = k === 'floor' || k === 'quote' ? assocMin : min;
    const moved = raw[k] * (1 + pricePct / 100);
    out.held[k] = moved < hold - 0.000001;
    out[k] = round2(Math.max(moved, hold));
  }
  return out;
}

/** D-444: what an associate's commission takes from the price — the % the price includes, else his %, else a fixed amount; null for staff. */
function assocCut(ctx) {
  if (!ctx.level) return null;
  if ((ctx.level.kind || 'pct') !== 'pct') return { add: Number(ctx.level.value) };
  return { pct: ctx.included_pct !== null && ctx.included_pct !== undefined ? Number(ctx.included_pct) : Number(ctx.level.value) };
}

/**
 * D-441 (mockup B2): the product's prices in every market, worked out from its Standard build-up. Associate prices use
 * the % the company includes in a client's price (D-410: "A fixed %" / "Starting rate"); null when that is the ladder rate.
 */
async function productTable(product, build) {
  const pricingEngine = require('./pricingEngine');
  const rules = require('./associateRules');
  const raw = build.raw;
  const staffQuoteRaw = Number(raw.staff_floor) * (1 + Number(raw.buffer_pct) / 100);
  const rule = await rules.companyPriceRule();
  const inc = rule.rule === 'fixed' ? Number(rule.pct) : (rule.rule === 'starting' ? await rules.companyIncludedPct({ kind: 'pct', value: 0 }) : null);
  const assoc = inc !== null && inc !== undefined ? pricingEngine.associateIncluded(raw, inc, inc) : null;
  const category = await require('./productSpecs').categoryIdFor(product);
  const out = [];
  for (const [code, m] of Object.entries(await markets())) {
    const r = await rule_(code, Number(product.id), category);
    const x = apply({ cost: Number(raw.cost), minimum: Number(raw.minimum), staff_floor: Number(raw.staff_floor), staff_quote: staffQuoteRaw,
      floor: Number(assoc ? assoc.floor : raw.staff_floor), quote: Number(assoc ? assoc.quote : staffQuoteRaw) }, Number(r.price_pct), r.margin_pct,
    assoc ? { pct: Number(inc) } : null);
    out.push({ code, name: String(m.name), price_pct: Number(r.price_pct), price_label: pctLabel(Number(r.price_pct)), price_from: r.price_from,
      margin_pct: r.margin_pct, margin_from: r.margin_from, minimum: x.minimum, staff_quote: x.staff_quote, staff_floor: x.staff_floor,
      assoc_quote: assoc ? x.quote : null, assoc_floor: assoc ? x.floor : null, held: x.held,
      // D-493 (owner 4 Dec 2026): the margin actually earned at the staff quote and lowest ("Margin" = the minimum margin).
      margin_at_quote: marginAt(Number(raw.cost), Number(x.staff_quote)), margin_at_floor: marginAt(Number(raw.cost), Number(x.staff_floor)) });
  }
  return out;
}

/** D-493: the margin at a price, (price − cost) ÷ price, in %, one decimal; null without a price. Port of marginAt. */
function marginAt(cost, price) {
  return price > 0 ? require('../helpers/money').phpRound((price - cost) / price * 100, 1) : null;
}

/**
 * D-441 (mockup B10): Reports › Prices by destination market — for the monthly MD / ED review. Orders created in the
 * period, by the market of their country of destination: quotes, won (a Proforma Invoice issued), lost, win rate, lines
 * at their minimum price, lines switched to a cheaper market at approval, destinations changed on the Bill of Lading;
 * and per associate: orders, Gulf / Value orders, destinations changed.
 */
async function report(from, to) {
  const orders = await db.query(`SELECT o.id, o.status, o.country_of_destination, o.associate_id, a.name AS associate_name,
          EXISTS (SELECT 1 FROM documents d JOIN document_types dt ON dt.id = d.document_type_id WHERE d.order_id = o.id AND dt.code = 'PI') AS has_pi
     FROM orders o LEFT JOIN associates a ON a.id = o.associate_id
    WHERE DATE(o.created_at) BETWEEN :f AND :t AND o.is_test_data = 0`, { f: from, t: to });
  const rows = {};
  for (const [code, m] of Object.entries(await markets())) {
    rows[code] = { code, name: String(m.name), pct: Number(m.price_pct), quotes: 0, won: 0, lost: 0, at_minimum: 0, switched: 0, destination_changed: 0 };
  }
  const assoc = new Map();
  const olp = require('./orderLinePricing');
  const destinationCheck = require('./destinationCheck');
  for (const o of orders) {
    const market = await forCountry(o.country_of_destination);
    const r = rows[market];
    r.quotes += 1;
    r.won += Number(o.has_pi) === 1 && o.status !== 'lost' ? 1 : 0;
    r.lost += o.status === 'lost' ? 1 : 0;
    const dc = await destinationCheck.status(Number(o.id));
    const changed = dc !== null && !dc.matches;
    r.destination_changed += changed ? 1 : 0;
    for (const c of Object.values((await olp.forOrder(Number(o.id))).lines)) {
      const l = c.line;
      const f = c.figures;
      if (l.market_choice && rows[String(l.market_choice)]) rows[String(l.market_choice)].switched += 1;
      if (f && f.minimum !== undefined && f.minimum !== null && l.unit_price !== null && l.unit_price !== undefined && Number(l.unit_price) <= Number(f.minimum) + 0.005) r.at_minimum += 1;
    }
    if (o.associate_id) {
      const k = Number(o.associate_id);
      if (!assoc.has(k)) assoc.set(k, { name: String(o.associate_name), orders: 0, gulf: 0, value: 0, destination_changed: 0 });
      const a = assoc.get(k);
      a.orders += 1;
      a.gulf += market === 'gulf' ? 1 : 0;
      a.value += market === 'value' ? 1 : 0;
      a.destination_changed += changed ? 1 : 0;
    }
  }
  for (const r of Object.values(rows)) r.win_rate = r.won + r.lost > 0 ? Math.round(r.won / (r.won + r.lost) * 100) : null;
  const list = [...assoc.values()].map((a) => ({ ...a, share: a.orders > 0 ? Math.round((a.gulf + a.value) / a.orders * 100) : 0 }));
  list.sort((x, y) => y.share - x.share);
  return { markets: Object.values(rows), associates: list };
}

/**
 * D-492 (owner 4 Dec 2026, mockup 1 of 2026-12-04-d492-markets-overview-and-tabs): every category and product whose
 * destination-market % or margin differs from the level above, in one list for Pricing › Destination markets.
 * Port of DestinationMarkets::overrideList (same rows, same order). brandScope: a brand manager's brand.
 */
async function overrideList(brandScope = null) {
  const pcr = require('../repositories/productCategoryRepository');
  const tree = new Map((await pcr.tree()).map((c) => [Number(c.id), c]));
  const allowed = await pcr.idsForBrand(brandScope);
  const standardMargin = Number((await require('./pricingService').settings()).margin_pct);
  const all = await markets();
  const codes = Object.keys(all);
  const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  const day = (d) => { if (!d) return ''; const x = new Date(d); return `${x.getDate()} ${MONTHS[x.getMonth()]} ${x.getFullYear()}`; };
  const rows = await db.query(`SELECT o.scope, o.scope_id, o.market, o.price_pct, o.margin_pct, o.updated_at, u.name AS by_name
    FROM destination_market_overrides o LEFT JOIN users u ON u.id = o.updated_by
    WHERE o.price_pct IS NOT NULL OR o.margin_pct IS NOT NULL`);
  const out = [];
  for (const r of rows) {
    const market = String(r.market);
    if (!all[market] || market === STANDARD) continue;
    const scope = String(r.scope);
    const id = Number(r.scope_id);
    let name; let note; let was; let link; let entity;
    if (scope === 'category') {
      const c = tree.get(id);
      if (!c || (allowed !== null && !allowed.includes(id))) continue;
      const [cnt] = await db.query('SELECT COUNT(*) AS n FROM catalog_products p LEFT JOIN product_categories c ON c.id = p.category_id WHERE p.category_id = :a OR c.parent_id = :b', { a: id, b: id });
      const n = Number(cnt.n);
      name = (c.brand_name ? `${c.brand_name} › ` : '') + pcr.displayName(c);
      note = `its sub-categories and ${n} product${n === 1 ? '' : 's'} follow`;
      was = { price_pct: Number(all[market].price_pct), margin_pct: all[market].margin_pct, price_from: 'company', margin_from: 'company' };
      link = `/products/categories/${id}?tab=markets`;
      entity = 'product_categories';
    } else {
      const [p] = await db.query('SELECT id, name, category_id FROM catalog_products WHERE id = :id', { id });
      if (!p) continue;
      const catId = await require('./productSpecs').categoryIdFor(p);
      if (allowed !== null && !allowed.includes(Number(catId))) continue;
      name = String(p.name);
      note = tree.has(Number(catId)) ? `in ${pcr.displayName(tree.get(Number(catId)))}` : '';
      was = await rule(market, null, catId);
      link = `/products/${id}?tab=pricing#destination-markets`;
      entity = 'catalog_products';
    }
    const [why] = await db.query("SELECT reason FROM audit_log WHERE action_type = 'DESTINATION_MARKET_OVERRIDE_CHANGED' AND entity_type = :t AND entity_id = :i ORDER BY id DESC LIMIT 1", { t: entity, i: id });
    out.push({
      level: scope, name, note, market: String(all[market].name), sort: codes.indexOf(market),
      price_pct: r.price_pct !== null ? Number(r.price_pct) : null, margin_pct: r.margin_pct !== null ? Number(r.margin_pct) : null,
      price_was: Number(was.price_pct), price_was_from: String(was.price_from),
      margin_was: was.margin_pct !== null && was.margin_pct !== undefined ? Number(was.margin_pct) : standardMargin, margin_was_from: String(was.margin_from),
      by: String(r.by_name || ''), on: day(r.updated_at), reason: why && why.reason ? String(why.reason) : '', link,
    });
  }
  const key = (o) => [o.level === 'category' ? 0 : 1, o.name.toLowerCase(), o.sort];
  out.sort((a, b) => { const x = key(a); const y = key(b); for (let i = 0; i < 3; i += 1) { if (x[i] < y[i]) return -1; if (x[i] > y[i]) return 1; } return 0; });
  return out;
}

/** "+10%" / "0%" / "−5%". */
function pctLabel(pct) {
  const t = Math.abs(Number(pct)).toFixed(2).replace(/\.?0+$/, '');
  return (pct > 0 ? '+' : (pct < 0 ? '−' : '')) + t + '%';
}

/** Validates one row of market values; empty = the level above. Returns the refusal, or null. */
/** A plain % with at most 2 decimals ("12", "-5.5", "12.35"); not "1e1" or "12.345" (test run 3 Dec 2026, same rule on PHP). */
function isPct(v) { return /^-?\d+(\.\d{1,2})?$/.test(String(v ?? '').trim()); }
/** A number typed with more than 2 decimals — refused with its own message. */
function tooManyDecimals(v) { return /^-?\d+\.\d{3,}$/.test(String(v ?? '').trim()); }

async function validate(price, margin, label) {
  if (tooManyDecimals(price) || tooManyDecimals(margin)) return `${label}: use at most 2 decimals for the %.`;
  const num = isPct;
  if (price !== null && price !== undefined && String(price) !== '' && (!num(price) || Number(price) < -50 || Number(price) > 50)) {
    return `${label}: the price % must be between −50 and +50, or empty.`;
  }
  if (margin !== null && margin !== undefined && String(margin) !== '') {
    const low = await lowestMargin();
    if (!num(margin) || Number(margin) >= 100 || Number(margin) < low) {
      return `${label}: the margin must be at least the lowest margin allowed (${String(low.toFixed(2)).replace(/\.?0+$/, '')}%) and below 100 %, or empty.`;
    }
  }
  return null;
}

module.exports = {
  isPct, tooManyDecimals, STANDARD, assocCut, markets, name, forCountry, needsSecureTerms, secureTerms, valueHold, lowestMargin, quoteChoice, overrides, overrideList, marginAt, rule, apply, pctLabel, validate, productTable, report };
