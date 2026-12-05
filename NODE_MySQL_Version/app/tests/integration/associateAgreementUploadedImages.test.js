'use strict';

/**
 * Owner 5 Dec 2026 ("confirm 1 and confirm 2"): an agreement "with seal and signature images" prints the pictures
 * uploaded in the app — the active company seal (Settings › Documents › Assets) and the default signature and designation
 * seal of the default signatory (the MD) — never pictures kept in the template; it is refused while one is not uploaded.
 * Wet ink is unchanged. Node has no image library: a WebP or GIF is kept as it is with its own extension (PHP turns it
 * into PNG). PHP twin: tests/Integration/AssociateAgreementUploadedImagesTest.php.
 */
const crypto = require('crypto');
const fs = require('fs');
const os = require('os');
const path = require('path');
const JSZip = require('jszip');
const db = require('../../src/config/db');
const associateRepository = require('../../src/repositories/associateRepository');
const brandRepository = require('../../src/repositories/associateBrandRepository');
const signatoryRepository = require('../../src/repositories/signatoryRepository');
const brands = require('../../src/services/associateBrands');
const fill = require('../../src/services/associateAgreementFill');
const pdf = require('../../src/services/associateAgreementPdf');

// 4 × 4 test pictures (the same bytes as the PHP twin).
const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAQAAAAECAYAAACp8Z5+AAAAFUlEQVR4nGM8wcDwnwEJMDGgAcICAHVsAc/wTIzAAAAAAElFTkSuQmCC';
const JPEG = '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjL/wAARCAAEAAQDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwDxaiiiv1k4T//Z';
const WEBP = 'UklGRjwAAABXRUJQVlA4IDAAAADwAQCdASoEAAQAAUAmJaACdLoB+AAETAAA/vBsr/8/M7txf1W/+vR/PR/PR/jhAAA=';
// The repository's own storage (the files shipped in git), whatever STORAGE_BASE_PATH points at.
const REPO_ASSETS = path.join(__dirname, '..', '..', '..', 'storage', 'assets');

describe('Associate agreement with seal and signature images uses the uploaded pictures (owner 5 Dec 2026)', () => {
  let md;
  let defaultBefore;
  let files = [];
  let assetIds = [];
  let userAssetIds = [];

  afterAll(async () => {
    await db.pool.end();
  });

  const createUser = async () => {
    const role = await db.queryOne("SELECT id FROM roles WHERE name = 'Managing Director'");
    return (await db.execute(
      `INSERT INTO users (name, email, phone, password_hash, role_id, is_active, force_password_change, two_fa_enabled, is_super_admin)
       VALUES ('Jest Images MD', :email, NULL, 'x', :r, 1, 0, 0, 0)`,
      { email: `jest-img-${crypto.randomBytes(4).toString('hex')}@email.com`, r: role.id },
    )).insertId;
  };

  beforeEach(async () => {
    brands.reset();
    md = await createUser();
    await db.execute("UPDATE company_settings SET setting_value = 'U12345KA2020PTC123456' WHERE setting_key = 'cin'");
    defaultBefore = await signatoryRepository.globalDefaultSignatoryUserId();
  });

  afterEach(async () => {
    for (const id of assetIds) await db.execute('DELETE FROM assets WHERE id = :id', { id });
    for (const id of userAssetIds) await db.execute('DELETE FROM user_signature_assets WHERE id = :id', { id });
    if (defaultBefore !== null && defaultBefore !== undefined) await db.execute('UPDATE company_default_signatory SET user_id = :u WHERE id = 1', { u: defaultBefore });
    else await db.execute('DELETE FROM company_default_signatory WHERE id = 1');
    for (const f of files) fs.rmSync(f, { force: true });
    files = []; assetIds = []; userAssetIds = [];
  });

  const file = (b64, ext) => {
    const p = path.join(os.tmpdir(), `agr-img-${crypto.randomBytes(5).toString('hex')}.${ext}`);
    fs.writeFileSync(p, Buffer.from(b64, 'base64'));
    files.push(p);
    return p;
  };

  // The company seal (newest active "seal" asset) and the signatory's default signature and designation seal.
  const upload = async (sealPath, sealMime, signatory, mine) => {
    assetIds.push((await db.execute("INSERT INTO assets (asset_type, name, server_path, mime_type, is_active, uploaded_by) VALUES ('seal', 'Test company seal', :p, :m, 1, :u)",
      { p: sealPath, m: sealMime, u: md })).insertId);
    for (const [kind, [p, mime]] of Object.entries(mine)) {
      userAssetIds.push((await db.execute(`INSERT INTO user_signature_assets (user_id, asset_kind, label, server_path, mime_type, is_default_for_kind, is_active, uploaded_by)
        VALUES (:u, :k, 'Test', :p, :m, 1, 1, :by)`, { u: signatory, k: kind, p, m: mime, by: md })).insertId);
    }
  };

  const signatory = async () => {
    const id = await createUser();
    await db.execute('UPDATE users SET is_signatory_eligible = 1 WHERE id = :id', { id });
    await db.execute('INSERT INTO company_default_signatory (id, user_id, updated_by) VALUES (1, :u, :by) ON DUPLICATE KEY UPDATE user_id = VALUES(user_id)', { u: id, by: md });
    return id;
  };

  const associate = async () => {
    const tag = crypto.randomBytes(3).toString('hex');
    const brand = await brandRepository.save(null, { code: `im${tag}`, name: `Stone Division ${tag}`, tagline: brands.DEFAULT_TAGLINE, products: 'Natural Stone',
      website: 'stone.example.com', email: null, status: 'active' }, md);
    const id = (await db.execute(`INSERT INTO associates (name, status, commission_mode, agreement_signed_on, email, phone, address, pan, based_in, country, personal_code, brand_id)
      VALUES (:n, 'active', 'ladder', '2027-01-01', :e, '+91-0000000000', 'Demo residence, 2 Demo Street, Pune 411001, India', 'AAAAA0000A', 'india', 'India', :c, :b)`,
    { n: `Images Associate ${tag}`, e: `img-${tag}@email.com`, c: `I${tag.toUpperCase()}`, b: brand })).insertId;
    const f = (await db.execute("INSERT INTO file_store (file_origin, server_path, uuid_filename, original_filename, file_size_bytes, mime_type) VALUES ('RECEIVED', '/tmp/none.pdf', :u, 'id.pdf', 10, 'application/pdf')",
      { u: `id-${crypto.randomBytes(6).toString('hex')}.pdf` })).insertId;
    await db.execute("INSERT INTO associate_documents (associate_id, kind, file_id, uploaded_by_associate, status, reference, id_doc_type) VALUES (:a, 'identity', :f, 1, 'accepted', 'Z1234567', 'passport')", { a: id, f });
    return associateRepository.find(id);
  };

  // media part => bytes (a watermark picture left out), plus the rels and content types as text.
  const parts = async (buf) => {
    const z = await JSZip.loadAsync(buf);
    const out = {};
    for (const n of Object.keys(z.files)) {
      if (!z.files[n].dir && n.startsWith('word/media/') && n !== 'word/media/nx_watermark.png') out[n] = await z.file(n).async('nodebuffer');
    }
    for (const n of ['word/_rels/document.xml.rels', '[Content_Types].xml']) out[n] = await z.file(n).async('string');
    return out;
  };
  const mediaNames = (p) => Object.keys(p).filter((n) => n.startsWith('word/media/'));

  test('the uploaded seal and signature pictures are the ones printed', async () => {
    const who = await signatory();
    const seal = file(JPEG, 'jpg');
    const sig = file(PNG, 'png');
    const mdSeal = file(WEBP, 'webp');
    await upload(seal, 'image/jpeg', who, { signature: [sig, 'image/png'], designation_seal: [mdSeal, 'image/webp'] });

    for (const kind of ['agreement', 'addendum']) {
      const r = await fill.build(await associate(), kind, 'images', { agreement_no: 'SC/ASA/2025/014' });
      expect(r.error).toBeUndefined();
      expect(r.buffer).toBeTruthy();
      const p = await parts(r.buffer);
      const template = await parts(fs.readFileSync(fill.templatePath(kind, 1, 'images')));
      expect(p['word/media/image1.jpg'].equals(template['word/media/image1.jpg'])).toBe(true); // the logo stays
      expect(p['word/media/image2.jpg'].equals(fs.readFileSync(seal))).toBe(true); // company seal = the uploaded JPEG, as it is
      expect(p['word/media/image3.png'].equals(fs.readFileSync(sig))).toBe(true); // MD signature = the uploaded PNG, as it is
      // The WebP MD seal is kept as it is under the same name with .webp; the rels and content types follow.
      expect(p['word/media/image4.jpg']).toBeUndefined();
      expect(p['word/media/image4.webp'].equals(fs.readFileSync(mdSeal))).toBe(true);
      expect(p['word/_rels/document.xml.rels']).toContain('Target="media/image4.webp"');
      expect(p['word/_rels/document.xml.rels']).not.toContain('media/image4.jpg');
      expect(p['[Content_Types].xml']).toContain('<Default Extension="webp" ContentType="image/webp"/>');
      expect(mediaNames(p)).toHaveLength(4);
      // The PDF is made from the filled Word file, so it shows the same pictures.
      const html = await pdf.htmlFromDocx(r.buffer);
      expect(html).toContain(`data:image/jpeg;base64,${JPEG}`);
      expect(html).toContain(`data:image/png;base64,${PNG}`);
      expect(html).toContain(`data:image/webp;base64,${WEBP}`);
    }
  });

  test('a JPEG signature gets the .jpg extension and its content type', async () => {
    const who = await signatory();
    await upload(file(PNG, 'png'), 'image/png', who, { signature: [file(JPEG, 'jpg'), 'image/jpeg'], designation_seal: [file(JPEG, 'jpg'), 'image/jpeg'] });
    const r = await fill.build(await associate(), 'agreement', 'images');
    expect(r.buffer).toBeTruthy();
    const p = await parts(r.buffer);
    expect(p['word/media/image2.png'].equals(Buffer.from(PNG, 'base64'))).toBe(true); // a PNG company seal: image2.png
    expect(p['word/media/image3.jpg'].equals(Buffer.from(JPEG, 'base64'))).toBe(true); // a JPEG signature: image3.jpg
    expect(p['word/media/image4.jpg'].equals(Buffer.from(JPEG, 'base64'))).toBe(true);
    expect(p['word/_rels/document.xml.rels']).toContain('Target="media/image2.png"');
    expect(p['word/_rels/document.xml.rels']).toContain('Target="media/image3.jpg"');
  });

  test('refused while a picture is not uploaded', async () => {
    await signatory(); // the default signatory has no signature or designation seal yet
    await upload('/nonexistent/company_seal.png', 'image/png', md, {}); // the newest company seal's file is gone
    let r = await fill.build(await associate(), 'agreement', 'images');
    expect(r).toEqual({ error: "Upload the company seal, the Managing Director's signature, the Managing Director's designation seal first (Settings › Documents › Assets / Signatories › People & signatures) — the agreement with seal and signature images uses them." });

    const who = await signatory();
    await upload(file(PNG, 'png'), 'image/png', who, { signature: [file(PNG, 'png'), 'image/png'] });
    r = await fill.build(await associate(), 'agreement', 'images');
    expect(r.error).toBe("Upload the Managing Director's designation seal first (Settings › Documents › Assets / Signatories › People & signatures) — the agreement with seal and signature images uses them.");
    expect(r.buffer).toBeUndefined();
  });

  test('wet ink is unchanged and needs no pictures', async () => {
    await signatory(); // no pictures at all
    const r = await fill.build(await associate(), 'agreement', 'wet');
    expect(r.buffer).toBeTruthy();
    const p = await parts(r.buffer);
    const template = await parts(fs.readFileSync(fill.templatePath('agreement', 1, 'wet')));
    expect(mediaNames(p)).toEqual(mediaNames(template)); // the same pictures (the logo only)
    expect(p['word/media/image1.jpg'].equals(template['word/media/image1.jpg'])).toBe(true);
  });

  test('the images templates hold only sample pictures', async () => {
    const sample = fs.readFileSync(path.join(REPO_ASSETS, 'signatures', 'md_signature_default.png'));
    for (const f of ['associate_agreement_template.docx', 'associate_agreement_option2_template.docx', 'associate_agreement_addendum_template.docx']) {
      const p = await parts(fs.readFileSync(path.join(REPO_ASSETS, 'reference_library', f)));
      for (const part of Object.keys(fill.IMAGE_PARTS)) expect(p[part]).toBeTruthy();
      expect(p['word/media/image3.png'].equals(sample)).toBe(true); // the signature in the template is the sample
    }
  });
});
