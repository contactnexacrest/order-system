'use strict';

const fs = require('fs');
const path = require('path');

/** Port of BrowserNumberChecksR11Test.php — QA Round 11, R11-N15 and R10-N07. */
describe('Browser number checks in app.js and on the money fields (QA R11-N15, R10-N07)', () => {
  const root = path.join(__dirname, '../..');
  const read = (p) => fs.readFileSync(path.join(root, p), 'utf8');

  it('app.js knows data-min-value and number min / max / step', () => {
    const js = read('public/js/app.js');
    expect(js).toContain('el.dataset.minValue !== undefined');
    expect(js).toContain("el.validity.rangeUnderflow) return parseFloat(el.min) === 0 ? 'Enter 0 or more.'");
    expect(js).toContain("'Use at most ' + stepDecimals + ' decimal'");
  });

  it('the pricing and product money fields carry data-min-value', () => {
    const expect_ = {
      'configure.njk': ['name="base_price" class="base-price-input" required data-max-decimals="2" data-min-value="0.01"'],
      'edit_price.njk': ['data-max-decimals="2" data-min-value="0.01"', 'name="cha_transport_per_container" data-max-decimals="2" data-min-value="0" data-max-value="9999999999.99"'],
      '_cha_transport.njk': ['name="cha_transport_per_container" data-max-decimals="2" data-min-value="0"'],
      '_form.njk': ['name="packing_loading_cost" data-max-decimals="2" data-min-value="0"', 'name="cha_transport_per_container" data-max-decimals="2" data-min-value="0"'],
      '_price_rules.njk': ['name="margin_pct" data-max-decimals="2" data-min-value="0"', 'name="other_cost_pct" data-max-decimals="2" data-min-value="0"'],
    };
    for (const [file, needles] of Object.entries(expect_)) {
      const src = read(`views/products/${file}`);
      for (const n of needles) expect(src).toContain(n);
    }
  });
});
