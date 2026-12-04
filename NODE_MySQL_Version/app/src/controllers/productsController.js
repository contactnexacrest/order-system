'use strict';
const productApproval = require('../services/productApproval'); // D-435
const brandsSvc = require('../services/associateBrands'); // D-435

const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const env = require('../config/env');
const flash = require('../helpers/flash');
const sniffMime = require('../helpers/sniffMime');
const auditLogRepository = require('../repositories/auditLogRepository');
const productRepository = require('../repositories/productRepository');
const productImageRepository = require('../repositories/productImageRepository');
const productSupplierRepository = require('../repositories/productSupplierRepository');
const productMiscChargeRepository = require('../repositories/productMiscChargeRepository');
const productService = require('../services/productService');
const productDuplicateService = require('../services/productDuplicateService');
const pricingService = require('../services/pricingService');
const pricingRepository = require('../repositories/pricingRepository');
const { round2 } = require('../helpers/money'); // HNT-L01: PHP round() (QA R11-N16)

/**
 * Port of App\Controllers\ProductController — the product catalogue
 * (docs/schema.sql Section U). Products are picked on order lines and used
 * for price checks; prices here are internal and never shown to buyers. A
 * used product is deactivated, never deleted (owner, 12 Nov 2026 — see remove()).
 *
 * Two visibility boundaries are enforced SERVER-SIDE (not just hidden in
 * the view), because both are real information-disclosure boundaries:
 *  - browse_product_catalog: without it, a user with only
 *    view_product_catalog gets a search box and no full-list query ever
 *    runs for them (see index()).
 *  - view_product_pricing: without it, pricing/supplier/misc-charge data
 *    is stripped out of the objects passed to the view, not merely hidden
 *    with CSS (see index() and show()).
 */

const ALLOWED_MIME = { 'image/png': 'png', 'image/jpeg': 'jpg' };
const MAX_BYTES = 5 * 1024 * 1024; // 5MB

/**
 * Owner decision D-245: [sees the full build-up, sees only the quote and lowest price].
 * The build-up needs view_price_buildup; the two prices need the selling-price money class.
 */
function pricingPerms(req) {
  const p = req.permissions || {};
  const full = !!p.view_price_buildup;
  return { canBuildup: full, canStaffPrice: !full && !!p.view_selling_prices };
}

const trimOverride = (v) => (v === null || v === undefined ? '' : String(v).replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, ''));

function perms(req) {
  const p = req.permissions || {};
  return {
    canBrowse: !!p.browse_product_catalog,
    // Owner points 6/15: prices only for people who may also see selling prices.
    canViewPricing: !!p.view_product_pricing && !!p.view_selling_prices,
    canManage: !!p.manage_product_catalog,
  };
}

async function index(req, res) {
  const { canBrowse, canViewPricing, canManage } = perms(req);

  const query = String(req.query.q || '').trim();
  const searched = query !== '';
  // Owner (12 Nov 2026): "Active (n) · Inactive (n) · All (n)" — on the full list and on a search.
  const status = productRepository.statusFilter(req.query.status || 'active');
  let statusCounts = null;

  let products;
  // D-435: a brand manager sees their brand's products and the company-wide ones; anyone may filter by brand and category.
  const [scopeSql, catalogFilter] = await catalogScope(req);
  if (searched) statusCounts = await productRepository.statusCounts(query, scopeSql);
  else if (canBrowse) statusCounts = await productRepository.statusCounts(null, scopeSql);
  // D-362 (13 Nov 2026, owner request): a tab or filter chip with 0 products opens Active
  // instead (All when Active is 0 too); the flash message is kept for the next page.
  if (statusCounts !== null) {
    const open = productRepository.openTab(status, statusCounts);
    if (open !== status) {
      res.redirect(`/products?status=${open}${searched ? `&q=${encodeURIComponent(query)}` : ''}${catalogFilter.qs}`);
      return;
    }
  }
  if (searched) {
    products = await productRepository.search(query, status, scopeSql);
  } else if (canBrowse) {
    products = await productRepository.listing(status, null, scopeSql);
  } else {
    // Search-only user with no query submitted yet — no full-list query
    // executes at all. This is the actual enforcement point; everything
    // else here is just what gets rendered.
    products = [];
  }
  // An inactive product says where it is used, so it is clear whether it may be deleted.
  const pcr = require('../repositories/productCategoryRepository');
  const catLabels = {};
  const catBrand = {};
  for (const c of await pcr.tree()) { catLabels[Number(c.id)] = pcr.displayName(c) + (c.brand_name ? ` · ${c.brand_name}` : ''); catBrand[Number(c.id)] = String(c.brand_name || ''); }
  for (const product of products) {
    product.brand_name = product.category_id ? (catBrand[Number(product.category_id)] || '') : ''; // D-495
    product.category_label = product.category_id ? (catLabels[Number(product.category_id)] || '') : ''; // D-435
    if (!Number(product.is_active)) {
      product.usage = await productRepository.usage(product.id);
      product.usage_text = productRepository.usageText(product.usage);
      product.delete_refusal = productRepository.deleteRefusal(product, product.usage);
    }
  }

  // Owner decision D-245 (4 Nov 2026): the price build-up for MD/ED; the quote price and
  // lowest price for anyone who may see selling prices. Worked out before anything is stripped.
  const { canBuildup, canStaffPrice } = pricingPerms(req);
  if (canBuildup || canStaffPrice) {
    const s = await pricingService.settings();
    const program = await pricingService.programOn();
    const levels = await pricingRepository.levels(true);
    for (const product of products) {
      const pr = await pricingService.forProduct(product, levels, s, program);
      product.pricing = canBuildup ? pr : { build: pr.build === null ? null : { staff_quote: pr.build.staff_quote, staff_floor: pr.build.staff_floor } };
      // D-256: products with something to fix before they can be priced are flagged.
      product.ready_to_fix = canBuildup ? (await pricingService.readiness(product, s)).to_fix : 0;
    }
  }

  // D-361 (mockup products_now_vs_after.png): every row says where the product stands — Configured /
  // Not configured / No active supplier / No supplier yet — for everyone; the supplier prices (count,
  // lowest – highest, configured base price) only for people who may see purchase prices.
  const canSeeHeadlineFob = canViewPricing && !!(req.permissions || {}).view_purchase_prices;
  const supplierOffers = require('../services/supplierOffers');
  const s361 = await pricingService.settings();
  for (const product of products) {
    const row = await supplierOffers.productRow(product, s361);
    product.standing = row.status;
    if (canSeeHeadlineFob) product.offers_view = row;
    // D-365: "per <unit>" under the name and "/ <unit>" after the staff quote.
    product.unit_short = require('../services/lineUnits').label(String(product.reference_unit || '')) || 'unit';
    product.name_sub = [String(product.hs_code || ''), String(product.origin || '')].filter((v) => v.trim() !== '').concat([`per ${product.unit_short}`]).join(' · ');
    // Not configured: no selling price is shown or offered yet (the USD columns show "—").
    if (!row.status.configured && !row.status.no_supplier_yet && product.pricing) {
      product.pricing.build = null;
      product.pricing.missing = 'Not configured yet.';
    }
  }
  if (!canSeeHeadlineFob) {
    // Strip pricing data out of the response entirely — not just hidden in
    // the view — for roles without view_product_pricing.
    for (const product of products) {
      delete product.default_factory_cost;
      delete product.default_transportation_cost;
      delete product.default_packing_cost;
      delete product.default_loading_cost;
      delete product.default_cha_cost;
      delete product.configured_base_price_inr;
    }
  }
  const pm = req.permissions || {};
  const canLinkPrices = !!pm.record_market_prices || !!pm.manage_suppliers;

  res.renderView('products/index', {
    products,
    catalogFilter, // D-435: brand / category filter
    allBrandsUser: brandsSvc.userBrandId(req.user) === null, // D-495: may move products to another brand
    moveGroups: pcr.optionGroups(await pcr.pickable(brandsSvc.userBrandId(req.user))), // D-491
    query,
    searched,
    status,
    statusCounts,
    canBrowse,
    canViewPricing: canSeeHeadlineFob,
    canManage,
    canBuildup,
    canStaffPrice,
    // D-304 (point 14): the rate line (build-up viewers) and "≈ USD" under the supplier price (product editors).
    fx: canBuildup || (canSeeHeadlineFob && canManage) ? await require('../services/fxRateService').current() : null,
    canFixHs: canManage,
    // D-361: "Link suppliers" is gone from this page (the old route still works); "Link these prices
    // (N)" while legacy supplier prices still need a supplier record; "Go to Suppliers".
    canLinkPrices,
    unlinkedCount: canLinkPrices ? await supplierOffers.unlinkedCount() : 0,
    canGoSuppliers: !!pm.manage_suppliers,
    canLinkSupplier: !!pm.manage_suppliers && !!pm.record_market_prices,
    canEditPrice: !!pm.record_market_prices,
    everCount: Number(((await require('../config/db').queryOne('SELECT COUNT(*) AS n FROM catalog_products')) || {}).n || 0),
    canPriceRules: canBuildup || !!(req.permissions || {}).manage_pricing,
    canPricingSettings: canBuildup || !!(req.permissions || {}).manage_pricing,
    // D-365: "Show all columns" — ?cols=all without JavaScript; remembered per user in the browser.
    showAll: String(req.query.cols || '') === 'all',
    prefUser: Number((req.user || {}).id || 0),
    // D-384 (18 Nov 2026): each product's "Sold as" (its ticked specifications), one query for the page.
    soldAs: await require('../services/productForms').soldAsByProduct(products.map((p) => Number(p.id))),
    ...catalogueUnits(products),
  }, 'layout/base');
}

/** D-304: one unit in the column headers when every row shares it, else "unit" and a unit per row. */
function catalogueUnits(products) {
  const units = [...new Set(products.map((p) => String(p.reference_unit || '') || 'unit'))];
  return { headerUnit: units.length === 1 ? units[0] : 'unit', unitPerRow: units.length > 1 };
}

/**
 * D-302 (point 11): the HS code is picked from the HS Code Master List, pre-filled with the
 * category's default; people with manage_hs_codes may add a code there. D-300: the product's
 * CHA + transport default and its own price rules.
 */
async function formExtras(req, product) {
  const productSpecs = require('../services/productSpecs');
  const specRepository = require('../repositories/specRepository');
  const categoryId = product ? await productSpecs.categoryIdFor(product) : await specRepository.systemCategoryId();
  const category = categoryId ? await require('../repositories/productCategoryRepository').find(categoryId) : null;
  const p = req.permissions || {};
  return {
    hsCodes: await require('../repositories/hsCodeRepository').active(),
    categoryDefaultHs: String((category && category.default_hs_code) || ''),
    // D-492: Edit details offers the category (grouped by brand, D-491); the brand follows it.
    categoryWasBrand: product ? (await require('../repositories/productCategoryRepository').brandOf(categoryId)).name : '', // D-495
    categoryGroups: product ? require('../repositories/productCategoryRepository').optionGroups(
      await require('../repositories/productCategoryRepository').choicesFor(categoryId, brandsSvc.userBrandId(req.user)), 'name') : [],
    categoryName: String((category && category.name) || ''),
    categoryId: categoryId || null,
    canManageHs: !!p.manage_hs_codes,
    canManagePricing: !!p.manage_pricing,
    categoryRules: category || {},
    // D-335: "Costs to FOB" and the price rules in effect for this product (category's, or its own).
    fobForm: await fobFormView(product, categoryId),
  };
}

/** D-335: what "Costs to FOB" and "Price rules in effect for this product" show (same as PHP _form.php). */
async function fobFormView(product, categoryId) {
  const tp = require('../services/thicknessPrices');
  const pr = await tp.rules(product || { id: 0, category_id: categoryId });
  const has = (k) => !!product && product[k] !== null && product[k] !== undefined;
  const chaV = has('cha_transport_per_container') ? Number(product.cha_transport_per_container) : null;
  const fit = tp.chaPerCbm(chaV, Number(pr.container_cbm), pr.container_max_t, pr.t_per_cbm);
  const fmt2 = (v) => Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const rows = [];
  for (const r of pr.rows) {
    if (Number(r.mm) === Number(pr.base_mm)) continue;
    rows.push({ rule: `${r.mm} mm`, value: `${pr.base_mm} mm ${r.pct < 0 ? '−' : '+'} ${tp.fmt(Math.abs(r.pct))} %`, own: pr.own.includes(r.option) });
  }
  if (pr.k !== null && pr.k !== undefined) rows.push({ rule: `${pr.cbm_from} mm and above, per CBM`, value: `${pr.base_mm} mm price per SQM × ${tp.fmt(pr.k)}`, own: has('thick_k_factor') });
  rows.push({ rule: 'Container', value: `${tp.fmt(pr.container_cbm)} CBM · max ${tp.fmt(pr.container_max_t)} t`, own: has('container_cbm') || has('container_max_t') });
  return {
    chaHint: `÷ ${tp.fmt(round2(fit.fits_cbm))} CBM per container${fit.per_cbm !== null ? ` = ₹${fmt2(fit.per_cbm)} per CBM` : ''}${fit.by_weight ? ' (the weight limit is reached first)' : ''}`,
    packV: has('default_packing_cost') || has('default_loading_cost') ? (Number(product.default_packing_cost || 0) + Number(product.default_loading_cost || 0)).toFixed(2) : '',
    rows, hasOwn: has('thick_k_factor') || has('container_cbm') || has('container_max_t'),
    cbmFrom: pr.cbm_from, baseMm: pr.base_mm,
  };
}

/** D-300: the CHA + transport default (product editors) and the product's own rules (MD only): [fields, error]. */
function readPriceRuleFields(req) {
  const body = req.body || {};
  const out = {};
  let spec = { cha_transport_per_container: ['CHA + transport per container (₹)', 0, 9999999999, 2] };
  // D-335: "Use own rules for this product" switched off = the category's rules (own values cleared).
  if ((req.permissions || {}).manage_pricing && body.own_rules_shown && !body.own_rules) {
    Object.assign(out, { thick_k_factor: null, container_cbm: null, container_max_t: null });
    spec = { cha_transport_per_container: spec.cha_transport_per_container };
  } else if ((req.permissions || {}).manage_pricing) {
    Object.assign(spec, { thick_k_factor: ['50 mm and above: 20 mm price per SQM ×', 1, 1000, 3], container_cbm: ['Container holds (CBM)', 0.5, 100, 2],
      container_max_t: ['Container maximum (tonnes)', 1, 100, 2] });
  }
  const packing = String(body.packing_loading_cost ?? '').trim();
  if (packing !== '' && !/^\d{1,10}(\.\d{1,2})?$/.test(packing)) {
    return [{}, 'Packing + loading per unit (₹): enter a number with at most 2 decimals, or leave it empty.'];
  }
  for (const [key, [lbl, min, max, dec]] of Object.entries(spec)) {
    if (!Object.prototype.hasOwnProperty.call(body, key)) continue;
    const v = String(body[key]).trim();
    if (v === '') {
      out[key] = null;
      continue;
    }
    if (!new RegExp(`^\\d{1,10}(\\.\\d{1,${dec}})?$`).test(v) || Number(v) < min || Number(v) > max) {
      return [{}, `${lbl}: enter a number from ${min} to ${max} with at most ${dec} decimals, or leave it empty for the category's value.`];
    }
    out[key] = Number(v).toFixed(dec);
  }
  return [out, null];
}

/** D-302: only a code from the HS Code Master List — so an order line can always use it. */
async function hsMasterError(req, code) {
  if (code === '' || (await require('../repositories/hsCodeRepository').isActiveCode(code))) return null;
  return `HS code "${code}" is not on the HS Code Master List — pick one from the list${(req.permissions || {}).manage_hs_codes ? ', or add it with "+ Add a new HS code".' : ' (ask someone who manages HS codes to add it).'}`;
}

async function create(req, res) {
  res.renderView('products/create', {
    product: null,
    referenceUnits: await require('../repositories/lookupRepository').dropdownOptions('unit'),
    ...(await formExtras(req, null)),
  }, 'layout/base');
}

async function store(req, res) {
  const data = readProductForm(req);
  const [ruleFields, ruleError] = readPriceRuleFields(req);
  const error = validateProduct(data) || (await hsMasterError(req, data.hs_code)) || (await applySellingUnit(req, data)) || ruleError;
  if (error) {
    flash.set(req, 'error', error);
    flash.setOld(req, req.body || {});
    res.redirect('/products/create');
    return;
  }

  const user = req.user;
  const id = await productRepository.create(data, user.id);
  await productRepository.setPriceRuleFields(id, ruleFields);
  await auditLogRepository.log(user.id, 'PRODUCT_CREATED', 'products', id, null, null, data.name);
  await productApproval.afterCreate(id, user.id, user); // D-435
  flash.set(req, 'success', (await productApproval.needsApproval(user))
    ? 'Product added. It waits for approval (Approvals › New products) before it can be quoted or seen by associates.'
    : 'Product added to the catalog.');
  res.redirect(`/products/${id}`);
}

async function show(req, res) {
  const { canViewPricing, canManage } = perms(req);

  const id = parseInt(req.params.id, 10) || 0;
  const details = await productService.getProductWithDetails(id);
  if (!details.product) {
    res.status(404).send('Product not found.');
    return;
  }

  // Owner decision D-245 (4 Nov 2026): see index().
  const { canBuildup, canStaffPrice } = pricingPerms(req);
  let pricingFull = null;
  let pricingStaff = null;
  if (canBuildup || canStaffPrice) {
    const pr = await pricingService.forProduct(details.product);
    if (canBuildup) {
      pricingFull = pr;
      // D-441 (mockup B2): the prices in every destination market, this product's own market values and the pop-up's numbers.
      const markets = require('../services/destinationMarkets');
      if (pr.build) pricingFull.marketTable = await markets.productTable(details.product, pr.build);
      pricingFull.marketOwn = await markets.overrides('product', Number(details.product.id));
      // D-493: the Option 2 (per-client rate card) rows of the Associates table.
      { const pr2 = pr.price_rule || await require('../services/associateRules').companyPriceRule();
        pricingFull.option2 = await require('../services/associateRateCard').productRows(pr.levels || [], pr2 && pr2.rule === 'fixed' && pr2.pct !== null ? Number(pr2.pct) : null); }
      pricingFull.marketList = Object.entries(await markets.markets()).filter(([c]) => c !== 'standard').map(([code, m]) => ({ code, name: m.name }));
      pricingFull.explainer = await require('./destinationMarketController').explainerData(pr.build ? { cost: pr.build.cost, margin: Number(pr.effective.margin_pct),
        reserve: Number(pr.effective.incentive_value ?? 15), buffer: Number(pr.effective.buffer_pct) } : null);
    }
    else pricingStaff = { build: pr.build === null ? null : { staff_quote: pr.build.staff_quote, staff_floor: pr.build.staff_floor } };
  }
  // Supplier prices are the cost the selling price is built from — only people who may see
  // purchase prices get the supplier list and misc charges.
  const canSeeSuppliers = canViewPricing && !!(req.permissions || {}).view_purchase_prices;
  if (!canSeeSuppliers) {
    details.suppliers = [];
    details.misc_charges = [];
  }
  if (!canViewPricing) {
    delete details.product.default_factory_cost;
    delete details.product.default_transportation_cost;
    delete details.product.default_packing_cost;
    delete details.product.default_loading_cost;
    delete details.product.default_cha_cost;
    details.suppliers = [];
    details.misc_charges = [];
  }

  // Owner decision D-256 (5 Nov 2026): "Pricing ready?" (Procurement sees only the
  // supplier-price lines) and "Try a price" (people who may see the build-up).
  const perm = req.permissions || {};
  const canTry = canBuildup || !!perm.manage_pricing;
  let readiness = null;
  if (canTry || perm.record_market_prices) {
    readiness = await pricingService.readiness(details.product);
    if (!canTry) {
      readiness.items = readiness.items.filter((i) => i.supplier);
      readiness.to_fix = pricingService.countToFix(readiness.items); // D-365: information lines never count
    }
  }
  let tryPrice = null;
  if (canTry) {
    const productSpecs = require('../services/productSpecs');
    const offered = await productSpecs.offered(details.product);
    // try[specId]=optionId, read from the raw query string: Express's qs would squash
    // numeric keys such as try[3] into a gap-less list and lose which specification they belong to.
    const sel = {};
    const rawQuery = String(req.originalUrl || '').split('?')[1] || '';
    for (const [k, v] of new URLSearchParams(rawQuery)) {
      const m = /^try\[(\d+)\]$/.exec(k);
      if (m) sel[m[1]] = String(v);
    }
    // The Thickness select starts on "Supplier's base price": no thickness chosen, so the
    // supplier row's own BASE is priced (D-335) — the same figure as the product list.
    const thickSpec = offered.find((sp) => sp.kind === 'thickness');
    const thick = thickSpec ? Number(thickSpec.id) : null;
    let baseLabel = null;
    if (thick !== null) {
      if ((sel[thick] ?? '') === '') sel[thick] = productSpecs.SUPPLIER_BASE;
      const ps = await pricingService.pricingSupplier(Number(details.product.id));
      if (ps !== null && (ps.price_basis || '') === 'grid') {
        const thicknessPrices = require('../services/thicknessPrices');
        const r = await thicknessPrices.rules(details.product);
        baseLabel = thicknessPrices.label(thicknessPrices.baseOf(ps, r), Number(r.cbm_from));
      }
    }
    const baseOption = `Supplier's base price${baseLabel !== null ? ` (${baseLabel})` : ''}`;
    const p = offered.length ? await pricingService.forProduct(details.product, null, null, null, sel) : null;
    if (p !== null) {
      const map = p.spec ? p.spec.map : {};
      const specs = offered.map((sp) => ({
        id: sp.id, name: sp.name,
        baseOption: Number(sp.id) === thick ? baseOption : null,
        baseSelected: map[sp.id] === undefined,
        options: sp.options.map((o) => ({ id: o.id, name: o.name, selected: map[sp.id] !== undefined && Number(map[sp.id]) === Number(o.id),
          change: o.change_type === 'none' ? 'base' : productSpecs.changeLabel(String(o.change_type), o.value !== null ? Number(o.value) : null) })),
      }));
      let opts = [];
      let charges = [];
      let basis = 'unit';
      if (p.build !== null) {
        const adj = p.spec.adj;
        basis = adj.basis;
        charges = adj.charges;
        opts = adj.lines.map((l) => `${l.option} ${l.kind === 'exact' ? '(in the exact price)' : l.kind === 'included' ? '(included in base price)'
          : l.kind === 'pct' ? productSpecs.changeLabel('pct', Number(l.value)) : `+USD ${Number(l.usd_effect).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}${l.converted ? ' per CBM' : ''}`}`);
      }
      tryPrice = { specs, p, opts, charges, basis, otherLabel: pricingService.modeLabel(p.effective.other_mode, p.effective.other_value),
        marginLabel: pricingService.pct(p.effective.margin_pct), bufferLabel: pricingService.pct(p.effective.buffer_pct) };
    }
  }

  // Owner decision D-339: "Prices in other units" (read-only, nothing stored) — the supplier price for
  // people who may see purchase prices, the staff quote and floor for people who see selling prices,
  // every associate level for people who see the price build-up (MD / ED).
  const unitMay = { supplier: canSeeSuppliers, staff: canBuildup || canStaffPrice, levels: canBuildup };
  const unitPrices = Object.values(unitMay).includes(true) ? await require('../services/unitPrices').card(details.product, unitMay) : null;

  const usage = await productRepository.usage(id);
  res.renderView('products/show', {
    productConfigured: require('../services/supplierOffers').isConfigured(details.product), // D-361
    // D-358: "Copied from …" while a product made by Duplicate is still inactive.
    copiedFrom: details.product.is_active ? null : await productDuplicateService.copiedFrom(id),
    unitPrices,
    usage,
    usageText: productRepository.usageText(usage),
    deleteRefusal: productRepository.deleteRefusal(details.product, usage),
    readiness,
    tryPrice,
    product: details.product,
    images: details.images,
    suppliers: details.suppliers,
    miscCharges: details.misc_charges,
    canViewPricing,
    canManage: canManage && (await brandsSvc.refusalForPath(`/products/${id}`, 'POST', req.user)) === null, // D-435: company-wide = view only for a brand manager
    approvalRefusal: productApproval.refusal(details.product, req.user.id, req.permissions),
    canSeeSuppliers,
    pricingFull,
    pricingStaff,
    canManagePricing: !!(req.permissions || {}).manage_pricing,
    canMarketPrices: !!(req.permissions || {}).record_market_prices || canBuildup,
    // D-300 (point 12): the category's price rules page; "own rule" when the product has its own values.
    productCategoryId: await require('../services/productSpecs').categoryIdFor(details.product),
    pricingOverrideValues: {
      margin: trimOverride(details.product.pricing_margin_pct),
      buffer: trimOverride(details.product.pricing_buffer_pct),
      other: trimOverride(details.product.pricing_other_cost_value),
      incentive: trimOverride(details.product.pricing_incentive_value),
    },
  }, 'layout/base');
}

async function edit(req, res) {
  const id = parseInt(req.params.id, 10) || 0;
  const product = await productRepository.find(id);
  if (!product) {
    res.status(404).send('Product not found.');
    return;
  }
  res.renderView('products/edit', {
    product,
    referenceUnits: await require('../repositories/lookupRepository').dropdownOptions('unit'),
    ...(await formExtras(req, product)),
  }, 'layout/base');
}

/**
 * D-492 (owner 4 Dec 2026): the category posted by Edit details. Unchanged or not posted = [null, null, null].
 * A change needs a category the person may use (a brand manager: their brand's, D-435) and a reason of 10+ characters.
 * Port of ProductController::readCategoryChange.
 */
async function readCategoryChange(req, product) {
  const body = req.body || {};
  if (body.category_id === undefined) return [null, null, null];
  const next = parseInt(body.category_id, 10) || 0;
  const current = await require('../services/productSpecs').categoryIdFor(product);
  if (next === Number(current || 0)) return [null, null, null];
  const pcr = require('../repositories/productCategoryRepository');
  const allowed = (await pcr.choicesFor(current, brandsSvc.userBrandId(req.user))).map((c) => Number(c.id));
  if (next <= 0 || !allowed.includes(next)) return [null, null, 'Choose one of the categories in the list.'];
  // D-495: within the same brand a change is free; to another brand it needs a reason (Audit Log).
  const reason = String(body.category_reason || '').trim();
  const crosses = (await pcr.brandOf(current)).id !== (await pcr.brandOf(next)).id;
  if (crosses && [...reason].length < 10) return [null, null, 'Give a reason for moving this product to another brand (at least 10 characters).'];
  return [next, reason || null, null];
}

async function update(req, res) {
  const id = parseInt(req.params.id, 10) || 0;
  const product = await productRepository.find(id);
  if (!product) {
    res.status(404).send('Product not found.');
    return;
  }

  const data = readProductForm(req, product);
  const [ruleFields, ruleError] = readPriceRuleFields(req);
  const [newCategory, categoryReason, categoryError] = await readCategoryChange(req, product); // D-492
  const error = validateProduct(data) || (await hsMasterError(req, data.hs_code)) || (await applySellingUnit(req, data)) || ruleError || categoryError;
  if (error) {
    flash.set(req, 'error', error);
    res.redirect(`/products/${id}/edit`);
    return;
  }

  const user = req.user;
  await productRepository.update(id, data, user.id);
  if (newCategory !== null) { // D-492: the category (and so the brand) changed on Edit details, with a reason
    await require('../config/db').execute('UPDATE catalog_products SET category_id = :c, updated_by = :u WHERE id = :id', { c: newCategory, u: user.id, id });
    await auditLogRepository.log(user.id, 'PRODUCT_CATEGORY_MOVED', 'catalog_products', id, 'category_id', String(product.category_id ?? ''), String(newCategory), categoryReason);
  }
  for (const [k, v] of Object.entries(ruleFields)) {
    const old = product[k] ?? null;
    if ((old === null) !== (v === null) || (old !== null && Number(old) !== Number(v))) {
      await auditLogRepository.log(user.id, 'PRODUCT_PRICE_RULE_CHANGED', 'products', id, k, old === null ? 'category' : String(old), v ?? 'category');
    }
  }
  await productRepository.setPriceRuleFields(id, ruleFields);
  await auditLogRepository.log(user.id, 'PRODUCT_UPDATED', 'products', id, null, null, data.name);
  flash.set(req, 'success', 'Product updated.');
  res.redirect(`/products/${id}`);
}

/**
 * Owner decision D-358 (13 Nov 2026): GET /products/:id/duplicate — the confirm screen: the
 * name of the copy (pre-filled "<name> (copy)"), what is copied (with real counts), what is not,
 * and that the copy starts as Inactive.
 */
async function duplicateForm(req, res) {
  const id = parseInt(req.params.id, 10) || 0;
  const product = await productRepository.find(id);
  if (!product) {
    res.status(404).send('Product not found.');
    return;
  }
  await renderDuplicate(res, product, await productDuplicateService.proposedName(product.name), null);
}

/** D-358: POST /products/:id/duplicate — copies the product and every row that belongs to it, in one transaction. */
async function duplicate(req, res) {
  const id = parseInt(req.params.id, 10) || 0;
  const product = await productRepository.find(id);
  if (!product) {
    res.status(404).send('Product not found.');
    return;
  }
  const name = String((req.body || {}).name || '').trim();
  const error = await productDuplicateService.nameError(name);
  if (error !== null) {
    res.status(422);
    await renderDuplicate(res, product, name, error);
    return;
  }
  let newId;
  try {
    newId = await productDuplicateService.duplicate(id, name, req.user.id);
    await productApproval.afterCreate(newId, req.user.id, req.user); // D-435
  } catch (e) {
    require('../helpers/logger').error('PRODUCT_DUPLICATE_FAILED', e);
    res.status(500);
    await renderDuplicate(res, product, name, 'The copy could not be made — nothing was saved. Please try again.');
    return;
  }
  flash.set(req, 'success', `Copy "${name}" created as Inactive.`);
  res.redirect(`/products/${newId}`);
}

async function renderDuplicate(res, product, name, error) {
  res.renderView('products/duplicate', {
    product,
    name,
    nameError: error,
    counts: await productDuplicateService.counts(Number(product.id)),
    takenNames: await productDuplicateService.allNames(),
  });
}

async function remove(req, res) {
  const id = parseInt(req.params.id, 10) || 0;
  const product = await productRepository.find(id);
  if (!product) {
    res.status(404).send('Product not found.');
    return;
  }

  // Owner (12 Nov 2026): only an inactive product that is not used anywhere is deleted —
  // checked here, not only by hiding the button.
  const refusal = productRepository.deleteRefusal(product, await productRepository.usage(id));
  if (refusal !== null) {
    flash.set(req, 'error', `Not deleted: ${refusal}`);
    res.redirect(`/products/${id}`);
    return;
  }

  const user = req.user;
  await productRepository.remove(id);
  await auditLogRepository.log(user.id, 'PRODUCT_DELETED', 'products', id, null, product.name, null);
  flash.set(req, 'success', `Product "${product.name}" deleted.`);
  res.redirect('/products?status=inactive');
}

async function setActive(req, res, active) {
  const id = parseInt(req.params.id, 10) || 0;
  const product = await productRepository.find(id);
  if (!product) {
    res.status(404).send('Product not found.');
    return;
  }
  // D-362: from the list, back to the tab the user was on (posted as status / q).
  const body = req.body || {};
  const fromList = body.return_to === 'list';
  const tab = productRepository.statusFilter(body.status || (active ? 'inactive' : 'active'));
  const q = String(body.q || '').trim();
  const qs = q !== '' ? `&q=${encodeURIComponent(q)}` : '';
  let back = fromList ? `/products?status=${tab}${qs}` : `/products/${id}`;
  if (!!Number(product.is_active) === active) {
    flash.set(req, 'success', `Product "${product.name}" is already ${active ? 'active' : 'inactive'}.`);
    res.redirect(back);
    return;
  }
  // D-361 (plan rule 4): a product is switched Active only when it is configured with at least one
  // active supplier offer, or it is a product from before 13b with no supplier yet.
  if (active) {
    const st = await require('../services/supplierOffers').status(product);
    if (!st.can_activate) {
      flash.set(req, 'error', `Product "${product.name}" cannot be switched Active yet: ${st.reason}`);
      res.redirect(back);
      return;
    }
  }
  const user = req.user;
  await productRepository.setActive(id, active, user.id);
  await auditLogRepository.log(user.id, active ? 'PRODUCT_REACTIVATED' : 'PRODUCT_DEACTIVATED', 'products', id, 'is_active', active ? '0' : '1', active ? '1' : '0');
  flash.set(req, 'success', active
    ? `Product "${product.name}" is active again — it shows in the list and can be picked on order lines.`
    : `Product "${product.name}" is deactivated — it is hidden from the active list and cannot be picked on new order lines.`);
  if (fromList) {
    // D-362 (13 Nov 2026, owner request): when the tab the user was on is now empty, open the
    // tab that now holds the product — Active after Reactivate, Inactive after Deactivate.
    const counts = await productRepository.statusCounts(q !== '' ? q : null);
    if (Number(counts[tab] || 0) === 0) {
      let to = active ? 'active' : 'inactive';
      if (Number(counts[to] || 0) === 0) to = productRepository.openTab(tab, counts);
      back = `/products?status=${to}${qs}`;
    }
  }
  res.redirect(back);
}

/** Owner (12 Nov 2026): POST /products/:id/reactivate — back in the active list and the order-line picker. */
async function reactivate(req, res) {
  await setActive(req, res, true);
}

/** Owner (12 Nov 2026): POST /products/:id/deactivate — hidden from the active list and the order-line picker; nothing is deleted. */
async function deactivate(req, res) {
  await setActive(req, res, false);
}

async function uploadImage(req, res) {
  const productId = parseInt(req.params.id, 10) || 0;
  const product = await productRepository.find(productId);
  if (!product) {
    res.status(404).send('Product not found.');
    return;
  }

  if (!req.file) {
    flash.set(req, 'error', 'No file was uploaded, or the upload failed.');
    res.redirect(`/products/${productId}`);
    return;
  }

  const file = req.file; // multer memoryStorage: { buffer, size, originalname, mimetype }
  if (file.size > MAX_BYTES) {
    flash.set(req, 'error', 'File too large (max 5MB).');
    res.redirect(`/products/${productId}`);
    return;
  }

  const mime = sniffMime.sniff(file.buffer);
  if (!mime || !ALLOWED_MIME[mime]) {
    flash.set(req, 'error', 'Unsupported file type. Use PNG or JPG.');
    res.redirect(`/products/${productId}`);
    return;
  }

  const ext = ALLOWED_MIME[mime];
  const storageBase = env.storageBasePath();
  const targetDir = path.join(storageBase, 'products', String(productId), 'images');
  fs.mkdirSync(targetDir, { recursive: true });

  const stamp = new Date().toISOString().replace(/[-:T]/g, '').slice(0, 15);
  const filename = `img_${stamp}_${crypto.randomBytes(4).toString('hex')}.${ext}`;
  const targetPath = path.join(targetDir, filename);

  fs.writeFileSync(targetPath, file.buffer);

  const user = req.user;
  const imageId = await productImageRepository.create(productId, targetPath, mime, user.id);
  await auditLogRepository.log(user.id, 'PRODUCT_IMAGE_UPLOADED', 'product_images', imageId, null, null, targetPath);
  flash.set(req, 'success', 'Image uploaded.');
  res.redirect(`/products/${productId}`);
}

async function deleteImage(req, res) {
  const imageId = parseInt(req.params.imageId, 10) || 0;
  const image = await productImageRepository.find(imageId);
  if (!image) {
    flash.set(req, 'error', 'Image not found.');
    res.redirect('/products');
    return;
  }

  const productId = image.product_id;
  const user = req.user;
  await productImageRepository.remove(imageId);
  if (fs.existsSync(image.server_path)) {
    try { fs.unlinkSync(image.server_path); } catch (e) { /* best-effort, same as PHP's @unlink */ }
  }
  await auditLogRepository.log(user.id, 'PRODUCT_IMAGE_DELETED', 'product_images', imageId, null, image.server_path, null);
  flash.set(req, 'success', 'Image removed.');
  res.redirect(`/products/${productId}`);
}

/** Streams a product image file — storage lives outside the web root, exactly like assetController.preview(). */
async function viewImage(req, res) {
  const imageId = parseInt(req.params.imageId, 10) || 0;
  const image = await productImageRepository.find(imageId);
  if (!image || !fs.existsSync(image.server_path)) {
    res.status(404).end();
    return;
  }
  res.set('Content-Type', image.mime_type || 'application/octet-stream');
  res.set('Cache-Control', 'private, max-age=60');
  fs.createReadStream(image.server_path).pipe(res);
}

async function addSupplier(req, res) {
  const productId = parseInt(req.params.id, 10) || 0;
  const product = await productRepository.find(productId);
  if (!product) {
    res.status(404).send('Product not found.');
    return;
  }

  const data = readSupplierForm(req);
  data.product_id = productId;
  const error = validateSupplier(data, null, req.body);
  if (error) {
    flash.set(req, 'error', error);
    res.redirect(`/products/${productId}`);
    return;
  }

  const user = req.user;
  const supplierId = await productSupplierRepository.create(data, user.id);
  if (data.is_primary) {
    await productService.setPrimarySupplier(productId, supplierId);
  }
  await auditLogRepository.log(user.id, 'PRODUCT_SUPPLIER_ADDED', 'product_suppliers', supplierId, null, null, data.supplier_name);
  flash.set(req, 'success', 'Supplier added.');
  res.redirect(`/products/${productId}`);
}

async function updateSupplier(req, res) {
  const supplierId = parseInt(req.params.supplierId, 10) || 0;
  const existing = await productSupplierRepository.find(supplierId);
  if (!existing) {
    flash.set(req, 'error', 'Supplier not found.');
    res.redirect('/products');
    return;
  }
  const productId = existing.product_id;

  const data = readSupplierForm(req, existing);
  data.product_id = productId;
  const error = validateSupplier(data, existing, req.body);
  if (error) {
    flash.set(req, 'error', error);
    res.redirect(`/products/${productId}`);
    return;
  }

  const user = req.user;
  await productSupplierRepository.update(supplierId, data, user.id);
  if (data.is_primary) {
    await productService.setPrimarySupplier(productId, supplierId);
  }
  await auditLogRepository.log(user.id, 'PRODUCT_SUPPLIER_UPDATED', 'product_suppliers', supplierId, null, null, data.supplier_name);
  flash.set(req, 'success', 'Supplier updated.');
  res.redirect(`/products/${productId}`);
}

async function deleteSupplier(req, res) {
  const supplierId = parseInt(req.params.supplierId, 10) || 0;
  const existing = await productSupplierRepository.find(supplierId);
  if (!existing) {
    flash.set(req, 'error', 'Supplier not found.');
    res.redirect('/products');
    return;
  }
  const productId = existing.product_id;

  const user = req.user;
  await productSupplierRepository.remove(supplierId);
  await auditLogRepository.log(user.id, 'PRODUCT_SUPPLIER_DELETED', 'product_suppliers', supplierId, null, existing.supplier_name, null);
  flash.set(req, 'success', 'Supplier removed.');
  res.redirect(`/products/${productId}`);
}

async function setPrimarySupplier(req, res) {
  const supplierId = parseInt(req.params.supplierId, 10) || 0;
  const existing = await productSupplierRepository.find(supplierId);
  if (!existing) {
    flash.set(req, 'error', 'Supplier not found.');
    res.redirect('/products');
    return;
  }
  const productId = existing.product_id;

  const user = req.user;
  await productService.setPrimarySupplier(productId, supplierId);
  await auditLogRepository.log(user.id, 'PRODUCT_SUPPLIER_SET_PRIMARY', 'product_suppliers', supplierId);
  flash.set(req, 'success', 'Primary supplier updated.');
  res.redirect(`/products/${productId}`);
}

async function addMiscCharge(req, res) {
  const productId = parseInt(req.params.id, 10) || 0;
  const product = await productRepository.find(productId);
  if (!product) {
    res.status(404).send('Product not found.');
    return;
  }

  const label = String(req.body.label || '').trim();
  const amountRaw = String(req.body.amount || '').trim();
  if (label === '' || amountRaw === '' || !isNumeric(amountRaw)) {
    flash.set(req, 'error', 'A label and a numeric amount are required for a misc charge.');
    res.redirect(`/products/${productId}`);
    return;
  }
  if (Math.abs(Number(amountRaw)) > 999999999999.99) { // QA R11 (R10-N03): DECIMAL(14,2) — a plain message, never a database error
    flash.set(req, 'error', 'The amount is too large — the most allowed is 999,999,999,999.99.');
    res.redirect(`/products/${productId}`);
    return;
  }

  const user = req.user;
  const notes = String(req.body.notes || '').trim();
  const chargeId = await productMiscChargeRepository.create(productId, label, parseFloat(amountRaw), notes !== '' ? notes : null, user.id);
  await auditLogRepository.log(user.id, 'PRODUCT_MISC_CHARGE_ADDED', 'product_misc_charges', chargeId, null, null, `${label}: ${amountRaw}`);
  flash.set(req, 'success', 'Misc charge added.');
  res.redirect(`/products/${productId}`);
}

async function deleteMiscCharge(req, res) {
  const chargeId = parseInt(req.params.chargeId, 10) || 0;
  const charge = await productMiscChargeRepository.find(chargeId);
  if (!charge) {
    flash.set(req, 'error', 'Misc charge not found.');
    res.redirect('/products');
    return;
  }
  const productId = charge.product_id;

  const user = req.user;
  await productMiscChargeRepository.remove(chargeId);
  await auditLogRepository.log(user.id, 'PRODUCT_MISC_CHARGE_DELETED', 'product_misc_charges', chargeId, null, `${charge.label}: ${charge.amount}`, null);
  flash.set(req, 'success', 'Misc charge removed.');
  res.redirect(`/products/${productId}`);
}

/**
 * D-335: the form no longer has the default factory / transportation / CHA cost (the columns stay,
 * kept as they are); "Packing + loading per unit" is stored in default_packing_cost (default_loading_cost
 * then empty — the two are still added up where they are read).
 */
function readProductForm(req, existing = null) {
  const b = req.body || {};
  const inBody = (k) => Object.prototype.hasOwnProperty.call(b, k);
  const keep = (k) => (existing && existing[k] !== null && existing[k] !== undefined ? Number(existing[k]) : null);
  const hasPacking = inBody('packing_loading_cost');
  return {
    name: String(b.name || '').trim(),
    specifications: String(b.specifications || '').trim(),
    hs_code: String(b.hs_code || '').trim(),
    origin: nullableString(b.origin),
    default_factory_cost: inBody('default_factory_cost') ? nullableDecimal(b.default_factory_cost) : keep('default_factory_cost'),
    default_transportation_cost: inBody('default_transportation_cost') ? nullableDecimal(b.default_transportation_cost) : keep('default_transportation_cost'),
    default_packing_cost: hasPacking ? nullableDecimal(b.packing_loading_cost) : (inBody('default_packing_cost') ? nullableDecimal(b.default_packing_cost) : keep('default_packing_cost')),
    default_loading_cost: hasPacking ? null : (inBody('default_loading_cost') ? nullableDecimal(b.default_loading_cost) : keep('default_loading_cost')),
    default_cha_cost: inBody('default_cha_cost') ? nullableDecimal(b.default_cha_cost) : keep('default_cha_cost'),
    is_active: b.is_active !== undefined ? 1 : 0,
  };
}


/** Owner decision D-245 P2: the product's selling unit (from the unit list), filled into an order line. */
async function applySellingUnit(req, data) {
  const unit = String(req.body.reference_unit ?? '').trim();
  const units = (await require('../repositories/lookupRepository').dropdownOptions('unit')).map((u) => u.option_value);
  if (unit !== '' && !units.includes(unit)) return 'Choose the selling unit from the list.';
  data.reference_unit = unit !== '' ? unit : null;
  return null;
}

/** hs_code (and name/specifications, both NOT NULL columns) validated server-side — never trusted from client-side only. */
function validateProduct(data) {
  if (data.name === '') {
    return 'Product name is required.';
  }
  if (data.specifications === '') {
    return 'Specifications are required.';
  }
  if (data.hs_code === '') {
    return 'HS Code is required.';
  }
  return null;
}

/**
 * Owner decision D-338 (2a): a new supplier price is always one typed price ("direct");
 * "add up the cost parts" ("computed") is kept only for a price already saved that way.
 * The cost parts are read only when the form sends them — a form without them (a typed
 * price) keeps what the row holds, so nothing is lost.
 */
function readSupplierForm(req, existing = null) {
  let fobSource = String(req.body.fob_source || (existing && existing.fob_source) || 'direct');
  if (!['direct', 'computed'].includes(fobSource)) {
    fobSource = 'direct';
  }
  const part = (k) => (Object.prototype.hasOwnProperty.call(req.body, k)
    ? nullableDecimal(req.body[k])
    : (existing && existing[k] !== null && existing[k] !== undefined ? Number(existing[k]) : null));
  return {
    supplier_name: String(req.body.supplier_name || '').trim(),
    location: nullableString(req.body.location),
    contact_person: nullableString(req.body.contact_person),
    contact_phone: nullableString(req.body.contact_phone),
    contact_email: nullableString(req.body.contact_email),
    fob_source: fobSource,
    fob_value: nullableDecimal(req.body.fob_value),
    factory_cost: part('factory_cost'),
    transportation_cost: part('transportation_cost'),
    packing_cost: part('packing_cost'),
    loading_cost: part('loading_cost'),
    cha_cost: part('cha_cost'),
    is_primary: req.body.is_primary !== undefined ? 1 : 0,
    notes: nullableString(req.body.notes),
  };
}

/** D-338 (2a): the refusal for a new "add up the cost parts" price (the same wording on both stacks). */
const COST_PARTS_REFUSAL = 'Adding up the cost parts is no longer offered for a new price — type the supplier\'s price in FOB Value (₹). Prices saved that way earlier keep working.';

/** R10-N06: the phone rule of the main supplier form (digits, spaces or dashes, with the country code). */
const PHONE_PATTERN = /^\+?[0-9][0-9 \-]{6,18}$/;
const PHONE_MESSAGE = 'Contact phone: digits, spaces or dashes, with the country code, e.g. +91-0000000000.';

function validateSupplier(data, existing, body = {}) {
  if (data.supplier_name === '') {
    return 'Supplier name is required.';
  }
  // R10-N06 (QA Round 10): the same checks on the server as in the browser — nothing wrong is stored.
  if (data.contact_phone != null && data.contact_phone !== '' && !PHONE_PATTERN.test(data.contact_phone)) {
    return PHONE_MESSAGE;
  }
  if (data.contact_email != null && data.contact_email !== '' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(data.contact_email)) {
    return 'Contact email: enter a valid email address, e.g. name@company.com, or leave it blank.';
  }
  const parts = { fob_value: 'FOB value', factory_cost: 'Factory cost', transportation_cost: 'Transportation cost',
    packing_cost: 'Packing cost', loading_cost: 'Loading cost', cha_cost: 'CHA cost' };
  for (const [k, label] of Object.entries(parts)) {
    const raw = String(Array.isArray(body[k]) ? body[k][0] : (body[k] ?? '')).replace(/,/g, '').trim();
    if (raw !== '' && (!/^[+-]?(\d+\.?\d*|\.\d+)$/.test(raw) || parseFloat(raw) < 0 || parseFloat(raw) > 9999999999.99)) {
      return `${label}: a number of 0 or more, e.g. 4500.00.`;
    }
  }
  // D-338 (2a): only a price already saved as "add up the cost parts" may stay so.
  if (data.fob_source === 'computed' && (!existing || (existing.fob_source || 'direct') !== 'computed')) {
    return COST_PARTS_REFUSAL;
  }
  return null;
}

function nullableString(value) {
  const v = String(value ?? '').trim();
  return v === '' ? null : v;
}

function nullableDecimal(value) {
  const v = String(value ?? '').trim();
  return (v === '' || !isNumeric(v)) ? null : parseFloat(v);
}

function isNumeric(value) {
  return value !== '' && !isNaN(Number(value));
}

/**
 * D-435: the Products list's brand scope and filter. A brand manager: their brand's categories + products with no
 * category or a company-wide one. ?brand= (id or "none") and ?category= (a main category includes its sub-categories).
 */
async function catalogScope(req) {
  const pcr = require('../repositories/productCategoryRepository');
  const mine = brandsSvc.userBrandId(req.user);
  const tree = await pcr.tree(false, mine);
  const conds = [];
  if (mine !== null) conds.push(productRepository.categorySql(tree.map((c) => c.id), true));
  let brand = String(req.query.brand || '');
  if (brand === 'none') conds.push(productRepository.categorySql(tree.filter((c) => !c.brand_id).map((c) => c.id), true));
  else if (/^\d+$/.test(brand)) conds.push(productRepository.categorySql(tree.filter((c) => Number(c.brand_id || 0) === Number(brand)).map((c) => c.id)));
  else brand = '';
  const category = /^\d+$/.test(String(req.query.category || '')) ? String(req.query.category) : '';
  if (category !== '') conds.push(productRepository.categorySql(tree.filter((c) => Number(c.id) === Number(category) || Number(c.parent_id || 0) === Number(category)).map((c) => c.id)));
  const qs = (brand !== '' ? `&brand=${encodeURIComponent(brand)}` : '') + (category !== '' ? `&category=${category}` : '');
  return [conds.length ? conds.join(' AND ') : null, {
    brand, category, qs, brandScope: mine, categories: tree,
    brands: (await require('../repositories/associateBrandRepository').usable()).filter((b) => mine === null || Number(b.id) === mine),
  }];
}

/** D-435: the brand a product belongs to (through its category); null = company-wide. */
async function productBrandId(product) {
  if (!product.category_id) return null;
  const c = await require('../repositories/productCategoryRepository').find(product.category_id);
  return c && c.brand_id ? Number(c.brand_id) : null;
}

/** D-435: POST /products/:id/approval — approve, or refuse with a reason ("Approve new products"; never your own). */
async function decideApproval(req, res) {
  const product = await productRepository.find(parseInt(req.params.id, 10) || 0);
  if (!product) {
    res.status(404).send('Product not found.');
    return;
  }
  const [ok, msg] = await productApproval.decide(product, String((req.body || {}).decision || '') === 'approve', String((req.body || {}).reason || ''), req.user.id, req.permissions);
  flash.set(req, ok ? 'success' : 'error', msg);
  res.redirect(ok ? '/approvals?tab=products' : `/products/${product.id}#approval`);
}

/** D-435: POST /products/:id/resubmit — a product that was not approved, sent again after the changes. */
async function resubmitApproval(req, res) {
  const product = await productRepository.find(parseInt(req.params.id, 10) || 0);
  if (!product || !brandsSvc.inScope({ brand_id: await productBrandId(product) }, req.user)) {
    res.status(404).send('Product not found.');
    return;
  }
  const ok = await productApproval.resubmit(product, req.user.id);
  flash.set(req, ok ? 'success' : 'error', ok ? 'Sent for approval again.' : 'This product is not waiting to be sent again.');
  res.redirect(`/products/${product.id}`);
}

/** D-435: POST /products/move-category — ticked products into another category of the same brand (Audit Log per product). */
async function moveCategory(req, res) {
  const pcr = require('../repositories/productCategoryRepository');
  const body = req.body || {};
  let back = String(body.return_to || '/products');
  if (!back.startsWith('/products')) back = '/products';
  const target = await pcr.find(parseInt(body.category_id, 10) || 0);
  const ids = [...new Set([].concat(body.product_ids || body['product_ids[]'] || []).map((v) => parseInt(v, 10) || 0).filter((v) => v > 0))];
  const mine = brandsSvc.userBrandId(req.user);
  if (!target || !(await pcr.pickable(mine)).some((c) => Number(c.id) === Number(target.id))) {
    flash.set(req, 'error', 'Choose the category to move the products to.');
    res.redirect(back);
    return;
  }
  if (!ids.length) {
    flash.set(req, 'error', 'Tick the products to move first.');
    res.redirect(back);
    return;
  }
  const targetBrand = target.brand_id ? Number(target.brand_id) : null;
  // D-495 (owner 4 Dec 2026, "A"): moving to another brand's category is allowed for staff who see all brands, with a
  // reason (Audit Log); a brand manager never moves a product out of their brand (D-435 (4)).
  const allBrands = brandsSvc.userBrandId(req.user) === null;
  const moveReason = String(body.move_reason || '').trim();
  if (allBrands) {
    for (const pid0 of ids) {
      const p0 = await productRepository.find(pid0);
      if (p0 && (await productBrandId(p0)) !== targetBrand && Number(p0.category_id || 0) !== Number(target.id) && [...moveReason].length < 10) {
        flash.set(req, 'error', 'Give a reason for moving products to another brand (at least 10 characters) — their prices and who may quote them change.');
        res.redirect(back);
        return;
      }
    }
  }
  const toBrand = pcr.brandLabel(target.brand_name !== undefined && target.brand_name !== null ? String(target.brand_name) : (await pcr.brandOf(Number(target.id))).name);
  const crossed = [];
  let moved = 0;
  const refused = [];
  const already = []; // owner 4 Dec 2026: say which products were already in the category, instead of a bare "0 moved"
  for (const pid of ids) {
    const p = await productRepository.find(pid);
    if (!p) continue;
    const from = await productBrandId(p);
    const mayChange = (await brandsSvc.refusalForPath(`/products/${pid}`, 'POST', req.user)) === null;
    if (!mayChange || (from !== targetBrand && !allBrands)) { // D-495: only staff who see all brands cross brands
      refused.push(String(p.name));
      continue;
    }
    if (Number(p.category_id || 0) === Number(target.id)) {
      already.push(String(p.name));
      continue;
    }
    // Active or inactive makes no difference: any ticked product moves (owner 4 Dec 2026).
    await require('../config/db').execute('UPDATE catalog_products SET category_id = :c, updated_by = :u WHERE id = :id', { c: Number(target.id), u: req.user.id, id: pid });
    const brandMove = from !== targetBrand;
    await auditLogRepository.log(req.user.id, 'PRODUCT_CATEGORY_MOVED', 'catalog_products', pid, 'category_id', String(p.category_id ?? ''), String(target.id), brandMove ? moveReason : null);
    if (brandMove) crossed.push(String(p.name));
    moved += 1;
  }
  const name = pcr.displayName(target);
  const list = (n) => `${n.slice(0, 10).join(', ')}${n.length > 10 ? '…' : ''}`;
  flash.set(req, !refused.length && moved > 0 ? 'success' : 'error', `${moved} product(s) moved to ${name}.`
    + (already.length ? ` Already in ${name}, so not moved: ${list(already)}.` : '')
    + (crossed.length ? ` Now in the brand ${toBrand}: ${list(crossed)} — priced with its margin and buffer from now on; quotes already sent keep their prices.` : '')
    + (refused.length ? ` Not moved (another brand — only staff who see all brands may move a product to another brand — or view only for you): ${refused.slice(0, 10).join(', ')}${refused.length > 10 ? '…' : ''}.` : ''));
  res.redirect(back);
}

module.exports = {
  decideApproval, resubmitApproval, moveCategory, productBrandId, // D-435
  COST_PARTS_REFUSAL,
  readSupplierForm, validateSupplier, // D-338 (exported for its test)
  index,
  create,
  store,
  show,
  edit,
  update,
  remove,
  duplicateForm, // D-358
  duplicate, // D-358
  reactivate,
  deactivate,
  uploadImage,
  deleteImage,
  viewImage,
  addSupplier,
  updateSupplier,
  deleteSupplier,
  setPrimarySupplier,
  addMiscCharge,
  deleteMiscCharge,
};
