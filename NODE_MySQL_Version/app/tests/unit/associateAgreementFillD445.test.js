'use strict';

/**
 * Owner decisions D-445 (2 Dec 2026) and D-451 / D-452 / D-453 / D-454 (3 Dec 2026): the filled Associate Agreement /
 * Addendum. Port of PHP tests/Unit/AssociateAgreementFillD445Test.php.
 */
const fs = require('fs');
const path = require('path');
const { fillXml, leftovers, FILES } = require('../../src/services/associateAgreementFill');

const HL = '<w:r><w:rPr><w:b/><w:highlight w:val="yellow"/></w:rPr><w:t xml:space="preserve">';

describe('D-445 / D-451 filled associate agreement', () => {
  it('fills placeholders and removes their highlight', () => {
    const xml = `<w:p>${HL}[2% — 1 to 5]</w:t></w:r></w:p><w:p>${HL}[Associate e-mail]</w:t></w:r></w:p><w:p>${HL}[DD Month YYYY]</w:t></w:r></w:p>`;
    const out = fillXml(xml, { '[2% — 1 to 5]': '5% — Counting Orders 1 to 10;  10% — 11 onward', '[Associate e-mail]': 'a&b@email.com' });
    expect(out).toContain('<w:r><w:rPr><w:b/></w:rPr><w:t xml:space="preserve">5% — Counting Orders 1 to 10;  10% — 11 onward</w:t></w:r>');
    expect(out).toContain('<w:t xml:space="preserve">a&amp;b@email.com</w:t>');
    expect(out.split('<w:highlight w:val="yellow"/>').length - 1).toBe(1); // only [DD Month YYYY] stays yellow
    expect(leftovers(out)).toEqual(['[DD Month YYYY]']);
  });

  it('the templates carry the confirmed wording', () => {
    const g = fs.readFileSync(path.resolve(__dirname, '..', '..', '..', '..', 'docs', 'legal', 'associate_agreement', 'build_associate_agreement.py'), 'utf8');
    for (const n of ["('c', '6.3A', '**Keeping the top rate.**", "('c', '13.3A',", 'the Commission on that line is never less than zero',
      "('Minimum Order Value', '[[₹13,00,000]]", 'the Associate shall state the true destination', '--addendum', '--option2', '--wet',
      '"Commission-Eligible Order"', 'renews for the same period on the same Rate Card']) expect(g).toContain(n);
    // D-452 (3 Dec 2026): the highest commission rate is internal — never in the agreement.
    expect(g).not.toContain("('Highest Commission Rate'");
    expect(g).not.toContain('No rate exceeds the Highest Commission Rate');
    expect(g).not.toContain('No Commission is payable on that line, even when approved');
    for (const byOption of Object.values(FILES)) {
      for (const bySig of Object.values(byOption)) {
        for (const f of Object.values(bySig)) expect(fs.existsSync(path.resolve(__dirname, '..', '..', '..', 'storage', 'assets', 'reference_library', f))).toBe(true);
      }
    }
  });
});
