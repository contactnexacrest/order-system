'use strict';

const fs = require('fs');
const path = require('path');
const JSZip = require('jszip');
const { isPlaceholder } = require('../../src/services/associateAgreementFill');

/**
 * D-500 (owner 5 Dec 2026, confirm 1 and confirm 2): the agreement wording review. The four agreement templates in the
 * Reference Library carry the new wording; the Addendum is unchanged. PHP twin: tests/Unit/AssociateAgreementWordingD500Test.php.
 */
async function text(file) {
  const zip = await JSZip.loadAsync(fs.readFileSync(path.resolve(__dirname, '../../../storage/assets/reference_library', file)));
  const xml = await zip.file('word/document.xml').async('string');
  return xml.replace(/<\/w:p>/g, '\n').replace(/<[^>]+>/g, '').replace(/&quot;/g, '"').replace(/&apos;/g, "'").replace(/&amp;/g, '&');
}

describe('D-500: agreement wording', () => {
  test('every agreement carries the new wording', async () => {
    for (const file of ['associate_agreement_template.docx', 'associate_agreement_template_wet.docx', 'associate_agreement_option2_template.docx', 'associate_agreement_option2_template_wet.docx']) {
      const t = await text(file);
      for (const needle of ['through a registration link that the Associate created for that Buyer in the Portal', 'whose link for that Buyer the Buyer used',
        'Earned Commission is paid on the payout day in Schedule A: Commission earned by the cut-off day is paid in that month',
        'for as long as the Associate still earns Commission on that Client under Clause 13.4 if that is longer',
        '(for NexaCrest, its Corporate Office)', 'Each page is signed by both Parties.', 'Both Parties sign every page.',
        'valued in US dollars at the exchange rate at which each Commission was fixed (Clause 7.1)']) {
        expect([file, t.includes(needle), needle]).toEqual([file, true, needle]);
      }
      for (const gone of ['personal code', 'personal registration link', 'initial', 'Witness', '(equivalent)']) {
        expect([file, t.includes(gone), gone]).toEqual([file, false, gone]);
      }
      const option2 = file.includes('option2');
      expect(t).toContain(option2 ? 'Clauses 1, 4.4, 6 and 7 (for Commission already earned and for Orders under Clause 13.4)' : 'Clauses 1, 6 and 7 (for Commission already earned and for Orders under Clause 13.4)');
      if (option2) {
        expect(t).toContain('counted from the date of the Proforma Invoice of a Client');
        expect(t).toContain('"Rate Card" — the commission percentages (the First-Order Rate and the Repeat-Order Rate)');
        expect(t).toContain('"Agreement Period" — the period in Schedule A for which this Agreement runs, and each renewal of it.');
      }
    }
  });

  test('a stand-in is not an ID number', () => {
    for (const v of ['NOT-AVAILABLE', 'Not available', 'N/A', 'NA', 'none', 'NIL', 'TBD', '-', ' ', '0']) expect([v, isPlaceholder(v)]).toEqual([v, true]);
    for (const v of ['Z1234567', '1234', 'N12345', 'NA1234567']) expect([v, isPlaceholder(v)]).toEqual([v, false]);
  });
});
