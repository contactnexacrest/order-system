'use strict';

const fs = require('fs');
const path = require('path');

/** Port of CafinNoReviewD449Test.php — D-449 (2 Dec 2026, QA R11-N14). */
describe('D-449: the CAFIN needs no document review', () => {
  const root = path.join(__dirname, '../..');
  const read = (p) => fs.readFileSync(path.join(root, p), 'utf8');

  it('is left out of the waiting list, reviewer assignment and My Reviews', () => {
    const service = read('src/services/reviewWorkflowService.js');
    expect(service).toContain("const NO_REVIEW_TYPES = ['CAFIN'];");
    expect(service).toContain('throw new Error(NO_REVIEW_MESSAGE);');
    expect(read('src/server.js')).toContain('NO_REVIEW_TYPES.includes(doc.document_type_code)) continue; // D-449');
    expect(read('views/orders/show.njk')).toContain("{% if d.document_type_code == 'CAFIN' %}{# D-449 #}");
    // Test run 3 Dec 2026: its panel says "Internal — no review needed", never "Not sent for review".
    expect(read('views/orders/show.njk')).toContain("{% set reviewState = 'internal' %}");
    expect(read('views/orders/show.njk')).toContain('<span class="review-pill info">Internal — no review needed</span>');
    expect(read('views/orders/show.njk')).toContain('<strong>No review needed.</strong> The CAFIN is an internal document');
    expect(read('src/repositories/documentReviewRepository.js').split("dtc.code <> 'CAFIN'").length - 1).toBe(2);
  });
});
