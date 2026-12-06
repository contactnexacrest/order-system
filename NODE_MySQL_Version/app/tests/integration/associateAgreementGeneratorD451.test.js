'use strict';

/**
 * Owner decision D-451 (3 Dec 2026, confirmed twice): the associate agreement generated with no typing — Agreement or
 * Addendum, wet ink (no seal / signature image in the file at all) or images, Word or PDF; every field filled, nothing made
 * when something is missing, numbered in a series, kept in the register. With D-452 (no highest rate), D-453 (1.1(o), 6.1,
 * cut-off) and D-454 (Option 2 renews automatically). PHP twin: tests/Integration/AssociateAgreementGeneratorD451Test.php.
 */
const bcrypt = require('bcrypt');
const crypto = require('crypto');
const JSZip = require('jszip');
const request = require('supertest');
const app = require('../../src/server');
const db = require('../../src/config/db');
const associateRepository = require('../../src/repositories/associateRepository');
const brandRepository = require('../../src/repositories/associateBrandRepository');
const incentiveRepository = require('../../src/repositories/incentiveRepository');
const brands = require('../../src/services/associateBrands');
const fill = require('../../src/services/associateAgreementFill');
const pdf = require('../../src/services/associateAgreementPdf');

describe('Associate agreement generator (D-451)', () => {
  const PASSWORD = 'JestD451!12345';
  let md;
  let uploaded = [];

  afterAll(async () => {
    await db.pool.end();
  });

  beforeEach(async () => {
    brands.reset();
    await db.execute("UPDATE company_settings SET setting_value = 'U12345KA2020PTC123456' WHERE setting_key = 'cin'"); // a real-looking CIN (the seeded one is refused)
    const role = await db.queryOne("SELECT id FROM roles WHERE name = 'Managing Director'");
    md = (await db.execute(
      `INSERT INTO users (name, email, phone, password_hash, role_id, is_active, force_password_change, two_fa_enabled, is_super_admin)
       VALUES ('Jest D451 MD', :email, NULL, :hash, :r, 1, 0, 0, 0)`,
      { email: `jest-d451-${crypto.randomBytes(4).toString('hex')}@email.com`, hash: await bcrypt.hash(PASSWORD, 4), r: role.id },
    )).insertId;
    for (const [k, v] of Object.entries({ associate_default_mode: 'rate_card', rc_first_pct: '3.00', rc_repeat_pct: '2.00', rc_earning_months: '36', rc_agreement_months: '12', rc_max_pct: '5.00' })) {
      await incentiveRepository.setSetting(k, v, md);
    }
    uploaded = await uploadSampleImages(md);
  });

  // The sample pictures uploaded for this test are removed again, so no other test sees them.
  afterEach(async () => {
    for (const [table, id, defaultSet] of uploaded) {
      await db.execute(`DELETE FROM ${table} WHERE id = :id`, { id });
      if (defaultSet) await db.execute('DELETE FROM company_default_signatory WHERE id = 1');
    }
    uploaded = [];
  });

  /**
   * Owner 5 Dec 2026: "with seal and signature images" prints the pictures uploaded in the app, so the sample pictures are
   * uploaded here (as in the PHP twin): the company seal and the default signatory's signature and designation seal.
   * Returns [table, id, whether the default signatory row was added].
   */
  async function uploadSampleImages(by) {
    const base = `${require('path').join(__dirname, '..', '..', '..', 'storage', 'assets')}/`; // the sample pictures shipped in git
    const out = [];
    out.push(['assets', (await db.execute("INSERT INTO assets (asset_type, name, server_path, mime_type, is_active, uploaded_by) VALUES ('seal', 'Sample company seal', :p, 'image/png', 1, :u)",
      { p: `${base}seals/company_seal.png`, u: by })).insertId, false]);
    let signatory = await require('../../src/repositories/signatoryRepository').globalDefaultSignatoryUserId();
    let added = false;
    if (signatory === null || signatory === undefined) {
      signatory = by;
      added = true;
      await db.execute('INSERT INTO company_default_signatory (id, user_id, updated_by) VALUES (1, :u, :u)', { u: by });
    }
    for (const [kind, file] of [['signature', 'signatures/md_signature_default.png'], ['designation_seal', 'designation_seals/md_director_seal.png']]) {
      out.push(['user_signature_assets', (await db.execute(`INSERT INTO user_signature_assets (user_id, asset_kind, label, server_path, mime_type, is_default_for_kind, is_active, uploaded_by)
        VALUES (:u, :k, 'Sample', :p, 'image/png', 1, 1, :by)`, { u: signatory, k: kind, p: `${base}${file}`, by })).insertId, added]);
      added = false;
    }
    return out;
  }

  async function associate(mode, complete = true) {
    const tag = crypto.randomBytes(3).toString('hex');
    const brand = await brandRepository.save(null, { code: `st${tag}`, name: `Stone Division ${tag}`, tagline: brands.DEFAULT_TAGLINE, products: 'Natural Stone',
      website: complete ? 'stone.example.com' : null, email: null, status: 'active' }, md);
    const id = (await db.execute(`INSERT INTO associates (name, status, commission_mode, agreement_signed_on, email, phone, address, pan, based_in, country, personal_code, brand_id)
      VALUES (:n, 'active', :m, '2027-01-01', :e, '+91-0000000000', :ad, 'AAAAA0000A', 'india', 'India', :c, :b)`,
    { n: `D451 Associate ${tag}`, m: mode, e: `d451-${tag}@email.com`, ad: complete ? 'Demo residence, 2 Demo Street, Pune 411001, India' : null, c: `D${tag.toUpperCase()}`, b: brand })).insertId;
    if (complete) {
      const f = (await db.execute("INSERT INTO file_store (file_origin, server_path, uuid_filename, original_filename, file_size_bytes, mime_type) VALUES ('RECEIVED', '/tmp/none.pdf', :u, 'id.pdf', 10, 'application/pdf')",
        { u: `id-${crypto.randomBytes(6).toString('hex')}.pdf` })).insertId;
      await db.execute("INSERT INTO associate_documents (associate_id, kind, file_id, uploaded_by_associate, status, reference, id_doc_type) VALUES (:a, 'identity', :f, 1, 'accepted', 'Z1234567', 'passport')", { a: id, f });
    }
    return associateRepository.find(id);
  }

  const text = async (buf, part = 'word/document.xml') => {
    const z = await JSZip.loadAsync(buf);
    return (await z.file(part).async('string')).replace(/<[^>]+>/g, '').replace(/&apos;/g, "'").replace(/&quot;/g, '"').replace(/&amp;/g, '&');
  };
  const media = async (buf) => Object.keys((await JSZip.loadAsync(buf)).files).filter((n) => n.startsWith('word/media/'));

  test('nothing is made when something is missing, and the list says where', async () => {
    const a = await associate('rate_card', false);
    const r = await fill.build(a, 'agreement', 'wet');
    const all = (r.missing || []).join(' | ');
    expect(all).not.toContain('website'); // the brand website is optional (owner 4 Dec 2026)
    expect(all).toContain("The associate's address");
    expect(all).toContain("The associate's ID proof");
    // The seeded placeholder CIN is refused too.
    await db.execute("UPDATE company_settings SET setting_value = 'U00000KA0000PTC000000' WHERE setting_key = 'cin'");
    expect(((await fill.build(a, 'agreement', 'wet')).missing || []).join(' | ')).toContain('CIN — Settings › Company');
  });

  test('Option 2, wet ink: every field filled, no seal image, no internal settings', async () => {
    const a = await associate('rate_card');
    const r = await fill.build(a, 'agreement', 'wet', { place: 'Bengaluru, Karnataka, India' });
    expect(r.buffer).toBeTruthy();
    const t = await text(r.buffer);
    expect(t).not.toMatch(/\[[^\]]{1,80}\]/);
    expect(t).toContain(a.name);
    expect(t).toContain('Passport — Z1234567');
    expect(t).toContain('First-Order Rate3%');
    expect(t).toContain('Repeat-Order Rate2%');
    expect(t).toContain('Earning Period36 months');
    expect(t).toContain('renews for the same period on the same Rate Card');
    expect(t).toContain('"Commission-Eligible Order"');
    expect(t).toContain('(Company seal)');
    expect(t).toContain("NexaCrest signs by its authorised signatory's ink signature and affixes its company seal.");
    for (const never of ['Highest Commission Rate', 'Minimum Order Value', 'Example (for illustration only)', 'Counting Order', 'rc_max']) expect(t).not.toContain(never);
    expect(await media(r.buffer)).toHaveLength(1); // wet ink: only the logo — no seal or signature image in the file at all
    // Owner 4 Dec 2026 (confirmed twice): no template instructions or red "*" marks; values in normal weight.
    for (const never of ['Yellow fields', 'Fields marked', 'are mandatory']) expect(t).not.toContain(never);
    const xml = await (await JSZip.loadAsync(r.buffer)).file('word/document.xml').async('string');
    expect(xml).not.toContain('C0392B');
    expect(xml).toMatch(/<w:r><w:rPr><w:rFonts[^>]*\/><w:sz w:val="18"\/><w:szCs w:val="18"\/><w:color w:val="000000"\/><\/w:rPr><w:t xml:space="preserve">Demo residence/); // the address is not bold
    expect(await text(r.buffer, 'word/footer1.xml')).toMatch(/ST[0-9A-F]{6}\/ASA\/\d{4}\/001/);
  });

  test('without a brand website the header line ends after the brand line', async () => {
    const a = await associate('rate_card');
    await db.execute('UPDATE associate_brands SET website = NULL WHERE id = :b', { b: Number(a.brand_id) });
    brands.reset();
    const r = await fill.build(a, 'agreement', 'wet');
    expect(r.buffer).toBeTruthy();
    const t = await text(r.buffer);
    expect(t).toContain('a division of NexaCrest International Private Limited');
    expect(t).not.toContain('Private Limited · ');
  });

  test('Option 1 with images fills his ladder and terms; the PDF says the same', async () => {
    const a = await associate('ladder');
    const r = await fill.build(a, 'agreement', 'images');
    expect(r.buffer).toBeTruthy();
    const t = await text(r.buffer);
    expect(t).not.toMatch(/\[[^\]]{1,80}\]/);
    expect(t).toContain('Counting Orders 1');
    expect(t).not.toContain('Highest Commission Rate');
    expect(await media(r.buffer)).toHaveLength(4); // logo, company seal, signature, Director seal
    const html = await pdf.htmlFromDocx(r.buffer);
    expect(html).toContain(a.name);
    expect(html).toContain('data:image/');
  });

  test('the Addendum is for Option 1 only and uses his signed agreement', async () => {
    expect((await fill.build(await associate('rate_card'), 'addendum', 'wet')).error).toBeTruthy();
    const a1 = await associate('ladder');
    expect(((await fill.build(a1, 'addendum', 'wet')).missing || []).join(' | ')).toContain('The number of the agreement he signed');
    const r = await fill.build(a1, 'addendum', 'wet', { agreement_no: 'SC/ASA/2025/014' });
    expect(r.buffer).toBeTruthy();
    const t = await text(r.buffer);
    expect(t).toContain('SC/ASA/2025/014');
    expect(t).toContain('1 January 2027'); // AGREEMENT DATED: his signed date
    expect(t).toContain('"Commission-Eligible Order"');
  });

  test('the number is next in the series and kept for the same associate', async () => {
    const a = await associate('rate_card');
    let b = await associate('rate_card');
    const ra = await fill.build(a, 'agreement', 'wet');
    await fill.record(a, 'agreement', 'wet', 'pdf', ra.number, ra.effective_on, md);
    expect((await fill.build(a, 'agreement', 'wet')).number).toBe(ra.number); // generated again: the same number
    const prefix = ra.number.slice(0, ra.number.lastIndexOf('/'));
    await db.execute('UPDATE associates SET brand_id = :b WHERE id = :id', { b: Number(a.brand_id), id: Number(b.id) });
    b = await associateRepository.find(Number(b.id));
    expect((await fill.build(b, 'agreement', 'wet')).number).toBe(`${prefix}/002`);
  });

  test('the page: Generate makes a Word file, records it and writes the Audit Log', async () => {
    const a = await associate('rate_card');
    const agent = request.agent(app);
    const csrfOf = (html) => html.match(/name="_csrf"\s+value="([^"]+)"/)[1];
    let csrf = csrfOf((await agent.get('/login')).text);
    const email = (await db.queryOne('SELECT email FROM users WHERE id = :id', { id: md })).email;
    await agent.post('/login').type('form').send({ _csrf: csrf, email, password: PASSWORD });
    const page = await agent.get(`/associates/${a.id}`);
    expect(page.text).toContain('data-generate-agreement');
    csrf = csrfOf(page.text);
    // D-477: the page comes back (the button does not stay on "Working…"), and the new copy downloads by itself from the list.
    const back = await agent.post(`/associates/${a.id}/agreement-generate`).type('form')
      .send({ _csrf: csrf, kind: 'agreement', signature: 'wet', format: 'docx', effective_on: '2027-01-01', place: 'Bengaluru, Karnataka, India' });
    expect(back.status).toBe(302);
    expect(back.headers.location).toBe(`/associates/${a.id}#agreement-copies`);
    const after = await agent.get(`/associates/${a.id}`);
    expect(after.text).toContain('downloaded (not shown to the associate yet).'); // D-517
    const link = after.text.match(/<a href="([^"]+)" data-auto-download>Download<\/a>/);
    expect(link).toBeTruthy();
    expect((await agent.get(`/associates/${a.id}`)).text).not.toContain('data-auto-download>'); // only once
    const res = await agent.get(link[1]).buffer(true).parse((r, cb) => { const c = []; r.on('data', (d) => c.push(d)); r.on('end', () => cb(null, Buffer.concat(c))); });
    expect(res.status).toBe(200);
    expect(res.headers['content-type']).toContain('wordprocessingml');
    expect(await text(res.body)).toContain(a.name);
    const row = await db.queryOne('SELECT * FROM associate_agreement_documents WHERE associate_id = :a', { a: Number(a.id) });
    expect([row.kind, Number(row.option_no), row.signature, row.file_format]).toEqual(['agreement', 2, 'wet', 'docx']);
    const audit = await db.queryOne("SELECT new_value FROM audit_log WHERE action_type = 'ASSOCIATE_AGREEMENT_GENERATED' AND entity_id = :a", { a: Number(a.id) });
    expect(audit.new_value).toContain('Agreement, Option 2, wet ink, DOCX');
  });

  test('an associate abroad gets Tax ID instead of PAN and GSTIN', async () => {
    // Owner 4 Dec 2026 (confirmed twice): abroad, "Tax ID" (his tax ID or "None given"), no GSTIN line, "for GST in India".
    let a = await associate('rate_card');
    await db.execute("UPDATE associates SET based_in = 'abroad', country = 'Germany', pan = NULL, tax_id = 'DE123456789' WHERE id = :id", { id: Number(a.id) });
    a = await associateRepository.find(Number(a.id));
    let r = await fill.build(a, 'agreement', 'wet');
    expect(r.buffer).toBeTruthy();
    const t = await text(r.buffer);
    expect(t).toContain('Tax ID: DE123456789');
    expect(t).not.toContain('PAN (if resident in India)');
    expect(t).not.toContain('GSTIN (if registered)');
    expect(t).toContain('resident in Germany and is not registered for GST in India;');
    // Owner 4 Dec 2026 (confirmed twice): Clause 7.5 — the signed Agreement apart from KYC; video KYC recorded or live.
    expect(t).toContain("No Commission is paid until this Agreement, signed by the Associate, has been accepted by NexaCrest and the Associate's KYC is complete");
    expect(t).toContain('bank proof and a video KYC (recorded by the Associate or on a live call), and also PAN');
    expect(t).not.toContain('a live video KYC call');
    // D-474 (owner 4 Dec 2026, confirmed twice): Clause 7.4 in the words of D-470 — "exchange rate", no SHA option.
    expect(t).toContain("NexaCrest sends the fixed Rupee amount by SWIFT. The Associate's bank converts it into the Associate's currency at its own exchange rate. All bank charges until the money reaches the Associate's bank are NexaCrest's; the Associate's own bank's charges for receiving and converting it are the Associate's.");
    expect(t).not.toContain('unless it notifies otherwise');
    // D-476 (owner 4 Dec 2026, confirmed twice): the footer on every page asks for signatures, not initials.
    expect(fill.pdfReference('agreement', 'X/1').endsWith('Signature — NexaCrest: ________   Associate: ________')).toBe(true);
    await db.execute('UPDATE associates SET tax_id = NULL WHERE id = :id', { id: Number(a.id) });
    r = await fill.build(await associateRepository.find(Number(a.id)), 'agreement', 'images');
    expect(await text(r.buffer)).toContain('Tax ID: None given');
    // India is unchanged.
    const ti = await text((await fill.build(await associate('rate_card'), 'agreement', 'wet')).buffer);
    expect(ti).toContain('PAN (if resident in India): AAAAA0000A');
    expect(ti).toContain('GSTIN (if registered): Not registered');
    expect(ti).toContain('is not registered for GST;');
  });

  // D-501 (owner 5 Dec 2026, confirmed twice): the Final watermark of Settings › Watermarks on every page, Word and PDF.
  test('the agreement carries the Final watermark in Word and PDF', async () => {
    const dgs = require('../../src/services/documentGenerationService');
    const wm = await dgs.finalWatermark();
    expect(wm.enabled).toBe(true);
    for (const signature of ['images', 'wet']) {
      const r = await fill.build(await associate('rate_card'), 'agreement', signature);
      expect(r.buffer).toBeDefined();
      const z = await JSZip.loadAsync(r.buffer);
      const hdr = await z.file('word/header_nx_watermark.xml').async('string');
      expect(hdr).toContain(`string="${wm.text}"`);
      expect(hdr).toContain('mso-position-horizontal:center');
      expect(await z.file('word/_rels/document.xml.rels').async('string')).toContain('Target="header_nx_watermark.xml"');
      expect(await z.file('[Content_Types].xml').async('string')).toContain('/word/header_nx_watermark.xml');
      expect((await z.file('word/document.xml').async('string')).split('<w:headerReference w:type="default" r:id="rIdNxWatermark"/>').length - 1).toBe(1);
      const html = await pdf.htmlFromDocx(r.buffer, wm);
      expect(html).toContain(`<div class="watermark-text">${wm.text}</div>`);
      if (wm.show_image) expect(html).toContain('<img class="watermark-image" src="data:'); // the logo, when its file is there
      if (process.env.D501_OUT) {
        require('fs').writeFileSync(`${process.env.D501_OUT}/agreement-${signature}.docx`, r.buffer);
        require('fs').writeFileSync(`${process.env.D501_OUT}/agreement-${signature}.html`, html);
      }
    }
    // Switched off in Settings › Watermarks: nothing is added.
    const html = await pdf.htmlFromDocx((await fill.build(await associate('rate_card'), 'agreement', 'wet')).buffer, { enabled: false });
    expect(html).not.toContain('watermark-text');
  });

  // D-502 (owner 5 Dec 2026, confirmed twice; changes D-500): a document on file without its number — or with a stand-in such
  // as "NOT-AVAILABLE" — is printed "<document> — copy provided, number not available"; only a missing document is refused.
  test('a document without its number is printed as copy provided', async () => {
    const a = await associate('rate_card');
    const id = Number(a.id);
    const docText = async (r) => {
      expect(r.buffer).toBeDefined();
      return (await (await JSZip.loadAsync(r.buffer)).file('word/document.xml').async('string')).replace(/<[^>]+>/g, '');
    };
    await db.execute("UPDATE associate_documents SET reference = 'NOT-AVAILABLE', id_doc_type = 'national_id' WHERE associate_id = :a AND kind = 'identity'", { a: id });
    expect(await docText(await fill.build(a, 'agreement', 'wet'))).toContain('National ID card — copy provided, number not available');
    await db.execute("UPDATE associate_documents SET reference = NULL WHERE associate_id = :a AND kind = 'identity'", { a: id });
    expect(await docText(await fill.build(a, 'agreement', 'wet'))).toContain('National ID card — copy provided, number not available');
    // India: a PAN card and a GST certificate on file without their numbers.
    await db.execute('UPDATE associates SET pan = NULL, gstin = NULL WHERE id = :a', { a: id });
    for (const kind of ['pan', 'gst']) {
      await db.execute("INSERT INTO associate_documents (associate_id, kind, file_id, uploaded_by_associate, status) SELECT :a, :k, file_id, 1, 'accepted' FROM associate_documents WHERE associate_id = :a2 AND kind = 'identity' LIMIT 1", { a: id, k: kind, a2: id });
    }
    const t = await docText(await fill.build(await associateRepository.find(id), 'agreement', 'wet'));
    expect(t).toContain('PAN card — copy provided, number not available');
    expect(t).toContain('GST certificate — copy provided, number not available');
    expect(t).toContain('is registered for GST');
    // Only a missing document is refused.
    await db.execute("DELETE FROM associate_documents WHERE associate_id = :a AND kind IN ('identity', 'aadhaar', 'pan')", { a: id });
    const r = await fill.build(await associateRepository.find(id), 'agreement', 'wet');
    expect(r.missing).toContain("The associate's ID proof — KYC documents on this page");
    expect(r.missing).toContain("The associate's PAN — KYC documents on this page");
  });
});
