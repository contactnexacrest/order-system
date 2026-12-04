'use strict';

/**
 * Owner decision D-215 (5a): product categories with their own attributes.
 * The system category "Natural Stone" is today's products — its attributes
 * are the order line's existing Dimensions and Finish, so stone lines print
 * word for word as before. Another category's attribute values are kept on
 * the order line (order_products.attribute_values, JSON label => value).
 * Port of App\Repositories\ProductCategoryRepository.
 */
const db = require('../config/db');

const MAX_ATTRIBUTES = 6;

async function attributeLabels(categoryId) {
  return (await db.query('SELECT label FROM product_category_attributes WHERE category_id = :c ORDER BY sort_order, id', { c: categoryId })).map((r) => String(r.label));
}

async function all(activeOnly = false) {
  const rows = await db.query(`SELECT * FROM product_categories${activeOnly ? ' WHERE is_active = 1' : ''} ORDER BY is_system DESC, sort_order, name`);
  for (const row of rows) {
    row.attributes = await attributeLabels(row.id);
  }
  return rows;
}

/**
 * D-435 (owner 26 Nov 2026): the settings a sub-category takes from its main category when it does not set its own,
 * and the price settings that then fall back to the category's brand (empty = the company setting).
 */
const INHERITED = ['default_unit', 'allowed_units', 'default_hs_code', 'packing_type', 'quality_documents', 'tc_clause_set',
  'weight_t_per_cbm', 'insurance_rate_pct', 'insurance_cover_wording', 'thick_k_factor', 'container_cbm', 'container_max_t',
  'margin_pct', 'other_cost_pct', 'buffer_pct'];
const BRAND_PRICING = ['margin_pct', 'other_cost_pct', 'buffer_pct'];

/** The category as it is stored (a sub-category's own values only). */
async function findOwn(id) {
  const row = await db.queryOne('SELECT * FROM product_categories WHERE id = :id', { id: Number(id) || 0 });
  if (!row) return null;
  row.attributes = await attributeLabels(row.id);
  return row;
}

/**
 * The category every reader uses (order lines, documents, pricing, specifications): a sub-category's own values,
 * else its main category's (D-435); a price setting still empty then follows the category's brand, else the
 * company setting as before. A main category with no brand and no sub-categories reads exactly as before.
 */
async function find(id) {
  const row = await findOwn(id);
  if (!row) return null;
  row.main_category_id = Number(row.id);
  row.main_category_name = String(row.name);
  if (row.parent_id) {
    const main = await findOwn(row.parent_id);
    if (main) {
      for (const k of INHERITED) {
        if (!(k in row) || row[k] === null || row[k] === '') row[k] = main[k] ?? null;
      }
      if (row.attributes.length === 0) row.attributes = main.attributes;
      row.brand_id = main.brand_id ?? null;
      row.main_category_id = Number(main.id);
      row.main_category_name = String(main.name);
      row.parent_is_system = Number(main.is_system || 0);
    }
  }
  if (row.brand_id) {
    const brand = await require('./associateBrandRepository').settings(row.brand_id);
    for (const k of BRAND_PRICING) {
      if (row[k] === null || row[k] === undefined || row[k] === '') {
        const v = brand['pricing_' + k];
        if (v !== null && v !== undefined && v !== '') {
          row[k] = v;
          row[k + '_from_brand'] = true;
        }
      }
    }
  }
  return row;
}

/** "Natural Stones › Granite" (or just the name for a main category). */
function displayName(category) {
  if (!category) return '';
  const main = String(category.main_category_name || '');
  return main !== '' && main !== String(category.name) ? `${main} › ${category.name}` : String(category.name);
}

/**
 * D-435: the category tree — each main category followed by its sub-categories, with its brand id and name.
 * brandScope: a brand manager's brand (their brand + company-wide main categories); null = every category.
 */
async function tree(activeOnly = false, brandScope = null) {
  const rows = await all(activeOnly);
  const brands = {};
  for (const b of await require('./associateBrandRepository').allUnscoped()) brands[Number(b.id)] = String(b.name);
  const out = [];
  for (const m of rows.filter((r) => !r.parent_id)) {
    const brandId = m.brand_id ? Number(m.brand_id) : null;
    if (brandScope !== null && brandId !== null && brandId !== Number(brandScope)) continue;
    out.push({ ...m, level: 1, brand_name: brandId !== null ? (brands[brandId] || '') : '', main_category_name: String(m.name) });
    for (const r of rows) {
      if (Number(r.parent_id || 0) === Number(m.id)) {
        out.push({ ...r, level: 2, brand_id: brandId, brand_name: brandId !== null ? (brands[brandId] || '') : '', main_category_name: String(m.name) });
      }
    }
  }
  return out;
}

/** D-435: the categories a product may be put in — every active one, or for a brand manager only their brand's. */
async function pickable(brandScope) {
  return (await tree(true, brandScope)).filter((c) => brandScope === null || Number(c.brand_id || 0) === Number(brandScope));
}

/** D-435: the category ids a brand manager / a brand's associate may use (their brand + company-wide); null = all. */
async function idsForBrand(brandId) {
  if (brandId === null || brandId === undefined) return null;
  return (await tree(false, brandId)).map((r) => Number(r.id));
}

/** D-435: a main category's brand (empty = company-wide); its sub-categories follow. */
async function setBrand(mainId, brandId) {
  await db.execute('UPDATE product_categories SET brand_id = :b WHERE id = :id OR parent_id = :id2', { b: brandId, id: mainId, id2: mainId });
}

/** A main category's sub-categories. */
async function children(mainId) {
  return db.query('SELECT * FROM product_categories WHERE parent_id = :p ORDER BY sort_order, name', { p: mainId });
}

async function nameTaken(name, exceptId = null) {
  const row = await db.queryOne('SELECT COUNT(*) AS n FROM product_categories WHERE name = :n AND id <> :id', { n: name, id: exceptId || 0 });
  return Number(row.n) > 0;
}

async function writeLabels(tx, categoryId, labels) {
  for (let i = 0; i < labels.length; i++) {
    await tx.execute('INSERT INTO product_category_attributes (category_id, label, sort_order) VALUES (:c, :l, :s)', { c: categoryId, l: labels[i], s: i + 1 });
  }
}

async function create(name, labels, userId, parentId = null, brandId = null) {
  // D-435: a sub-category carries its main category's brand.
  if (parentId !== null) {
    const main = await findOwn(parentId);
    brandId = main && main.brand_id ? Number(main.brand_id) : null;
  }
  return db.transaction(async (tx) => {
    const result = await tx.execute('INSERT INTO product_categories (name, is_system, is_active, sort_order, created_by, parent_id, brand_id) VALUES (:n, 0, 1, 10, :u, :p, :b)',
      { n: name, u: userId, p: parentId, b: brandId });
    await writeLabels(tx, result.insertId, labels);
    return result.insertId;
  });
}

async function update(id, name, labels, active) {
  await db.transaction(async (tx) => {
    await tx.execute('UPDATE product_categories SET name = :n, is_active = :a WHERE id = :id AND is_system = 0', { n: name, a: active ? 1 : 0, id });
    await tx.execute('DELETE FROM product_category_attributes WHERE category_id = :id', { id });
    await writeLabels(tx, id, labels);
  });
}

/** @returns {[string[], string|null]} the attribute labels, or the error */
function parseLabels(raw) {
  const labels = [];
  for (const value of [].concat(raw || [])) {
    const label = String(value ?? '').trim();
    if (label === '') continue;
    if ([...label].length > 60) return [[], `Attribute names can be at most 60 characters ("${label}").`];
    if (labels.map((l) => l.toLowerCase()).includes(label.toLowerCase())) return [[], `"${label}" is listed twice — each attribute once.`];
    labels.push(label);
  }
  if (labels.length === 0) return [[], 'Give the category at least one attribute (e.g. Size, Grade, Colour).'];
  if (labels.length > MAX_ATTRIBUTES) return [[], `A category can have at most ${MAX_ATTRIBUTES} attributes.`];
  return [labels, null];
}

/** Saves an order line's category and, for a non-stone category, its attribute values (label => value, in the category's order). */
async function setLineCategory(orderProductId, categoryId, values) {
  await db.execute('UPDATE order_products SET category_id = :c, attribute_values = :v WHERE id = :id',
    { c: categoryId, v: values === null ? null : JSON.stringify(values), id: orderProductId });
}

/** What a document prints for the line's attributes: [] for a stone line, else label/value with "To Be Confirmed" for an empty value. */
function documentAttributes(line) {
  if (!line.category_id || !line.attribute_values) return [];
  let values;
  try {
    values = JSON.parse(line.attribute_values);
  } catch (e) {
    return [];
  }
  if (!values || typeof values !== 'object') return [];
  return Object.entries(values).map(([label, value]) => ({ label: String(label), value: String(value ?? '').trim() !== '' ? String(value) : 'To Be Confirmed' }));
}

/**
 * Owner decision D-257 Phase 0B (5 Nov 2026): the T&C clause sets a
 * category can name. Since Phase 1 the documents print a clause tagged
 * with a set only for orders whose categories use it (Natural Stone =
 * today's stone clauses); see termsClauseRepository.inClauseSets().
 */
const TC_CLAUSE_SETS = {
  natural_stone: "Natural stone clauses (today's)",
  general_goods: 'General goods clauses',
  engineering: 'Engineering goods clauses',
};
const MAX_QUALITY_DOCUMENTS = 10;

/** The units a category allows (upper case); [] = any unit. */
function allowedUnits(category) {
  const raw = String((category && category.allowed_units) ?? '').trim();
  return raw === '' ? [] : raw.split(',').map((u) => u.trim().toUpperCase()).filter((u) => u !== '');
}

/** The quality documents a category asks for on an order; [] = none. */
function qualityDocuments(category) {
  const raw = String((category && category.quality_documents) ?? '').trim();
  return raw === '' ? [] : raw.split(/\r\n|\r|\n/).map((d) => d.trim()).filter((d) => d !== '');
}

/** Reads the posted category settings. @returns {[object, string|null]} the settings, or the error */
async function parseSettings(body, knownUnits, packageTypes) {
  const hsCodeRepository = require('./hsCodeRepository');
  const known = knownUnits.map((u) => u.toUpperCase());
  const allowed = [];
  for (const raw of [].concat(body.allowed_units ?? [])) {
    const u = String(raw ?? '').trim().toUpperCase();
    if (u === '') continue;
    if (!known.includes(u)) return [{}, `Unit "${u}" is not on the Units list.`];
    if (!allowed.includes(u)) allowed.push(u);
  }
  const def = String(body.default_unit ?? '').trim().toUpperCase();
  if (def !== '' && !known.includes(def)) return [{}, `Unit "${def}" is not on the Units list.`];
  if (def !== '' && allowed.length > 0 && !allowed.includes(def)) return [{}, `The default unit ${def} must be one of the allowed units.`];
  const hs = String(body.default_hs_code ?? '').trim();
  if (hs !== '' && !(await hsCodeRepository.isActiveCode(hs))) return [{}, `HS code "${hs}" is not on the HS Code master list — add it there first (HS Codes, under Admin).`];
  const packing = String(body.packing_type ?? '').trim();
  if (packing !== '' && !packageTypes.includes(packing)) return [{}, 'Choose the packing type from the Package Types list.'];
  const docs = [];
  for (const raw of String(body.quality_documents ?? '').split(/\r\n|\r|\n/)) {
    const d = raw.trim();
    if (d === '') continue;
    if ([...d].length > 120) return [{}, `A quality document name can be at most 120 characters ("${d}").`];
    if (docs.map((x) => x.toLowerCase()).includes(d.toLowerCase())) return [{}, `"${d}" is listed twice — each quality document once.`];
    docs.push(d);
  }
  if (docs.length > MAX_QUALITY_DOCUMENTS) return [{}, `A category can ask for at most ${MAX_QUALITY_DOCUMENTS} quality documents.`];
  const tc = String(body.tc_clause_set ?? '').trim();
  if (tc !== '' && !Object.prototype.hasOwnProperty.call(TC_CLAUSE_SETS, tc)) return [{}, 'Choose the T&C clause set from the list.'];
  // D-270 (point 25): tonnes per CBM, for lines priced per Ton (stone 2.7).
  const [weight, weightError] = weightInput(body.weight_t_per_cbm);
  if (weightError !== null) return [{}, weightError];
  // D-402 (21 Nov 2026): the category's marine insurance rate (incl. breakage) and cover wording; empty = the defaults.
  const insRate = String(body.insurance_rate_pct ?? '').trim();
  if (insRate !== '' && (!/^\d{1,2}(\.\d{1,4})?$/.test(insRate) || Number(insRate) <= 0 || Number(insRate) > 5)) {
    return [{}, 'Insurance rate: a % above 0 and up to 5, up to 4 decimals (e.g. 0.30), or leave it empty for the default rate.'];
  }
  const insWording = String(body.insurance_cover_wording ?? '').trim();
  if ([...insWording].length > 80) {
    return [{}, 'Cover wording: up to 80 characters (e.g. ICC (A) incl. breakage).'];
  }
  return [{
    insurance_rate_pct: insRate !== '' ? Number(insRate).toFixed(4) : null,
    insurance_cover_wording: insWording !== '' ? insWording : null,
    weight_t_per_cbm: weight,
    default_unit: def !== '' ? def : null,
    allowed_units: allowed.length > 0 ? allowed.join(',') : null,
    default_hs_code: hs !== '' ? hs : null,
    packing_type: packing !== '' ? packing : null,
    quality_documents: docs.length > 0 ? docs.join('\n') : null,
    tc_clause_set: tc !== '' ? tc : null,
  }, null];
}

async function updateSettings(id, s) {
  await db.execute(
    'UPDATE product_categories SET default_unit = :du, allowed_units = :au, default_hs_code = :hs, packing_type = :pt, quality_documents = :qd, tc_clause_set = :tc, weight_t_per_cbm = :wt, insurance_rate_pct = :ir, insurance_cover_wording = :iw WHERE id = :id',
    {
      du: s.default_unit, au: s.allowed_units, hs: s.default_hs_code, pt: s.packing_type, qd: s.quality_documents, tc: s.tc_clause_set, wt: s.weight_t_per_cbm ?? null,
      ir: s.insurance_rate_pct ?? null, iw: s.insurance_cover_wording ?? null, id,
    },
  );
}

/** One line for the audit log: what the settings are. */
function settingsSummary(c) {
  const docs = qualityDocuments(c);
  return `unit ${c.default_unit || 'as today'} (allowed: ${c.allowed_units || 'any'})`
    + `; HS ${c.default_hs_code || '-'}; packing ${c.packing_type || '-'}`
    + `; quality documents: ${docs.length > 0 ? docs.join(', ') : 'none'}`
    + `; T&C ${c.tc_clause_set || '-'}`
    + `; weight per CBM ${c.weight_t_per_cbm !== null && c.weight_t_per_cbm !== undefined ? `${String(Number(c.weight_t_per_cbm))} t` : '-'}`
    + `; insurance ${c.insurance_rate_pct !== null && c.insurance_rate_pct !== undefined ? `${String(c.insurance_rate_pct).replace(/0+$/, '').replace(/\.$/, '')} %` : 'default rate'}`
    + (c.insurance_cover_wording ? ` (${c.insurance_cover_wording})` : '');
}

/** D-270 (point 25): a weight per CBM in tonnes (0.1 to 20, up to 3 decimals), or null when left empty. Returns [value, error]. */
function weightInput(raw) {
  const v = String(raw ?? '').trim();
  if (v === '') return [null, null];
  if (!/^\d{1,2}(\.\d{1,3})?$/.test(v) || Number(v) < 0.1 || Number(v) > 20) {
    return [null, 'Weight per CBM: tonnes from 0.1 to 20, up to 3 decimals (e.g. 2.7), or leave it empty.'];
  }
  return [Number(v).toFixed(3), null];
}

/**
 * D-257 0B: the attributes of a category's option on the order-line form —
 * its default HS code and unit (filled by app.js) and its allowed units
 * (checked by app.js). '' for Natural Stone, which stays as today.
 */
function lineOptionAttributes(category) {
  const esc = (v) => String(v).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/'/g, '&#039;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
  if (Number(category.is_system ?? 0) === 1) {
    // D-270 (point 25): Natural Stone's goods lines use its unit list (CBM, m², sq ft, PCS, Ton, RMT);
    // its HS code and unit defaults stay as today, and charge lines keep any unit.
    const stoneAllowed = allowedUnits(category);
    return stoneAllowed.length > 0 ? ` data-allowed-units="${esc(stoneAllowed.join(','))}" data-allowed-goods-only="1"` : '';
  }
  const fills = {};
  if (String(category.default_hs_code ?? '') !== '') fills.hs_code = String(category.default_hs_code);
  if (String(category.default_unit ?? '') !== '') fills.unit = String(category.default_unit);
  let out = Object.keys(fills).length > 0 ? ` data-fills="${esc(JSON.stringify(fills))}"` : '';
  const allowed = allowedUnits(category);
  if (allowed.length > 0) out += ` data-allowed-units="${esc(allowed.join(','))}"`;
  return out;
}

/**
 * D-257 0B: a new or edited order line in a category other than Natural
 * Stone takes the category's default HS code (goods) and unit when they
 * were left empty, and refuses a unit the category does not allow.
 * Natural Stone (and no category) is left exactly as today.
 * Changes body in place; returns the error, if any.
 */
async function applyLineDefaults(body) {
  const categoryId = parseInt(body.category_id, 10) || 0;
  const lineType = String(body.line_type ?? 'goods');
  if (lineType === 'service') return null;
  if (categoryId === 0) {
    // D-270 (point 25): a Natural Stone goods line uses one of the category's units.
    const sid = await require('./specRepository').systemCategoryId();
    const stone = sid ? await find(sid) : null;
    const stoneAllowed = stone ? allowedUnits(stone) : [];
    const stoneUnit = String(body.unit ?? '').trim().toUpperCase();
    if (lineType === 'goods' && stoneAllowed.length > 0 && stoneUnit !== '' && !stoneAllowed.includes(stoneUnit)) {
      return `Unit ${stoneUnit} is not one of the units for ${stone.name} (${stoneAllowed.join(', ')}) — the MD can add it in Products › Categories.`;
    }
    return null;
  }
  const category = await find(categoryId);
  if (!category || Number(category.is_system) === 1) return null;
  if (lineType === 'goods' && String(body.hs_code ?? '').trim() === '' && category.default_hs_code) body.hs_code = String(category.default_hs_code);
  if (String(body.unit ?? '').trim() === '' && category.default_unit) body.unit = String(category.default_unit);
  const allowed = allowedUnits(category);
  const unit = String(body.unit ?? '').trim().toUpperCase();
  if (allowed.length > 0 && unit !== '' && !allowed.includes(unit)) return `Unit ${unit} is not one of the units for ${category.name} (${allowed.join(', ')}).`;
  return null;
}

/**
 * D-491 (owner 4 Dec 2026, mockups 2026-12-04-d490-category-brand "approve and go ahead"): a category drop-down
 * grouped by brand — each brand's main categories with their sub-categories indented, company-wide ones last.
 * Port of ProductCategoryRepository::optionGroups.
 */
function optionGroups(rows, textKey = null) {
  const groups = new Map();
  for (const r of rows || []) {
    const brand = String(r.brand_name || '');
    const text = textKey !== null ? String(r[textKey]) : displayName(r);
    const level = r.level !== undefined && r.level !== null ? Number(r.level) : (r.parent_id ? 2 : 1);
    if (!groups.has(brand)) groups.set(brand, []);
    groups.get(brand).push({ id: Number(r.id), text: (level === 2 ? '\u00A0'.repeat(4) : '') + text, brand });
  }
  const out = [];
  for (const [brand, options] of groups) if (brand !== '') out.push({ label: brand, brand, options });
  if (groups.has('')) out.push({ label: 'Company-wide (no brand)', brand: '', options: groups.get('') });
  return out;
}

/**
 * D-435 / D-492: the categories a product may be put in (a brand manager: their brand's), plus the one it is in now
 * (its tree row, so its brand shows even outside the person's brand). name = the display name.
 * Port of ProductCategoryRepository::choicesFor; brandScope = associateBrands.userBrandId(req.user).
 */
async function choicesFor(currentId, brandScope) {
  const list = (await pickable(brandScope)).map((c) => ({ ...c, name: displayName(c) }));
  if (currentId !== null && currentId !== undefined && !list.some((c) => Number(c.id) === Number(currentId))) {
    const cur = (await tree()).find((c) => Number(c.id) === Number(currentId));
    if (cur) list.unshift({ ...cur, name: displayName(cur) });
  }
  return list;
}

/** D-495: a category's brand (a sub-category follows its main category): { id (null = company-wide), name ('' = company-wide) }. */
async function brandOf(categoryId) {
  if (categoryId === null || categoryId === undefined) return { id: null, name: '' };
  const c = (await tree()).find((x) => Number(x.id) === Number(categoryId));
  return c ? { id: c.brand_id ? Number(c.brand_id) : null, name: String(c.brand_name || '') } : { id: null, name: '' };
}

/** D-495: how a brand is named in a message ('' = company-wide). */
function brandLabel(name) { return name ? name : 'company-wide (no brand)'; }

/** D-491: the brand line under a category drop-down for the chosen category id (null / unknown = none chosen yet). */
function brandLine(groups, selected) {
  for (const g of groups || []) {
    for (const o of g.options) {
      if (selected !== null && selected !== undefined && selected !== '' && Number(selected) === Number(o.id)) {
        return o.brand === '' ? 'Brand: none — a company-wide category.' : `Brand: ${o.brand} (from the category)`;
      }
    }
  }
  return 'Brand: follows the category you choose.';
}

module.exports = {
  brandOf,
  brandLabel,
  choicesFor,
  optionGroups,
  brandLine,
  INHERITED, BRAND_PRICING, findOwn, displayName, tree, pickable, idsForBrand, setBrand, children,
  MAX_ATTRIBUTES, all, find, attributeLabels, nameTaken, create, update, parseLabels, setLineCategory, documentAttributes,
  TC_CLAUSE_SETS, MAX_QUALITY_DOCUMENTS, allowedUnits, qualityDocuments, parseSettings, updateSettings, settingsSummary, lineOptionAttributes, applyLineDefaults, weightInput,
};
