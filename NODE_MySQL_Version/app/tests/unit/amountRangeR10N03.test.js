'use strict';

const fs = require('fs');
const path = require('path');

/** Port of AmountRangeR10N03Test.php — QA Round 11 re-test of R10-N03. */
describe('Too-large amounts get a plain message (R10-N03)', () => {
  const root = path.join(__dirname, '../..');
  const read = (p) => fs.readFileSync(path.join(root, p), 'utf8');
  const MSG = 'The amount is too large — the most allowed is 999,999,999,999.99.';

  it('checks on the server and in the browser', () => {
    for (const c of ['orderExpenseController', 'orderFinancialsController', 'productsController']) {
      const src = read(`src/controllers/${c}.js`);
      expect(src).toContain('999999999999.99');
      expect(src).toContain(MSG);
    }
    const order = read('views/orders/show.njk');
    expect(order).toContain('min="0.01" max="999999999999.99" name="amount_inr"');
    expect(order).toContain('name="amount_inr" required data-max-decimals="2" data-max-value="999999999999.99"');
    expect(read('views/products/show.njk')).toContain('max="999999999999.99" name="amount" placeholder="Amount"');
  });
});
