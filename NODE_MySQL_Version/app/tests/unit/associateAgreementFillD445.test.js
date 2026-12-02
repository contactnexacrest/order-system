'use strict';

/**
 * Owner decision D-445 (2 Dec 2026): the filled Associate Agreement / Addendum. Port of PHP
 * tests/Unit/AssociateAgreementFillD445Test.php.
 */
const fs = require('fs');
const path = require('path');
const { fillXml } = require('../../src/services/associateAgreementFill');

const HL = '<w:r><w:rPr><w:b/><w:highlight w:val="yellow"/></w:rPr><w:t xml:space="preserve">';

describe('D-445 filled associate agreement', () => {
  it('fills a Schedule A row and a placeholder and removes their highlight', () => {
    const xml = `<w:tr><w:tc><w:p><w:r><w:t xml:space="preserve">The Associate's ladder</w:t></w:r></w:p></w:tc><w:tc><w:p>${HL}[2% — 1 to 5]</w:t></w:r></w:p></w:tc></w:tr>`
      + `<w:tr><w:tc><w:p><w:r><w:t xml:space="preserve">Highest Commission Rate</w:t></w:r></w:p></w:tc><w:tc><w:p>${HL}[10%]</w:t></w:r></w:p></w:tc></w:tr>`
      + `<w:p>${HL}[Associate e-mail]</w:t></w:r></w:p><w:p>${HL}[DD Month YYYY]</w:t></w:r></w:p>`;
    const out = fillXml(xml, { rows: { "The Associate's ladder": '5% — Counting Orders 1 to 10;  10% — 11 onward', 'Highest Commission Rate': '10%' },
      texts: { '[Associate e-mail]': 'a&b@email.com' } });
    expect(out).toContain('<w:r><w:rPr><w:b/></w:rPr><w:t xml:space="preserve">5% — Counting Orders 1 to 10;  10% — 11 onward</w:t></w:r>');
    expect(out).toContain('<w:t xml:space="preserve">10%</w:t>');
    expect(out).toContain('<w:t xml:space="preserve">a&amp;b@email.com</w:t>');
    expect(out.split('<w:highlight w:val="yellow"/>').length - 1).toBe(1);
    expect(out).toContain('[DD Month YYYY]');
  });

  it('the templates carry the confirmed wording', () => {
    const g = fs.readFileSync(path.resolve(__dirname, '..', '..', '..', '..', 'docs', 'legal', 'associate_agreement', 'build_associate_agreement.py'), 'utf8');
    for (const n of ["('c', '6.3A', '**Keeping the top rate.**", "('c', '13.3A',", 'the Commission on that line is never less than zero', "('Highest Commission Rate', '[[10%]]'",
      "('Minimum Order Value', '[[₹13,00,000]]", 'the Associate shall state the true destination', '--addendum']) expect(g).toContain(n);
    expect(g).not.toContain('No Commission is payable on that line, even when approved');
    for (const f of ['associate_agreement_template.docx', 'associate_agreement_addendum_template.docx']) {
      expect(fs.existsSync(path.resolve(__dirname, '..', '..', '..', 'storage', 'assets', 'reference_library', f))).toBe(true);
    }
  });
});
