'use strict';

const path = require('path');
const fs = require('fs');

/**
 * D-459 (owner 4 Dec 2026, changes D-252): the signed agreement is not a KYC item. KYC complete → the MD / ED sends the
 * generated agreement to his portal → he downloads it, signs it, uploads it → staff accept it → with KYC complete and
 * bank details verified he becomes Active by himself and his code and links work. Payouts still need the signed
 * agreement. PHP twin: AssociateAgreementFlowD459Test.php.
 */
const bcrypt = require('bcrypt');
const crypto = require('crypto');
const request = require('supertest');
const app = require('../../src/server');
const db = require('../../src/config/db');
const associateRepository = require('../../src/repositories/associateRepository');
const associateDocumentRepository = require('../../src/repositories/associateDocumentRepository');
const brandRepository = require('../../src/repositories/associateBrandRepository');
const incentiveRepository = require('../../src/repositories/incentiveRepository');
const brands = require('../../src/services/associateBrands');
const associateKyc = require('../../src/services/associateKyc');
const associatePortalService = require('../../src/services/associatePortalService');
const { todayIst } = require('../../src/helpers/dbDateTime');
const { completeAssociateKyc } = require('../support/fixtures');

describe('D-459 KYC → agreement to sign → Active', () => {
  const PASSWORD = 'JestD459!12345';
  const A_PASSWORD = 'D459Assoc12345';
  const csrfOf = (html) => html.match(/name="_csrf"\s+value="([^"]+)"/)[1];
  let md;

  afterAll(async () => {
    await db.pool.end();
  });

  beforeEach(async () => {
    brands.reset();
    await db.execute("UPDATE company_settings SET setting_value = 'U12345KA2020PTC123456' WHERE setting_key = 'cin'");
    const role = await db.queryOne("SELECT id FROM roles WHERE name = 'Managing Director'");
    md = (await db.execute(
      `INSERT INTO users (name, email, phone, password_hash, role_id, is_active, force_password_change, two_fa_enabled, is_super_admin)
       VALUES ('Jest D459 MD', :email, NULL, :hash, :r, 1, 0, 0, 0)`,
      { email: `jest-d459-${crypto.randomBytes(4).toString('hex')}@email.com`, hash: await bcrypt.hash(PASSWORD, 4), r: role.id },
    )).insertId;
    for (const [k, v] of Object.entries({ associate_default_mode: 'rate_card', rc_first_pct: '3.00', rc_repeat_pct: '2.00', rc_earning_months: '36', rc_agreement_months: '12' })) {
      await incentiveRepository.setSetting(k, v, md);
    }
  });

  async function invited() {
    const tag = crypto.randomBytes(3).toString('hex');
    const brand = await brandRepository.save(null, { code: `fl${tag}`, name: `Flow Division ${tag}`, tagline: brands.DEFAULT_TAGLINE, products: 'Natural Stone', website: null, email: null, status: 'active' }, md);
    const id = (await db.execute(`INSERT INTO associates (name, status, commission_mode, email, phone, address, based_in, country, tax_id, personal_code, brand_id, portal_enabled)
      VALUES (:n, 'invited', 'rate_card', :e, '+49-0000000000', 'Demo Strasse 2, 10115 Berlin, Germany', 'abroad', 'Germany', 'DE123456789', :c, :b, 1)`,
    { n: `D459 Associate ${tag}`, e: `d459-${tag}@email.com`, c: `F${tag.toUpperCase()}`, b: brand })).insertId;
    return associateRepository.find(id);
  }

  async function staff() {
    const agent = request.agent(app);
    const csrf = csrfOf((await agent.get('/login')).text);
    const email = (await db.queryOne('SELECT email FROM users WHERE id = :id', { id: md })).email;
    await agent.post('/login').type('form').send({ _csrf: csrf, email, password: PASSWORD });
    return agent;
  }

  async function portal(a) {
    const agent = request.agent(app);
    const token = await associatePortalService.issueToken(Number(a.id), 'set_password', 60);
    const csrf = csrfOf((await agent.get(`/associate/set-password/${token}`)).text);
    await agent.post(`/associate/set-password/${token}`).type('form').send({ _csrf: csrf, new_password: A_PASSWORD, confirm_password: A_PASSWORD });
    const loginCsrf = csrfOf((await agent.get('/associate/login')).text);
    await agent.post('/associate/login').type('form').send({ _csrf: loginCsrf, email: a.email, password: A_PASSWORD });
    const codePage = (await agent.get('/associate/login/code')).text;
    const code = codePage.match(/your login code is (\d{6})/)[1];
    await agent.post('/associate/login/code').type('form').send({ _csrf: csrfOf(codePage), code });
    return agent;
  }

  const generate = (agent, id, csrf) => agent.post(`/associates/${id}/agreement-generate`).type('form')
    .send({ _csrf: csrf, kind: 'agreement', signature: 'wet', format: 'docx', effective_on: todayIst(), place: 'Bengaluru, Karnataka, India' });

  test('D-477: Generate brings the page back and downloads the kept copy by itself, once', async () => {
    const a = await invited();
    const id = Number(a.id);
    const s = await staff();
    let page = (await s.get(`/associates/${id}`)).text;
    expect(page).toContain('data-agreement-none-to-send'); // nothing to make available yet: the box says what to do
    await completeAssociateKyc(id);
    await db.execute("DELETE FROM associate_documents WHERE associate_id = :a AND kind = 'agreement'", { a: id });
    await db.execute("UPDATE associate_documents SET reference = 'Z1234567', id_doc_type = 'passport' WHERE associate_id = :a AND kind = 'identity'", { a: id });
    const r = await s.post(`/associates/${id}/agreement-generate`).type('form')
      .send({ _csrf: csrfOf(page), kind: 'agreement', signature: 'wet', format: 'docx', effective_on: todayIst(), place: 'Bengaluru, Karnataka, India' });
    expect(r.status).toBe(302);
    const doc = await db.queryOne('SELECT id FROM associate_agreement_documents WHERE associate_id = :a ORDER BY id DESC LIMIT 1', { a: id });
    page = (await s.get(`/associates/${id}`)).text;
    expect(page).toContain('downloaded (not shown to the associate yet).'); // D-517
    expect(page).toContain(`<a href="/associates/${id}/agreement-documents/${doc.id}/download" data-auto-download>Download</a>`);
    expect(page).toContain(`/agreement-documents/${doc.id}/make-available`); // staff check it, then make it available
    expect(page).not.toContain('data-agreement-none-to-send');
    expect((await s.get(`/associates/${id}`)).text).not.toContain('data-auto-download>'); // only once
    expect(await associateKyc.agreementSent(id)).toBeNull(); // kept, not shown to the associate
    // D-477: the copy signed by both may be a PDF, a photo or a Word file.
    expect((await db.queryOne("SELECT allowed_extensions FROM file_upload_contexts WHERE context_key = 'associate_agreement'")).allowed_extensions).toBe('pdf,jpg,jpeg,png,doc,docx');
  });

  test('D-517: no step 4 — Generate always keeps the copy and downloads it, whatever is posted; the box says "the associate"', async () => {
    const a = await invited();
    const id = Number(a.id);
    const s = await staff();
    await completeAssociateKyc(id);
    await db.execute("DELETE FROM associate_documents WHERE associate_id = :a AND kind = 'agreement'", { a: id });
    await db.execute("UPDATE associate_documents SET reference = 'Z1234567', id_doc_type = 'passport' WHERE associate_id = :a AND kind = 'identity'", { a: id });
    let page = (await s.get(`/associates/${id}`)).text;
    expect(page).toContain('data-generate-agreement');
    expect(page).not.toContain('name="deliver"'); // step 4 is gone
    expect(page).not.toContain('4. Then');
    // D-518 (owner 6 Dec 2026): the document is a plain line; the numbered steps start at the signature.
    expect(page).toContain('<input type="hidden" name="kind" value="agreement">');
    expect(page).toContain('<b>Document:</b> Associate Agreement');
    expect(page).not.toContain('1. Document');
    expect(page).toContain("<legend>1. NexaCrest's signature *</legend>");
    expect(page).toContain('<legend>2. File *</legend>');
    const view = fs.readFileSync(path.join(__dirname, '../../views/associates/_generate_agreement.njk'), 'utf8');
    expect(view).toMatch(/\{% if __pv\.option == 1 %\}\s*<button type="button" class="btn-link" data-set-field="kind" data-set-value="addendum" data-addendum-link>Signed the earlier agreement \(before 2 Dec 2026\)\? Make an Addendum instead<\/button>/);
    if (page.includes('(Option 1)')) {
      expect(page).toContain('data-addendum-link');
      expect(page).toContain('<b>Document:</b> Addendum to the Associate Agreement');
    } else {
      expect(page).not.toContain('data-addendum-link');
    }
    expect(page).toContain('<th>Associate sees</th>');
    expect(page).toContain('(you see every copy; the associate sees only the one marked "yes")');
    expect(page).not.toContain('He sees');

    // An old form (or a crafted post) asking for "keep only" is ignored: the copy is kept AND downloads.
    const r = await s.post(`/associates/${id}/agreement-generate`).type('form')
      .send({ _csrf: csrfOf(page), kind: 'agreement', signature: 'wet', format: 'docx', deliver: 'keep', effective_on: todayIst(), place: 'Bengaluru, Karnataka, India' });
    expect(r.status).toBe(302);
    const doc = await db.queryOne('SELECT id, agreement_no FROM associate_agreement_documents WHERE associate_id = :a ORDER BY id DESC LIMIT 1', { a: id });
    page = (await s.get(`/associates/${id}`)).text;
    expect(page).toContain(`Agreement ${doc.agreement_no} made, kept on the associate&#39;s page and downloaded (not shown to the associate yet).`);
    expect(page).toContain(`<a href="/associates/${id}/agreement-documents/${doc.id}/download" data-auto-download>Download</a>`); // deliver=keep still downloads
    expect(page).toContain('>Make available to the associate</button>');
    expect(page).not.toContain('Make available to him');
    expect(page).toContain('2 · Made available to the associate');
    expect(page).toContain('3 · Signed by the associate');
    expect(await associateKyc.agreementSent(id)).toBeNull(); // kept, not shown to the associate
  });

  test('the whole flow from KYC to Active', async () => {
    let a = await invited();
    const id = Number(a.id);
    expect(associateKyc.requiredItems(a).map((i) => i.key)).not.toContain('agreement'); // not a KYC item

    const s = await staff();
    let page = (await s.get(`/associates/${id}`)).text;
    // D-475: Generate keeps the copy on the associate's page; "Make available to the associate" is a separate step, only once KYC is complete.
    expect(page).toContain('data-agreement-copies');
    expect(page).not.toContain('value="portal"');
    expect(page).toContain('Signed agreement:</b> Not sent yet');

    await completeAssociateKyc(id);
    await db.execute("DELETE FROM associate_documents WHERE associate_id = :a AND kind = 'agreement'", { a: id });
    await db.execute("UPDATE associate_documents SET reference = 'Z1234567', id_doc_type = 'passport' WHERE associate_id = :a AND kind = 'identity'", { a: id });
    await db.execute("INSERT INTO associate_bank_accounts (associate_id, holder_name, account_number_enc, account_last4, bank_name, status) VALUES (:a, 'TEST Holder', 'x', '1234', 'TEST Bank', 'verified')", { a: id });
    a = await associateRepository.find(id);
    expect(await associateKyc.complete(a)).toBe(true);
    expect(await associateKyc.missingForActive(a)).toEqual(['Signed agreement']);
    expect(await associateKyc.missingForPayout(a)).toContain('Signed agreement'); // payouts still need it
    page = (await s.get(`/associates/${id}`)).text;
    await s.post(`/associates/${id}/status`).type('form').send({ _csrf: csrfOf(page), status: 'active', reason: 'Trying to activate before the agreement' });
    expect((await associateRepository.find(id)).status).toBe('invited');

    // Generate keeps it on the associate's page (and downloads it, D-517); "Make available" is refused while any KYC item is open again.
    page = (await s.get(`/associates/${id}`)).text;
    expect((await generate(s, id, csrfOf(page))).status).toBe(302);
    expect(await associateKyc.agreementSent(id)).toBeNull(); // kept, not shown to the associate
    const docId = Number((await db.queryOne('SELECT id FROM associate_agreement_documents WHERE associate_id = :a ORDER BY id DESC LIMIT 1', { a: id })).id);
    await db.execute("UPDATE associate_documents SET status = 'received' WHERE associate_id = :a AND kind = 'address'", { a: id });
    page = (await s.get(`/associates/${id}`)).text;
    await s.post(`/associates/${id}/agreement-documents/${docId}/make-available`).type('form').send({ _csrf: csrfOf(page) });
    expect(await associateKyc.agreementSent(id)).toBeNull();
    await db.execute("UPDATE associate_documents SET status = 'accepted' WHERE associate_id = :a AND kind = 'address'", { a: id });

    // Made available to him (portal notice + e-mail); the copy signed by both cannot be uploaded before he signs.
    page = (await s.get(`/associates/${id}`)).text;
    expect((await s.post(`/associates/${id}/agreement-documents/${docId}/make-available`).type('form').send({ _csrf: csrfOf(page) })).status).toBe(302);
    expect(await associateKyc.agreementSent(id)).not.toBeNull();
    expect((await associateKyc.agreementStatus(a)).status).toBe('to_sign');
    expect((await db.queryOne("SELECT action_type FROM audit_log WHERE entity_id = :a AND action_type LIKE 'ASSOCIATE_AGREEMENT_%' ORDER BY id DESC LIMIT 1", { a: id })).action_type).toBe('ASSOCIATE_AGREEMENT_MADE_AVAILABLE');
    expect((await db.queryOne("SELECT message FROM associate_events WHERE associate_id = :a AND event = 'agreement_to_sign' ORDER BY id DESC LIMIT 1", { a: id })).message).toContain('sign every page');

    const p = await portal(a);
    let profile = (await p.get('/associate/profile')).text;
    expect(profile).toContain('data-my-agreement');
    expect(profile).toContain('Ready to sign — download it, sign it and upload the signed copy');
    expect(profile).toContain('Sign every page, and sign the signature box at the end with the date and place.');
    expect(profile).toContain('href="/associate/agreement/to-sign"');
    const dl = await p.get('/associate/agreement/to-sign').buffer(true).parse((r, cb) => { const c = []; r.on('data', (d) => c.push(d)); r.on('end', () => cb(null, Buffer.concat(c))); });
    expect(dl.status).toBe(200);
    expect(dl.body.slice(0, 2).toString()).toBe('PK'); // the Word file
    expect((await p.get('/associate/clients')).text).toContain('data-code-not-active');

    // He uploads the signed copy: the unsigned copy is no longer shown; "Accept" alone does not finish it.
    const f = (await db.execute("INSERT INTO file_store (file_origin, server_path, uuid_filename, original_filename, file_size_bytes, mime_type) VALUES ('RECEIVED', '/tmp/none.pdf', :u, 'signed.pdf', 10, 'application/pdf')",
      { u: `sg-${crypto.randomBytes(4).toString('hex')}.pdf` })).insertId;
    const doc = Number(await associateDocumentRepository.add(id, 'agreement', f, null, null, true, null));
    expect((await associateKyc.agreementStatus(await associateRepository.find(id))).status).toBe('pending');
    profile = (await p.get('/associate/profile')).text;
    expect(profile).toContain('data-agreement-waiting');
    expect(profile).not.toContain('href="/associate/agreement/to-sign"');
    expect((await p.get('/associate/agreement/to-sign')).text).toContain('No agreement has been sent to you yet.');
    expect(await associateKyc.review(await associateRepository.find(id), doc, 'accept', '', md)).toMatch(/^To accept the associate's signed agreement, sign it for NexaCrest/);
    expect((await associateRepository.find(id)).status).toBe('invited');
    page = (await s.get(`/associates/${id}`)).text;
    expect(page).toContain('data-agreement-waiting');
    expect(page).toContain('the associate sees it straight away and becomes Active.'); // D-478: what each button is for
    expect(page).toContain('data-agreement-final-form');

    // NexaCrest uploads the copy signed by both (real upload): he becomes Active by himself and sees only that copy.
    const up = await s.post(`/associates/${id}/agreement-signed-by-both`).field('_csrf', csrfOf(page)).attach('document', Buffer.from('%PDF-1.4 signed by both'), { filename: 'signed-by-both.pdf', contentType: 'application/pdf' });
    expect(up.status).toBe(302);
    const after = await associateRepository.find(id);
    expect(after.status).toBe('active');
    expect((await associateKyc.agreementStatus(after)).status).toBe('accepted');
    expect(await associateKyc.missingForPayout(after)).toEqual([]);
    expect((await db.queryOne("SELECT new_value FROM audit_log WHERE action_type = 'ASSOCIATE_STATUS_CHANGED' AND entity_id = :a ORDER BY id DESC LIMIT 1", { a: id })).new_value).toBe('active');
    expect(Number((await db.queryOne("SELECT COUNT(*) AS n FROM audit_log WHERE action_type = 'ASSOCIATE_AGREEMENT_COUNTERSIGNED' AND entity_id = :a", { a: id })).n)).toBe(1);
    expect((await db.queryOne("SELECT message FROM associate_events WHERE associate_id = :a AND event = 'agreement_signed_both' ORDER BY id DESC LIMIT 1", { a: id })).message).toContain('signed by both parties');
    expect((await db.queryOne("SELECT message FROM associate_events WHERE associate_id = :a AND event = 'status_changed' ORDER BY id DESC LIMIT 1", { a: id })).message).toContain('your account is now active');
    profile = (await p.get('/associate/profile')).text;
    expect(profile).toContain('data-agreement-final');
    expect(profile).toContain('Download my agreement (signed by both)');
    expect((await p.get('/associate/clients')).text).not.toContain('data-code-not-active');

    // Staff still see every copy, the final one marked ACTIVE.
    page = (await s.get(`/associates/${id}`)).text;
    expect(page).toContain('Signed by both parties</td>');
    expect(page).toContain('<span class="active-tag">ACTIVE</span> Final copy');
    expect(page).toContain('Replaced by their signed copy');
  });

  // D-476 (owner 4 Dec 2026: "rename it, yes 1 and 2"): a later agreement round, replacing the copy signed by both, the renamed card.
  // Owner 5 Dec 2026 (mockup approved): the ACTIVE copy on top, then every other copy newest first, whatever its kind.
  test('the ACTIVE copy is on top and the rest newest first', async () => {
    const a0 = await invited();
    const id = Number(a0.id);
    await completeAssociateKyc(id);
    await db.execute("DELETE FROM associate_documents WHERE associate_id = :a AND kind = 'agreement'", { a: id });
    await db.execute("UPDATE associate_documents SET reference = 'Z1234567', id_doc_type = 'passport' WHERE associate_id = :a AND kind = 'identity'", { a: id });
    const file = async (name) => Number((await db.execute("INSERT INTO file_store (file_origin, server_path, uuid_filename, original_filename, file_size_bytes, mime_type) VALUES ('RECEIVED', '/tmp/none.pdf', :u, :n, 10, 'application/pdf')",
      { u: `d5dec-${crypto.randomBytes(5).toString('hex')}.pdf`, n: name })).insertId);
    const s = await staff();
    let page = (await s.get(`/associates/${id}`)).text;
    await generate(s, id, csrfOf(page));
    const docId = Number((await db.queryOne('SELECT id FROM associate_agreement_documents WHERE associate_id = :a ORDER BY id DESC LIMIT 1', { a: id })).id);
    page = (await s.get(`/associates/${id}`)).text;
    await s.post(`/associates/${id}/agreement-documents/${docId}/make-available`).type('form').send({ _csrf: csrfOf(page) });
    await associateDocumentRepository.add(id, 'agreement', await file('signed.pdf'), null, null, true, null);
    expect(await associateKyc.countersign(await associateRepository.find(id), await file('signed-by-both.pdf'), md)).toBeNull();
    // Everything so far happened yesterday; a new copy is generated today.
    await db.execute('UPDATE associate_agreement_documents SET generated_at = generated_at - INTERVAL 1 DAY WHERE associate_id = :a', { a: id });
    await db.execute('UPDATE associate_documents SET created_at = created_at - INTERVAL 1 DAY WHERE associate_id = :a', { a: id });
    await db.execute('UPDATE associate_agreement_finals SET uploaded_at = uploaded_at - INTERVAL 1 DAY WHERE associate_id = :a', { a: id });
    page = (await s.get(`/associates/${id}`)).text;
    await generate(s, id, csrfOf(page));

    const { rows } = await require('../../src/services/associateAgreementCopies').forStaff(await associateRepository.find(id), await associateDocumentRepository.forAssociate(id));
    expect([rows[0].active, rows[0].copy]).toEqual([true, 'Signed by both parties']);
    expect([rows[1].copy.startsWith('Generated — '), rows[1].status]).toEqual([true, 'Not made available']); // the new copy is row 2
    expect(rows[1].make_available).not.toBeNull();
    const rest = rows.slice(1).map((r) => r.at);
    expect(rest).toEqual([...rest].sort((x, y) => y - x)); // newest first after the ACTIVE copy
    expect(rows.filter((r) => r.active).length).toBe(1);
  });

  test('a later agreement round and replacing the copy signed by both', async () => {
    let a = await invited();
    const id = Number(a.id);
    await completeAssociateKyc(id);
    await db.execute("DELETE FROM associate_documents WHERE associate_id = :a AND kind = 'agreement'", { a: id });
    await db.execute("UPDATE associate_documents SET reference = 'Z1234567', id_doc_type = 'passport' WHERE associate_id = :a AND kind = 'identity'", { a: id });
    const file = async (name) => Number((await db.execute("INSERT INTO file_store (file_origin, server_path, uuid_filename, original_filename, file_size_bytes, mime_type) VALUES ('RECEIVED', '/tmp/none.pdf', :u, :n, 10, 'application/pdf')",
      { u: `d476-${crypto.randomBytes(5).toString('hex')}.pdf`, n: name })).insertId);
    const s = await staff();
    const makeRound = async () => {
      let page = (await s.get(`/associates/${id}`)).text;
      await generate(s, id, csrfOf(page));
      const docId = Number((await db.queryOne('SELECT id FROM associate_agreement_documents WHERE associate_id = :a ORDER BY id DESC LIMIT 1', { a: id })).id);
      page = (await s.get(`/associates/${id}`)).text;
      await s.post(`/associates/${id}/agreement-documents/${docId}/make-available`).type('form').send({ _csrf: csrfOf(page) });
      expect((await associateKyc.agreementStatus(await associateRepository.find(id))).status).toBe('to_sign');
      await associateDocumentRepository.add(id, 'agreement', await file('signed.pdf'), null, null, true, null);
    };
    await makeRound();
    expect(await associateKyc.countersign(await associateRepository.find(id), await file('signed-by-both-1.pdf'), md)).toBeNull();
    expect((await associateRepository.find(id)).status).toBe('active');

    // Yes 2: a later agreement starts a new round; he stays Active and payouts are not blocked.
    let page = (await s.get(`/associates/${id}`)).text;
    await generate(s, id, csrfOf(page));
    const docId = Number((await db.queryOne('SELECT id FROM associate_agreement_documents WHERE associate_id = :a ORDER BY id DESC LIMIT 1', { a: id })).id);
    page = (await s.get(`/associates/${id}`)).text;
    await s.post(`/associates/${id}/agreement-documents/${docId}/make-available`).type('form').send({ _csrf: csrfOf(page) });
    a = await associateRepository.find(id);
    expect((await associateKyc.agreementStatus(a)).status).toBe('to_sign');
    expect(a.status).toBe('active');
    expect(await associateKyc.missingForActive(a)).toEqual([]);
    expect(await associateKyc.missingForPayout(a)).not.toContain('Signed agreement');
    page = (await s.get(`/associates/${id}`)).text;
    expect(page).toContain('data-agreement-round');
    expect(page).toContain('Current agreement — a later one is being signed');
    const p = await portal(a);
    const profile = (await p.get('/associate/profile')).text;
    expect(profile).toContain('href="/associate/agreement/to-sign"');
    expect(profile).toContain('data-agreement-current');
    await associateDocumentRepository.add(id, 'agreement', await file('signed-2.pdf'), null, null, true, null);
    expect((await associateKyc.agreementStatus(await associateRepository.find(id))).status).toBe('pending');
    const second = await file('signed-by-both-2.pdf');
    expect(await associateKyc.countersign(await associateRepository.find(id), second, md)).toBeNull();
    a = await associateRepository.find(id);
    expect((await associateKyc.agreementStatus(a)).status).toBe('accepted');
    expect(Number(a.agreement_file_id)).toBe(second);
    expect(Number((await db.queryOne('SELECT COUNT(*) AS n FROM associate_agreement_finals WHERE associate_id = :a', { a: id })).n)).toBe(2);

    // Yes 1: the MD / ED replace a wrong copy signed by both (real upload); the old one is kept with the reason.
    page = (await s.get(`/associates/${id}`)).text;
    expect(page).toContain('data-agreement-replace');
    expect(await associateKyc.replaceFinal(a, await file('x.pdf'), 'short', md)).toBe('Say why the copy is replaced (10 to 300 characters).');
    const up = await s.post(`/associates/${id}/agreement-signed-by-both/replace`).field('_csrf', csrfOf(page)).field('reason', 'The scan missed page 7 of the agreement')
      .attach('document', Buffer.from('%PDF-1.4 replacement'), { filename: 'signed-by-both-3.pdf', contentType: 'application/pdf' });
    expect(up.status).toBe(302);
    expect(Number((await associateRepository.find(id)).agreement_file_id)).not.toBe(second);
    expect((await db.queryOne('SELECT replaced_reason FROM associate_agreement_finals WHERE associate_id = :a AND file_id = :f', { a: id, f: second })).replaced_reason).toBe('The scan missed page 7 of the agreement');
    expect((await db.queryOne("SELECT action_type FROM audit_log WHERE entity_id = :a AND action_type LIKE 'ASSOCIATE_AGREEMENT_%' ORDER BY id DESC LIMIT 1", { a: id })).action_type).toBe('ASSOCIATE_AGREEMENT_FINAL_REPLACED');
    expect((await db.queryOne("SELECT message FROM associate_events WHERE associate_id = :a AND event = 'agreement_signed_both' ORDER BY id DESC LIMIT 1", { a: id })).message).toContain('We replaced your copy');
    page = (await s.get(`/associates/${id}`)).text;
    expect(page).toContain('Earlier agreement');
    expect(page).toContain('The scan missed page 7 of the agreement');
    // Rename it: the agreements-register card on the associate page.
    expect(page).toContain('Other agreements (e.g. NDA)');
    expect(page).toContain('data-other-agreements-help');
    // D-488: his associate agreement is not on that card (only other agreements); the register keeps it, with the renewal note.
    const card = page.slice(page.indexOf('data-other-agreements-help'));
    expect(card).not.toContain('Commission Structure and Associate Agreement');
    expect(card).toContain('No other agreement on record.');
    const agr = require('../../src/repositories/agreementRepository');
    const row = (await agr.all()).find((r) => r.key === `associate:${id}`);
    expect(agr.expiresText(row)).toMatch(/^Renews every 12 months · current period ends /);
  });

  test('the portal says what he must add for his agreement', async () => {
    // Owner 4 Dec 2026: the associate is told in his portal what the agreement still needs from him.
    let a = await invited();
    await db.execute('UPDATE associates SET address = NULL WHERE id = :id', { id: Number(a.id) });
    a = await associateRepository.find(Number(a.id));
    expect(await require('../../src/services/associateAgreementFill').associateToDo(a)).toEqual([
      'Your full address (house / flat no., street, city, postal code, country) — add it under Contact and tax details on this page.',
      'Your ID proof — upload it in the Documents tab (choose "ID document" or "Aadhaar card").']);
    const p = await portal(a);
    let page = (await p.get('/associate/profile')).text;
    expect(page).toContain('data-agreement-todo');
    expect(page).toContain('Needed for your agreement — please add:');
    expect(page).toContain('data-address-needed');
    await db.execute("UPDATE associates SET address = 'Demo Strasse 2, 10115 Berlin, Germany' WHERE id = :id", { id: Number(a.id) });
    const f = (await db.execute("INSERT INTO file_store (file_origin, server_path, uuid_filename, original_filename, file_size_bytes, mime_type) VALUES ('RECEIVED', '/tmp/none.pdf', :u, 'id.pdf', 10, 'application/pdf')",
      { u: `td-${crypto.randomBytes(4).toString('hex')}.pdf` })).insertId;
    await db.execute("INSERT INTO associate_documents (associate_id, kind, file_id, uploaded_by_associate, status, reference, id_doc_type) VALUES (:a, 'identity', :f, 1, 'received', 'Z1234567', 'passport')", { a: Number(a.id), f });
    page = (await p.get('/associate/profile')).text;
    expect(page).not.toContain('data-agreement-todo');
    expect(page).not.toContain('data-address-needed');
  });
});
