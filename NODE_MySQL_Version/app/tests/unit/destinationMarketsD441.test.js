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
});
