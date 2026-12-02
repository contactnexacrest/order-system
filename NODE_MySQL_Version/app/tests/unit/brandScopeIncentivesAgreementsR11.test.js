'use strict';

const fs = require('fs');
const path = require('path');

/** Port of BrandScopeIncentivesAgreementsR11Test.php — QA Round 11, R11-N18 (D-432). */
describe('Brand managers see only their brand in the incentive reports and Agreements (QA R11-N18)', () => {
  const read = (p) => fs.readFileSync(path.join(__dirname, '../../src', p), 'utf8');

  it('applies the brand scope in every place', () => {
    expect(read('services/associateBrands.js')).toContain('async function associateIds()');
    const reports = read('controllers/incentiveReportController.js');
    expect(reports).toContain('async function refuseOtherBrand(res, associateId)');
    expect(reports.split('refuseOtherBrand(').length - 1).toBe(3);
    expect(reports).toContain('p.associates = p.associates.filter((x) => brand.includes(Number(x.id)));');
    expect(reports).toContain("(r.payee_kind || '') !== 'associate' || mine.has(");
    const agreements = read('repositories/agreementRepository.js');
    expect(agreements).toContain('async function otherBrand(row, ids = undefined)');
    expect(agreements).toContain('return row && !(await otherBrand(row)) ? row : null;');
    expect(agreements).toContain("scopeSql('a.brand_id')");
  });
});
