'use strict';

/**
 * Found by the test run of 3 Dec 2026 (e2e 08): the New Order form asked for the line's quote without a
 * destination, so every new order was offered the Standard price; once saved the order took the client's
 * country (e.g. the Netherlands, Premium) and the line was below the lowest price. The quote for a new order
 * now uses the form's Country of destination, else the client's, and the chosen payment terms (D-441, D-443).
 * PHP twin: tests/Integration/NewOrderMarketQuoteTest.php.
 */
const crypto = require('crypto');
const db = require('../../src/config/db');
const pricingRepository = require('../../src/repositories/pricingRepository');
const productRepository = require('../../src/repositories/productRepository');
const productSupplierRepository = require('../../src/repositories/productSupplierRepository');
const specRepository = require('../../src/repositories/specRepository');
const orderLinePricing = require('../../src/services/orderLinePricing');
const productSpecs = require('../../src/services/productSpecs');
const lineUnits = require('../../src/services/lineUnits');
const priceRequestController = require('../../src/controllers/priceRequestController');
const { createTestClient } = require('../support/fixtures');

describe('New Order form: the line quote follows the destination market (D-441)', () => {
  let md;
  let product;
  let client;
  let spec;
  const pad = (n) => String(n).padStart(2, '0');
  const ymd = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;

  async function ask(query) {
    let body = null;
    const res = { status() { return res; }, json(b) { body = b; } };
    await priceRequestController.lineQuote({ query: { product_id: String(product), spec, ...query }, user: { id: md }, permissions: { view_selling_prices: true, view_price_buildup: true } }, res);
    return body;
  }
  async function expected(country, terms = {}) {
    const ctx = await orderLinePricing.context({ client_id: client, currency_code: 'USD', country_of_destination: country, ...terms });
    return orderLinePricing.lineQuote(await productRepository.find(product), ctx, orderLinePricing.selectionInput(spec) || {}, null, lineUnits.readSize({})[0], null, true);
  }
  async function preset(method, balance) {
    return (await db.queryOne('SELECT id FROM payment_presets WHERE payment_method = :m AND balance_trigger_option = :b AND is_active = 1 ORDER BY id LIMIT 1', { m: method, b: balance })).id;
  }

  beforeAll(async () => {
    const role = await db.queryOne("SELECT id FROM roles WHERE name = 'Managing Director'");
    md = Number((await db.execute(
      "INSERT INTO users (name, email, password_hash, role_id, is_active, force_password_change, two_fa_enabled) VALUES ('Jest Market Quote', :e, 'x', :r, 1, 0, 0)",
      { e: `jest-mq-${crypto.randomBytes(4).toString('hex')}@nexacrest.test`, r: role.id })).insertId);
    product = await productRepository.create({ name: `Market Quote Granite ${crypto.randomBytes(3).toString('hex')}`, specifications: 'Granite', hs_code: '68022390', reference_unit: 'SQM' }, md);
    await pricingRepository.saveProductOverrides(product, { pricing_margin_pct: null, pricing_other_cost_mode: 'pct', pricing_other_cost_value: '0', pricing_incentive_mode: null, pricing_incentive_value: null, pricing_buffer_pct: null });
    await specRepository.setProductFields(product, null, 'slab,tile', null);
    const s = await productSupplierRepository.create({ product_id: product, supplier_name: 'Market Quote Quarry', location: 'Test location', fob_source: 'direct', fob_value: 3280, is_primary: 1 }, md);
    await pricingRepository.setSupplierDates(s, ymd(new Date()), null);
    const sel = {};
    for (const sp of await productSpecs.offered(await productRepository.find(product))) {
      for (const o of sp.options) if (['Grade / quality', 'Surface finish'].includes(sp.name) && ['Standard', 'Natural Polish'].includes(o.name)) sel[sp.id] = o.id;
    }
    spec = JSON.stringify(sel);
    client = await createTestClient();
    await db.execute("UPDATE clients SET country_of_destination = 'Netherlands', associate_id = NULL WHERE id = :id", { id: client });
  });

  afterAll(async () => {
    await db.pool.end();
  });

  it("the client's country gives the Premium price on the New Order form", async () => {
    const standard = await ask({});
    const premium = await ask({ client_id: String(client) });
    expect([standard.ok, premium.ok]).toEqual([true, true]);
    const nl = await expected('Netherlands');
    expect([premium.quote, premium.floor]).toEqual([nl.quote, nl.floor]);
    expect(premium.quote).toBeGreaterThan(standard.quote); // Premium (+10 %) is above Standard
  });

  it("the order's own country wins, and an unknown country falls back to the client's", async () => {
    expect((await ask({ client_id: String(client), country_of_destination: 'United Arab Emirates' })).quote).toBe((await expected('United Arab Emirates')).quote);
    expect((await ask({ client_id: String(client), country_of_destination: 'Atlantis' })).quote).toBe((await expected('Netherlands')).quote);
  });

  it('Value prices need secure payment terms, as on the saved order (D-443)', async () => {
    const onLc = await ask({ client_id: String(client), country_of_destination: 'Pakistan', payment_preset_id: String(await preset('LC', 'B_AGAINST_BL')) });
    const open = await ask({ client_id: String(client), country_of_destination: 'Pakistan', payment_preset_id: String(await preset('CASH_ADVANCE', 'B_AGAINST_BL')) });
    expect(onLc.quote).toBe((await expected('Pakistan', { payment_method: 'LC', balance_trigger_option: 'B_AGAINST_BL' })).quote);
    expect(open.quote).toBe((await expected(null)).quote); // without secure terms: the Standard price
    expect(onLc.quote).toBeLessThan(open.quote); // Value is below Standard
  });
});
