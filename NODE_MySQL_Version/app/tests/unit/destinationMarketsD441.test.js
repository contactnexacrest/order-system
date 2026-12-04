'use strict';

/**
 * Owner decision D-441 (27 Nov / 2 Dec 2026): prices by destination market.
 * Worked example: cost 40, Standard margin 15 % (minimum 47.06), staff lowest 50, quote 51.60.
 * Port of PHP tests/Unit/DestinationMarketsD441Test.php.
 */
const fs = require('fs');
const path = require('path');
const { apply, pctLabel } = require('../../src/services/destinationMarkets');
const countryList = require('../../src/helpers/countryList');

const APP = path.resolve(__dirname, '..', '..');
const read = (f) => fs.readFileSync(path.join(APP, f), 'utf8');
const RAW = { cost: 40, minimum: 40 / 0.85, staff_floor: 50, staff_quote: 51.6, floor: 50, quote: 51.6 };
const ALL_HELD = { staff_floor: true, staff_quote: true, floor: true, quote: true };

describe('D-441 destination markets', () => {
  it('Premium moves every price up by its %', () => {
    const x = apply(RAW, 10, null);
    expect([x.minimum, x.staff_floor, x.staff_quote, x.floor, x.quote]).toEqual([47.06, 55, 56.76, 55, 56.76]);
    expect(Object.values(x.held)).not.toContain(true);
  });

  it('Gulf moves down while it stays above the minimum', () => {
    const x = apply(RAW, -5, null);
    expect([x.minimum, x.floor, x.quote]).toEqual([47.06, 47.5, 49.02]);
  });

  it('Value without its own margin is held at the Standard minimum', () => {
    const x = apply(RAW, -10, null);
    expect([x.minimum, x.floor, x.quote]).toEqual([47.06, 47.06, 47.06]);
    expect(x.held).toEqual(ALL_HELD);
  });

  it("Value with its own margin uses that market's minimum", () => {
    const x = apply(RAW, -10, 8);
    expect([x.minimum, x.floor, x.quote]).toEqual([43.48, 45, 46.44]);
    expect(Object.values(x.held)).not.toContain(true);
  });

  it('D-443: Gulf 12 % and Value 8 % let their % work', () => {
    const raw = { cost: 40, minimum: 40 / 0.85, staff_floor: 48.12, staff_quote: 49.56, floor: 48.12, quote: 49.56 };
    const g = apply(raw, -5, 12);
    expect([g.minimum, g.staff_floor]).toEqual([45.45, 45.71]);
    const v = apply(raw, -10, 8);
    expect([v.minimum, v.staff_floor]).toEqual([43.48, 43.48]);
  });

  it('D-443: secure terms are an LC or the balance before shipment', () => {
    const { secureTerms } = require('../../src/services/destinationMarkets');
    expect(secureTerms({ payment_method: 'LC', balance_trigger_option: 'B_AGAINST_BL' })).toBe(true);
    expect(secureTerms({ payment_method: 'CASH_ADVANCE', balance_trigger_option: 'A_BEFORE_SHIPMENT' })).toBe(true);
    expect(secureTerms({ payment_method: 'CASH_ADVANCE', balance_trigger_option: 'B_AGAINST_BL' })).toBe(false);
    const seed = fs.readFileSync(path.resolve(APP, '..', 'docs', 'seed.sql'), 'utf8');
    expect(seed).toContain("SELECT 'gulf', 'Gulf', -1, -5.00, 12.00 UNION ALL SELECT 'value', 'Value', -2, -10.00, 8.00");
    expect(seed).toContain("UPDATE destination_countries SET secure_terms = 1 WHERE country IN ('Pakistan', 'Sri Lanka', 'Egypt', 'Nigeria', 'Ethiopia', 'Kenya', 'Bangladesh')");
  });

  it("D-444: an associate's price is held at the minimum plus his commission", () => {
    const { assocCut } = require('../../src/services/destinationMarkets');
    const raw = { cost: 40, minimum: 40 / 0.85, staff_floor: 48.12, staff_quote: 49.56, floor: 50.65, quote: 52.17 };
    const v = apply(raw, -10, 8, { pct: 5 });
    expect([v.staff_floor, v.floor, v.quote]).toEqual([43.48, 45.77, 46.95]);
    const e = apply(raw, -10, null, { pct: 5 });
    expect([e.staff_floor, e.floor]).toEqual([47.06, 49.54]);
    const g = apply(raw, -5, 12, { pct: 5 });
    expect([g.floor, g.quote]).toEqual([48.12, 49.56]);
    expect(assocCut({ level: { kind: 'pct', value: 10 }, included_pct: 5 })).toEqual({ pct: 5 });
    expect(assocCut({ level: null })).toBeNull();
  });

  it('% labels', () => {
    expect([10, 0, -5, -7.5].map(pctLabel)).toEqual(['+10%', '0%', '−5%', '−7.5%']);
  });

  it('one country list of 220 countries with the Gulf states', () => {
    const names = countryList.names();
    expect(names).toHaveLength(220);
    expect(new Set(names).size).toBe(220);
    for (const c of ['Saudi Arabia', 'United Arab Emirates', 'Qatar', 'Kuwait', 'Oman', 'Bahrain', 'United States', 'Germany', 'India']) expect(names).toContain(c);
  });

  it('the recorded line market is never read back — only market_choice is (D-374 style)', () => {
    const src = read('src/services/orderLinePricing.js');
    expect(src).toContain('line.market_choice');
    expect(src).not.toMatch(/line\.market_(code|price_pct|margin_pct)/);
  });

  it('a Bill of Lading difference is only a warning', () => {
    expect(read('src/services/destinationCheck.js')).toContain('the order goes on');
    expect(read('src/controllers/ordersController.js')).toMatch(/recordFromBl\([\s\S]{0,1500}stageGateService\.passAndUnlockNext\(orderId, 7/);
  });

  it('procurement never sees the purchase limit figure', () => {
    const v = read('views/procurement/show.njk');
    expect(v).toMatch(/{% if seesLimits %}[\s\S]*price_limit_inr[\s\S]*{% else %}\s*<p data-limit-check>/);
    const elsePart = v.slice(v.indexOf('<p data-limit-check>'), v.indexOf('<p data-limit-check>') + 300);
    expect(elsePart).not.toContain('price_limit_inr');
    expect(read('src/services/purchasingService.js')).toContain('see_purchase_limits');
  });

  it('the country of destination is chosen from the list on the client forms', () => {
    for (const f of ['clients/create.njk', 'clients/edit.njk', 'pi_intake/form.njk', 'orders/edit_details.njk']) {
      const v = read(`views/${f}`);
      expect(v).toMatch(/<select name="country_of_destination" required>/);
      expect(v).toContain('countryNames()');
    }
  });

  it('a market % is a plain number with at most 2 decimals, the same on both stacks (test run 3 Dec 2026)', () => {
    const { isPct, tooManyDecimals } = require('../../src/services/destinationMarkets');
    for (const ok of ['12', '-5', '12.5', '12.35', '0', ' 7 ']) expect([ok, isPct(ok)]).toEqual([ok, true]);
    for (const no of ['12.345', '1e1', '-1e0', '0x10', 'abc', '', '12.', '.5', '+5']) expect([no, isPct(no)]).toEqual([no, false]);
    expect(tooManyDecimals('12.345')).toBe(true);
    expect(tooManyDecimals('12.35')).toBe(false);
  });
});

describe('D-493: margin at a price', () => {
  // Owner 4 Dec 2026: "Margin at staff quote / lowest" — (price − cost) ÷ price, one decimal. Same as PHP.
  const { marginAt } = require('../../src/services/destinationMarkets');
  it('works out the margin as PHP does', () => {
    expect(marginAt(1029.27, 1402.82)).toBe(26.6);
    expect(marginAt(1029.27, 1118.77)).toBe(8);
    expect(marginAt(1029.27, 0)).toBeNull();
  });
});
