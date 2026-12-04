'use strict';

/**
 * Owner decision D-441 (27 Nov / 2 Dec 2026): Pricing › Destination markets (MD / ED; changes: "Manage pricing") —
 * the market %, each market's own margin, the lowest margin allowed and the quotation choice; the countries; a
 * category's or a product's own % and margin; the research report ("Why these %"). Every change is in the Audit Log.
 * Port of PHP App\Controllers\DestinationMarketController.
 */
const fs = require('fs');
const path = require('path');
const db = require('../config/db');
const flash = require('../helpers/flash');
const auditLogRepository = require('../repositories/auditLogRepository');
const pricingRepository = require('../repositories/pricingRepository');
const pricingService = require('../services/pricingService');
const markets = require('../services/destinationMarkets');
const { toHtml } = require('../helpers/markdownLite');

const REPORT = path.resolve(__dirname, '..', '..', '..', 'docs', 'research', '2026-11-27-market-price-bands-by-destination.md');
const can = (req, key) => !!(req.user && req.permissions && req.permissions[key]);
const len = (s) => [...String(s)].length;
const num = (v) => /^-?\d+(\.\d+)?$/.test(String(v).trim());
const f2 = (v) => Number(v).toFixed(2);

async function index(req, res) {
  const counts = {};
  for (const r of await db.query('SELECT market, COUNT(*) AS n FROM destination_countries GROUP BY market')) counts[String(r.market)] = Number(r.n);
  const all = await markets.markets();
  res.renderView('pricing/markets', {
    markets: Object.entries(all).map(([code, m]) => ({ code, ...m, price_trim: String(Number(m.price_pct).toFixed(2)).replace(/\.?0+$/, ''),
      margin_trim: m.margin_pct !== null && m.margin_pct !== undefined ? String(Number(m.margin_pct).toFixed(2)).replace(/\.?0+$/, '') : '' })),
    counts, standardMargin: String(Number((await pricingService.settings()).margin_pct).toFixed(2)).replace(/\.?0+$/, ''),
    lowestMargin: String((await markets.lowestMargin()).toFixed(2)).replace(/\.?0+$/, ''), quoteChoice: await markets.quoteChoice(),
    canManage: can(req, 'manage_pricing'), explainer: await explainerData(null),
    // D-492: everything set differently from the company values, in one list.
    ...(await overrideView(req)),
  }, 'layout/base');
}

/** D-492: the "Where the markets are set differently" list, its counts and the chosen filter (All / Categories / Products). */
async function overrideView(req) {
  const list = (await markets.overrideList(require('../services/associateBrands').userBrandId(req.user))).map((o) => ({
    ...o, price_txt: o.price_pct !== null ? markets.pctLabel(o.price_pct) : '—', price_was_txt: markets.pctLabel(o.price_was),
    margin_txt: o.margin_pct !== null ? String(o.margin_pct.toFixed(2)).replace(/\.?0+$/, '') : '—', margin_was_txt: String(o.margin_was.toFixed(2)).replace(/\.?0+$/, '') }));
  const filter = ['category', 'product'].includes(req.query.ov) ? req.query.ov : 'all';
  const cats = list.filter((o) => o.level === 'category').length;
  return { overrides: list, overrideFilter: filter, overrideRows: filter === 'all' ? list : list.filter((o) => o.level === filter),
    overrideTabs: [['all', 'All', list.length], ['category', 'Categories', cats], ['product', 'Products', list.length - cats]] };
}

/** The pop-up's starting numbers (a product's own, else the worked example) and the lowest margin allowed. */
async function explainerData(e) {
  return { ...(e || { cost: 40, margin: 15, reserve: 15, buffer: 3 }), low: await markets.lowestMargin() };
}

async function save(req, res) {
  const b = req.body || {};
  const back = (msg) => { flash.set(req, 'error', msg); res.redirect('/pricing/markets'); };
  const all = await markets.markets();
  const low = String(b.market_lowest_margin_pct ?? '').trim();
  if (!markets.isPct(low) || Number(low) < 0 || Number(low) >= 100) return back(markets.tooManyDecimals(low) ? 'Lowest margin allowed: use at most 2 decimals.' : 'Enter the lowest margin allowed for any market as 0 to 99 %.');
  const changes = [];
  const values = {};
  const pp = b.price_pct || {};
  const mp = b.margin_pct || {};
  for (const [code, m] of Object.entries(all)) {
    if (code === markets.STANDARD) continue;
    const p = String(pp[code] ?? '').trim();
    const g = String(mp[code] ?? '').trim();
    if (markets.tooManyDecimals(p) || markets.tooManyDecimals(g)) return back(`${m.name}: use at most 2 decimals for the %.`);
    if (p === '' || !markets.isPct(p) || Number(p) < -50 || Number(p) > 50) return back(`${m.name}: enter the price % between −50 and +50.`);
    if ((Number(m.sort_order) > 0 && Number(p) < 0) || (Number(m.sort_order) < 0 && Number(p) > 0)) {
      return back(`${m.name}: a market above Standard has a positive %, a market below it a negative % (0 in the middle).`);
    }
    if (Math.abs(Number(p) - Number(m.price_pct)) > 5.0001) return back(`${m.name}: a review moves a market by at most 5 points at a time (D-441).`);
    if (g !== '' && (!markets.isPct(g) || Number(g) < Number(low) || Number(g) >= 100)) {
      return back(`${m.name}: the margin must be at least the lowest margin allowed (${low}%) and below 100 %, or empty (the Standard margin).`);
    }
    values[code] = [f2(p), g === '' ? null : f2(g)];
    const oldMargin = m.margin_pct !== null && m.margin_pct !== undefined ? f2(m.margin_pct) : null;
    if (values[code][0] !== f2(m.price_pct) || values[code][1] !== oldMargin) {
      changes.push(`${m.name}: ${markets.pctLabel(Number(m.price_pct))} / margin ${m.margin_pct ?? 'Standard'} → ${markets.pctLabel(Number(values[code][0]))} / margin ${values[code][1] ?? 'Standard'}`);
    }
  }
  const settings = await pricingRepository.settings();
  const choice = b.market_quote_choice ? '1' : '0';
  const lowStr = f2(low);
  if (lowStr !== f2(settings.market_lowest_margin_pct ?? 5)) changes.push(`lowest margin allowed → ${lowStr}%`);
  if (choice !== String(settings.market_quote_choice ?? '0')) changes.push(`market choice on quotations → ${choice === '1' ? 'on' : 'off'}`);
  if (!changes.length) { flash.set(req, 'success', 'Nothing changed.'); res.redirect('/pricing/markets'); return undefined; }
  const reason = String(b.reason || '').trim();
  if (len(reason) < 10 || len(reason) > 300) return back('Give the reason for the change (10 to 300 characters) — it is kept in the Audit Log.');
  for (const [code, [p, g]] of Object.entries(values)) {
    await db.execute('UPDATE destination_markets SET price_pct = :p, margin_pct = :g, updated_by = :u WHERE code = :c', { p, g, u: req.user.id, c: code });
  }
  await pricingRepository.setSetting('market_lowest_margin_pct', lowStr, req.user.id);
  await pricingRepository.setSetting('market_quote_choice', choice, req.user.id);
  await auditLogRepository.log(req.user.id, 'DESTINATION_MARKETS_CHANGED', 'destination_markets', null, null, null, changes.join('; '), reason);
  flash.set(req, 'success', `Destination markets saved: ${changes.join('; ')}. New prices use them; orders with an approved Quotation keep theirs.`);
  res.redirect('/pricing/markets');
  return undefined;
}

async function countries(req, res) {
  const q = String(req.query.q || '').trim();
  const market = String(req.query.market || '');
  const changed = !!req.query.changed;
  const all = await markets.markets();
  let sql = 'SELECT * FROM destination_countries WHERE 1 = 1';
  const args = {};
  if (q !== '') { sql += ' AND country LIKE :q'; args.q = `%${q}%`; }
  if (all[market]) { sql += ' AND market = :m'; args.m = market; }
  if (changed) sql += ' AND market <> start_market';
  const wb = { high: 'High income', upper_middle: 'Upper-middle income', lower_middle: 'Lower-middle income', low: 'Low income' };
  const rows = (await db.query(`${sql} ORDER BY country`, args)).map((r) => ({ ...r, wb_label: wb[r.wb_group] || 'none',
    market_name: (all[r.market] || {}).name || r.market, start_name: (all[r.start_market] || {}).name || r.start_market }));
  res.renderView('pricing/market_countries', {
    rows, markets: Object.entries(all).map(([code, m]) => ({ code, name: m.name })), q, market, changed, canManage: can(req, 'manage_pricing'),
  }, 'layout/base');
}

async function saveCountry(req, res) {
  const b = req.body || {};
  const country = String(b.country || '');
  const market = String(b.market || '');
  const reason = String(b.reason || '').trim();
  const row = await db.queryOne('SELECT * FROM destination_countries WHERE country = :c', { c: country });
  const all = await markets.markets();
  // D-443: the "Value only on secure terms" tick (only when the form showed it).
  const secure = row ? (b.secure_terms_shown !== undefined ? (b.secure_terms ? 1 : 0) : Number(row.secure_terms)) : 0;
  const moved = !!row && market !== row.market;
  const secureChanged = !!row && secure !== Number(row.secure_terms);
  if (!row || !all[market]) flash.set(req, 'error', 'Choose a country and a market.');
  else if (!moved && !secureChanged) flash.set(req, 'success', 'Nothing changed.');
  else if (len(reason) < 10 || len(reason) > 255) flash.set(req, 'error', `Give the reason for the change to ${country} (10 to 255 characters) — it is kept in the Audit Log.`);
  else {
    await db.execute('UPDATE destination_countries SET market = :m, secure_terms = :s, reason = :r, updated_by = :u WHERE country = :c', { m: market, s: secure, r: reason, u: req.user.id, c: country });
    if (moved) {
      await auditLogRepository.log(req.user.id, 'DESTINATION_COUNTRY_MOVED', 'destination_countries', null, 'market',
        `${country}: ${await markets.name(row.market)}`, `${country}: ${await markets.name(market)}`, reason);
    }
    if (secureChanged) {
      await auditLogRepository.log(req.user.id, 'DESTINATION_COUNTRY_SECURE_TERMS', 'destination_countries', null, 'secure_terms',
        `${country}: ${Number(row.secure_terms) === 1 ? 'yes' : 'no'}`, `${country}: ${secure === 1 ? 'yes' : 'no'}`, reason);
    }
    flash.set(req, 'success', `${country} saved: ${await markets.name(market)} market${secure === 1 ? ', Value only on secure payment terms.' : '.'}`);
  }
  res.redirect(`/pricing/markets/countries?q=${encodeURIComponent(country)}`);
}

/** A category's or a product's own % and margin per market (empty = the level above). */
async function saveOverride(req, res) {
  const b = req.body || {};
  const scope = String(b.scope || '');
  const id = parseInt(b.scope_id, 10) || 0;
  const back = scope === 'category' ? `/products/categories/${id}?tab=markets#destination-markets` : `/products/${id}?tab=pricing#destination-markets`;
  if (!['category', 'product'].includes(scope) || id <= 0) { flash.set(req, 'error', 'Unknown category or product.'); res.redirect('/products'); return; }
  const before = await markets.overrides(scope, id);
  const changes = [];
  const rows = {};
  const pp = b.price_pct || {};
  const mp = b.margin_pct || {};
  for (const [code, m] of Object.entries(await markets.markets())) {
    if (code === markets.STANDARD) continue;
    const p = String(pp[code] ?? '').trim();
    const g = String(mp[code] ?? '').trim();
    const err = await markets.validate(p, g, m.name);
    if (err) { flash.set(req, 'error', err); res.redirect(back); return; }
    const np = p === '' ? null : Number(p);
    const ng = g === '' ? null : Number(g);
    const op = before[code] ? before[code].price_pct : null;
    const og = before[code] ? before[code].margin_pct : null;
    if (np !== op || ng !== og) {
      changes.push(`${m.name}: ${op === null ? 'empty' : markets.pctLabel(op)} / ${og ?? 'empty'} → ${np === null ? 'empty' : markets.pctLabel(np)} / ${ng ?? 'empty'}`);
    }
    rows[code] = [np, ng];
  }
  if (!changes.length) { flash.set(req, 'success', 'Nothing changed.'); res.redirect(back); return; }
  const reason = String(b.reason || '').trim();
  if (len(reason) < 10 || len(reason) > 300) { flash.set(req, 'error', 'Give the reason for the change (10 to 300 characters) — it is kept in the Audit Log.'); res.redirect(back); return; }
  for (const [code, [p, g]] of Object.entries(rows)) {
    if (p === null && g === null) {
      await db.execute('DELETE FROM destination_market_overrides WHERE scope = :s AND scope_id = :i AND market = :m', { s: scope, i: id, m: code });
    } else {
      await db.execute(`INSERT INTO destination_market_overrides (scope, scope_id, market, price_pct, margin_pct, updated_by) VALUES (:s, :i, :m, :p, :g, :u)
        ON DUPLICATE KEY UPDATE price_pct = VALUES(price_pct), margin_pct = VALUES(margin_pct), updated_by = VALUES(updated_by)`, { s: scope, i: id, m: code, p, g, u: req.user.id });
    }
  }
  await auditLogRepository.log(req.user.id, 'DESTINATION_MARKET_OVERRIDE_CHANGED', scope === 'category' ? 'product_categories' : 'catalog_products', id, null, null, changes.join('; '), reason);
  flash.set(req, 'success', `Destination markets saved: ${changes.join('; ')}.`);
  res.redirect(back);
}

/** The research report the bands come from (MD / ED). */
async function research(req, res) {
  const text = fs.existsSync(REPORT) ? fs.readFileSync(REPORT, 'utf8') : '# Research report not found';
  res.renderView('pricing/market_research', { html: toHtml(text) }, 'layout/base');
}

module.exports = { index, save, countries, saveCountry, saveOverride, research, explainerData };
