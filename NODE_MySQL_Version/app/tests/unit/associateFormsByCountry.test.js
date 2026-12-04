'use strict';

/**
 * Owner 4 Dec 2026: an associate based abroad is never offered Indian papers (PAN, Aadhaar, GST, Form 16A) and one based
 * in India is not offered the non-resident papers; the reference placeholder is not Indian; on the associate form the
 * commission level is asked only for a fixed %. PHP twin: tests/Unit/AssociateFormsByCountryTest.php.
 */
const fs = require('fs');
const path = require('path');
const docs = require('../../src/repositories/associateDocumentRepository');

describe('associate forms by country (owner 4 Dec 2026)', () => {
  test('an associate abroad is not offered Indian papers', () => {
    const abroad = docs.uploadKinds('abroad');
    for (const never of ['pan', 'aadhaar', 'gst', 'invoice']) expect(abroad).not.toContain(never);
    for (const k of ['identity', 'address', 'bank_proof', 'agreement', 'tax_residency', 'form_10f', 'no_pe', 'video_kyc', 'other']) expect(abroad).toContain(k);
    expect(docs.uploadKinds('abroad', true)).not.toContain('pan'); // the staff page too
    expect(docs.uploadKinds('abroad', true)).toContain('video_kyc');
  });

  test('an associate in India is not offered the non-resident papers', () => {
    const india = docs.uploadKinds('india');
    for (const k of ['pan', 'aadhaar', 'gst', 'identity', 'address', 'bank_proof']) expect(india).toContain(k);
    for (const never of ['tax_residency', 'form_10f', 'no_pe']) expect(india).not.toContain(never);
  });

  test('no Indian placeholder; the level is asked only for a fixed %', () => {
    const views = path.join(__dirname, '../../views/associates');
    const upload = fs.readFileSync(path.join(views, '_doc_upload_fields.njk'), 'utf8');
    expect(upload).not.toContain('Aadhaar digits');
    expect(upload).toContain('placeholder="The number on the document, e.g. Z1234567"');
    const form = fs.readFileSync(path.join(views, 'form.njk'), 'utf8');
    expect(form).toContain('<label data-show-when="commission_mode=fixed">Commission level *');
    expect(form).not.toContain('₹5 lakh');
  });
});
