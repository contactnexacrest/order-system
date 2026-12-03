'use strict';

/**
 * D-431 (owner 25–26 Nov 2026): brands for divisions, associate side only. PHP twin: src/Services/AssociateBrands.php.
 *
 * - A brand is the division name an associate sees (name only, no logo) with the line under it.
 *   Buyers never see a brand: their form, e-mails, documents and portal stay NexaCrest.
 * - Per-brand associate rules: the associate's own value first, then the brand's, then the
 *   company setting (empty = follows the company setting, also when it changes later).
 * - Company-wide only: payout run and day, cut-off, waiting days, TDS, KYC, bank checks.
 */
const db = require('../config/db');
const env = require('../config/env');
const repo = require('../repositories/associateBrandRepository');

const rules = () => require('./associateRules');

const STATUSES = { active: 'Active', planned: 'Planned', inactive: 'Not used' };

/** The rules a brand may set (key => [label, min, max, kind]). */
const RULES = {
  min_order_inr: ['Minimum order value that earns and counts as a step (₹, FOB of the goods)', 0, 100000000, 'money'],
  group_days: ['Same client within (days) = one ladder step', 7, 45, 'int'],
  price_rule: ["Commission in the client's price", null, null, 'choice'],
  price_fixed_pct: ["The fixed % in the client's price", 0, 50, 'pct'],
  price_requests_per_day: ['Price requests per day', 0, 1000, 'int'],
  price_valid_days: ['A price stays valid for (days)', 1, 365, 'int'],
  new_client_target: ['New clients a year to keep the top rate (D-442)', 1, 50, 'int'],
  // D-450 (3 Dec 2026): Option 2, the per-client rate card — the brand's own defaults for its new associates / agreements.
  default_mode: ['Commission option for new associates (D-450)', null, null, 'choice'],
  rc_first_pct: ["Option 2: commission on a client's first order (%)", 0, 100, 'rc_pct'],
  rc_repeat_pct: ["Option 2: commission on a client's repeat orders (%)", 0, 100, 'rc_pct'],
  rc_earning_months: ['Option 2: how long a client earns commission (months)', 1, 120, 'int'],
  rc_agreement_months: ['Option 2: length of one agreement (months)', 1, 60, 'int'],
  rc_min_order_inr: ['Option 2: minimum order value (₹, 0 = none)', 0, 100000000, 'money'],
};

/** The options of each "choice" rule. */
function choices(key) {
  return key === 'default_mode' ? require('./associateRateCard').MODES : rules().PRICE_RULES;
}

/** D-431 (owner 26 Nov 2026): the reminder on the associate's Home and My clients pages. */
const BUYER_TIP = 'When you talk to buyers, introduce NexaCrest International. Prices and documents always come from NexaCrest. Never tell a buyer about your commission.';

/** The company default for the line under a brand's name. */
const DEFAULT_TAGLINE = 'a division of NexaCrest International Private Limited';

function reset() { repo.reset(); }

/** The associate's brand (null = NexaCrest: no brand, exactly as before). */
async function forAssociateId(associateId) {
  const id = Number(associateId) || 0;
  if (id <= 0) return null;
  const row = await db.queryOne('SELECT brand_id FROM associates WHERE id = :id', { id });
  const b = row ? Number(row.brand_id) || 0 : 0;
  return b > 0 ? repo.find(b) : null;
}

async function forAssociate(associate) {
  if (!associate) return null;
  if (Object.prototype.hasOwnProperty.call(associate, 'brand_id')) {
    return associate.brand_id ? repo.find(Number(associate.brand_id)) : null;
  }
  return forAssociateId(associate.id != null ? Number(associate.id) : null);
}

/** The brand's own rule values. */
async function settings(brandId) {
  return repo.settings(Number(brandId));
}

/** One rule of the associate's brand, or null (= follow the company setting). */
async function rule(associateId, key) {
  const b = await forAssociateId(associateId);
  if (!b) return null;
  const v = (await settings(b.id))[key];
  return v !== undefined && v !== null && v !== '' ? v : null;
}

/** The company values the brand rules fall back to (Associates › Settings, Admin › Pricing, Price access). */
async function companyValues() {
  const inc = await require('../repositories/incentiveRepository').settings();
  const price = await rules().companyPriceRule();
  const pricingService = require('./pricingService');
  const ps = await pricingService.settings();
  const raw = { ...pricingService.DEFAULTS, ...(await require('../repositories/pricingRepository').settings()) };
  const num = (v) => String(Number(v));
  return {
    min_order_inr: num(inc.associate_counting_threshold_inr ?? 1300000),
    group_days: String(await rules().companyGroupDays()),
    price_rule: price.rule,
    price_fixed_pct: num(raw.associate_price_fixed_pct ?? 5),
    price_requests_per_day: String(parseInt(ps.price_request_daily_limit, 10)),
    price_valid_days: String(parseInt(ps.price_request_valid_days, 10)),
    new_client_target: String(await require('./associateTopRate').companyTarget()),
    default_mode: await require('./associateRateCard').defaultMode(null),
    rc_first_pct: await require('./associateRateCard').value(null, 'rc_first_pct'),
    rc_repeat_pct: await require('./associateRateCard').value(null, 'rc_repeat_pct'),
    rc_earning_months: await require('./associateRateCard').value(null, 'rc_earning_months'),
    rc_agreement_months: await require('./associateRateCard').value(null, 'rc_agreement_months'),
    rc_min_order_inr: await require('./associateRateCard').value(null, 'rc_min_order_inr'),
  };
}

/** The brand's own ladder, or [] (follows the company ladder). */
async function ladderFor(associate) {
  const b = await forAssociate(associate);
  return b ? repo.ladder(Number(b.id)) : [];
}

/** The name an associate sees at the top of the portal and e-mails. */
function displayName(brand) { return brand ? String(brand.name) : 'NexaCrest'; }
function tagline(brand) { return brand ? String(brand.tagline) : ''; }

/** The footer every associate page and e-mail of a branded associate carries. */
function legalLine(brand) {
  if (!brand) return '';
  return `${brand.name} is a division of NexaCrest International Private Limited. Your agreement and your payments are with NexaCrest International Private Limited.`;
}

/** Validates a brand rules form (empty = follows the company setting). Returns [values, errors]. */
function validateRules(post, rcMax = 5) {
  const out = {};
  const errors = [];
  for (const [key, [label, min, maxRule, kind]] of Object.entries(RULES)) {
    const max = kind === 'rc_pct' ? rcMax : maxRule; // D-450: never above the company's highest % for Option 2
    let raw = String(post[key] ?? '').trim();
    if (raw === '') { out[key] = null; continue; }
    if (kind === 'choice') {
      if (!choices(key)[raw]) errors.push(`Choose a valid option for "${label}".`);
      else out[key] = raw;
      continue;
    }
    raw = raw.replace(/,/g, '');
    const ok = kind === 'int' ? /^[+-]?\d+$/.test(raw) : /^[+-]?(\d+\.?\d*|\.\d+)(e[+-]?\d+)?$/i.test(raw);
    const n = Number(raw);
    if (kind === 'rc_pct' && ok && !/^\d+(\.\d{1,2})?$/.test(raw)) {
      errors.push(`"${label}": use at most 2 decimals.`);
      continue;
    }
    if (!ok || !Number.isFinite(n) || n < min || n > max) {
      errors.push(`"${label}" must be between ${min} and ${max}, or empty to follow the company setting.`);
      continue;
    }
    out[key] = kind === 'int' ? String(Math.trunc(n)) : n.toFixed(2);
  }
  if ((out.price_rule ?? null) !== 'fixed') {
    out.price_fixed_pct = null;
  } else if ((out.price_fixed_pct ?? null) === null) {
    errors.push('Enter the fixed % for "A fixed %".');
  }
  return [out, errors];
}

/**
 * D-431: an e-mail to an associate in their brand's name — the subject's "NexaCrest" becomes the brand name, the
 * body starts with the brand and its line and ends with the legal line. No brand: unchanged. Returns [subject, body].
 */
async function email(associate, subject, body) {
  const brand = await forAssociate(associate);
  if (!brand) return [subject, body];
  const name = String(brand.name);
  const s = subject.split('NexaCrest').join(name);
  let b = body.split('NexaCrest relationship manager').join(`${name} relationship manager`);
  b = b.replace(/\n\nNexaCrest International Private Limited$/, `\n\n${name} associates team`);
  return [s, `${name} — ${brand.tagline}\n\n${b}\n\n${legalLine(brand)}`];
}

// ------------------------------------------------------------ D-432 brand managers

/** D-432 (owner 26 Nov 2026): the brand a staff member looks after (users.brand_id); null = all brands, as before. */
function userBrandId(user = null) {
  const u = user || ((require('../helpers/requestContext').get() || {}).divisionUser) || null;
  const b = Number((u && u.brand_id) || 0);
  return b > 0 ? b : null;
}

/** " AND {col} = {brand}" for a brand manager, else "" (the brand id is an integer, safe to inline). */
function scopeSql(column = 'a.brand_id') {
  const b = userBrandId();
  return b === null ? '' : ` AND ${column} = ${b}`;
}

/** QA Round 11, R11-N18: the associates a brand manager may see (ids), or null = every associate. */
async function associateIds() {
  const b = userBrandId();
  if (b === null) return null;
  return (await require('../config/db').query('SELECT id FROM associates WHERE brand_id = :b', { b })).map((r) => Number(r.id));
}

/** Whether the signed-in staff member may see this associate (always, unless they manage another brand). */
function inScope(associate, user = null) {
  const b = userBrandId(user);
  return b === null || (!!associate && Number(associate.brand_id || 0) === b);
}

/** Company-wide pages a brand manager may not change (D-432: they change only their own brand). */
const COMPANY_WIDE_POSTS = ['/associates/ladder', '/associates/access-levels', '/associates/registrations/settings',
  '/pricing/commission-levels', '/pricing/commission-ladder', '/pricing/settings/associate-price-rule', '/admin/brands'];

/**
 * D-432: for a brand manager, the refusal (404 text) for a page or action of another brand, a company-wide setting or
 * brand details; null = allowed. Runs after the route's own sign-in / permission / CSRF checks. PHP twin: refusalForPath().
 */
async function refusalForPath(path, method, user, body = {}) {
  const mine = userBrandId(user);
  if (mine === null) return null;
  const brandOf = async (sql, id) => {
    const r = await db.queryOne(sql, { id: Number(id) });
    const v = r ? Object.values(r)[0] : null;
    return v === null || v === undefined ? null : Number(v);
  };
  const other = 'Not found.';
  let m;
  if (method === 'POST' && (COMPANY_WIDE_POSTS.includes(path) || /^\/pricing\/commission-levels\/\d+/.test(path)
      || /^\/associates\/\d+\/brand$/.test(path) || /^\/admin\/brands\/\d+$/.test(path))) {
    return other; // a company-wide setting or brand details — only staff who look after all brands change them
  }
  if ((m = path.match(/^\/admin\/brands\/(\d+)/))) return Number(m[1]) === mine ? null : other;
  if ((m = path.match(/^\/associates\/(\d+)(\/|$)/))) return (await brandOf('SELECT brand_id AS b FROM associates WHERE id = :id', m[1])) === mine ? null : other;
  if ((m = path.match(/^\/associates\/(?:payouts|tds)\/(\d+)\//))) {
    return (await brandOf('SELECT a.brand_id AS b FROM incentive_payouts p JOIN associates a ON a.id = p.associate_id WHERE p.id = :id', m[1])) === mine ? null : other;
  }
  if ((m = path.match(/^\/associates\/price-requests\/(\d+)\//))) {
    return (await brandOf('SELECT a.brand_id AS b FROM price_requests r JOIN associates a ON a.id = r.associate_id WHERE r.id = :id', m[1])) === mine ? null : other;
  }
  if ((m = path.match(/^\/associates\/registrations\/links\/(\d+)\//))) {
    return (await brandOf('SELECT brand_id AS b FROM associate_registration_links WHERE id = :id', m[1])) === mine ? null : other;
  }
  if ((m = path.match(/^\/associates\/registrations\/(\d+)\//))) {
    return (await brandOf('SELECT l.brand_id AS b FROM associate_registrations r JOIN associate_registration_links l ON l.id = r.link_id WHERE r.id = :id', m[1])) === mine ? null : other;
  }
  // D-435: the catalogue. A brand manager sees their brand's and the company-wide categories and products,
  // and changes only their brand's (and a product they added that has no category yet).
  const catBrand = 'SELECT COALESCE(c.brand_id, mc.brand_id) AS b FROM product_categories c LEFT JOIN product_categories mc ON mc.id = c.parent_id WHERE c.id = :id';
  const catExists = async (id) => !!(await db.queryOne('SELECT id FROM product_categories WHERE id = :id', { id: Number(id) }));
  const decide = (brand, own = false) => {
    if (brand !== null && brand !== mine) return other;
    if (brand === null && method === 'POST' && !own) return 'Not found.'; // company-wide: view only for a brand manager
    return null;
  };
  if (method === 'POST' && ['/pricing/settings', '/pricing/specifications'].includes(path)) {
    if (path === '/pricing/specifications') {
      const cid = Number((body || {}).category_id || 0);
      return cid > 0 && (await catExists(cid)) ? decide(await brandOf(catBrand, cid)) : null; // no category: the controller refuses it
    }
    return 'Not found.';
  }
  if ((m = path.match(/^\/products\/categories\/(\d+)(\/|$)/))) {
    return (await catExists(m[1])) ? decide(await brandOf(catBrand, m[1])) : null;
  }
  const productBrand = async (pid) => {
    const p = await db.queryOne('SELECT category_id, created_by, submitted_by FROM catalog_products WHERE id = :id', { id: Number(pid) });
    if (!p) return [false, null, false];
    const me = Number((user && user.id) || -1);
    const mineToo = Number(p.created_by || 0) === me || Number(p.submitted_by || 0) === me;
    return [true, p.category_id !== null ? await brandOf(catBrand, p.category_id) : null, mineToo && p.category_id === null];
  };
  if ((m = path.match(/^\/products\/(\d+)(\/|$)/))) {
    const [found, brand, own] = await productBrand(m[1]);
    return found ? decide(brand, own) : null;
  }
  if ((m = path.match(/^\/pricing\/specifications\/(\d+)(\/|$)/))) {
    const d = await db.queryOne('SELECT category_id, product_id FROM spec_definitions WHERE id = :id', { id: Number(m[1]) });
    if (!d) return null;
    if (d.product_id !== null) {
      const [, brand, own] = await productBrand(d.product_id);
      return decide(brand, own);
    }
    return d.category_id !== null ? decide(await brandOf(catBrand, d.category_id)) : decide(null);
  }
  if ((m = path.match(/^\/pricing\/spec-options\/(\d+)(\/|$)/))) {
    const d = await db.queryOne('SELECT d.category_id, COALESCE(o.product_id, d.product_id) AS product_id FROM spec_options o JOIN spec_definitions d ON d.id = o.spec_id WHERE o.id = :id', { id: Number(m[1]) });
    if (!d) return null;
    if (d.product_id !== null) {
      const [, brand, own] = await productBrand(d.product_id);
      return decide(brand, own);
    }
    return d.category_id !== null ? decide(await brandOf(catBrand, d.category_id)) : decide(null);
  }
  return null;
}

/** Login address codes that are already pages of the portal. */
const RESERVED_CODES = ['code'];

/** A login address code: lower-case letters, digits and hyphens, 2–30 characters. */
function validCode(code) {
  const c = String(code || '');
  return /^[a-z0-9](?:[a-z0-9-]{0,28}[a-z0-9])?$/.test(c) && c.length >= 2 && !RESERVED_CODES.includes(c);
}

const SESSION_KEY = '_associate_login_brand';
const COOKIE = 'nx_assoc_brand';

function cookieFrom(req) {
  const header = (req && req.headers && req.headers.cookie) || '';
  for (const part of header.split(';')) {
    const i = part.indexOf('=');
    if (i > 0 && part.slice(0, i).trim() === COOKIE) {
      try { return decodeURIComponent(part.slice(i + 1).trim()); } catch (e) { return ''; }
    }
  }
  return '';
}

/** Remembers the brand of a login address in the session and, for a year, in the browser. */
function rememberLoginBrand(req, res, brand) {
  if (req && req.session) req.session[SESSION_KEY] = String(brand.code);
  if (res && typeof res.cookie === 'function' && !res.headersSent) {
    res.cookie(COOKIE, String(brand.code), { maxAge: 365 * 86400 * 1000, path: '/associate', secure: !env.isLocal(), httpOnly: true, sameSite: 'lax' });
  }
}

/** The brand shown on the login pages before the associate is known (login address used, or remembered); null = NexaCrest. */
async function loginBrand(req) {
  const code = String((req && req.session && req.session[SESSION_KEY]) || cookieFrom(req) || '');
  return code !== '' && validCode(code) ? repo.findByCode(code) : null;
}

module.exports = {
  STATUSES, RULES, BUYER_TIP, DEFAULT_TAGLINE, RESERVED_CODES, SESSION_KEY, COOKIE,
  reset, forAssociateId, forAssociate, settings, rule, companyValues, ladderFor, displayName, tagline, legalLine,
  validateRules, choices, email, validCode, rememberLoginBrand, loginBrand, userBrandId, scopeSql, associateIds, inScope, refusalForPath,
};
