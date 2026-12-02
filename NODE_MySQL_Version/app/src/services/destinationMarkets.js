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
function apply(raw, pricePct, marginPct) {
  const min = marginPct !== null && marginPct !== undefined ? raw.cost / (1 - marginPct / 100) : raw.minimum;
  const out = { minimum: round2(min), held: {} };
  for (const k of ['staff_floor', 'staff_quote', 'floor', 'quote']) {
    const moved = raw[k] * (1 + pricePct / 100);
    out.held[k] = moved < min - 0.000001;
    out[k] = round2(Math.max(moved, min));
  }
  return out;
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
      floor: Number(assoc ? assoc.floor : raw.staff_floor), quote: Number(assoc ? assoc.quote : staffQuoteRaw) }, Number(r.price_pct), r.margin_pct);
    out.push({ code, name: String(m.name), price_pct: Number(r.price_pct), price_label: pctLabel(Number(r.price_pct)), price_from: r.price_from,
      margin_pct: r.margin_pct, margin_from: r.margin_from, minimum: x.minimum, staff_quote: x.staff_quote, staff_floor: x.staff_floor,
      assoc_quote: assoc ? x.quote : null, assoc_floor: assoc ? x.floor : null, held: x.held });
  }
  return out;
}

/** "+10%" / "0%" / "−5%". */
function pctLabel(pct) {
  const t = Math.abs(Number(pct)).toFixed(2).replace(/\.?0+$/, '');
  return (pct > 0 ? '+' : (pct < 0 ? '−' : '')) + t + '%';
}

/** Validates one row of market values; empty = the level above. Returns the refusal, or null. */
async function validate(price, margin, label) {
  const num = (v) => /^-?\d+(\.\d+)?$/.test(String(v).trim());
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

module.exports = { STANDARD, markets, name, forCountry, lowestMargin, quoteChoice, overrides, rule, apply, pctLabel, validate, productTable };
