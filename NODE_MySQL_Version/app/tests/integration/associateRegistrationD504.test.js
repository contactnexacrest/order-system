'use strict';

const crypto = require('crypto');
const request = require('supertest');
const bcrypt = require('bcrypt');
const app = require('../../src/server');
const db = require('../../src/config/db');
const associateRepository = require('../../src/repositories/associateRepository');
const associateDocumentRepository = require('../../src/repositories/associateDocumentRepository');
const associatePortalService = require('../../src/services/associatePortalService');
const associateKyc = require('../../src/services/associateKyc');
const portalView = require('../../src/services/associatePortalView');

/**
 * Port of AssociateRegistrationD504Test.php, plus the real upload (Node can send files through supertest).
 * D-504 (owner 5 Dec 2026: light start, "A"; "at the time of registration only we should ask for ID and address proof";
 * registration mockups approved): to start = his address, (India) his PAN, ID proof and address proof — then the
 * agreement; video KYC, PAN card, GST certificate and bank proof are needed only before his first payout.
 */
describe('D-504 associate registration (light start)', () => {
  const PASSWORD = 'D504Portal1234';
  const csrfOf = (html) => html.match(/name="_csrf"\s+value="([^"]+)"/)[1];
  const PDF = Buffer.from('%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n');
  let staffId;

  afterAll(async () => {
    await db.pool.end();
  });

  beforeAll(async () => {
    const role = await db.queryOne("SELECT id FROM roles WHERE name = 'Admin'");
    staffId = (await db.execute(
      `INSERT INTO users (name, email, phone, password_hash, role_id, is_active, force_password_change, two_fa_enabled)
       VALUES ('Jest D504 Staff', :email, NULL, :hash, :r, 1, 0, 0)`,
      { email: `jest-d504-${crypto.randomBytes(4).toString('hex')}@nexacrest.test`, hash: await bcrypt.hash('x', 4), r: role.id }
    )).insertId;
  });

  async function invited(basedIn = 'india') {
    const id = await associateRepository.create({ name: `D504 Assoc ${crypto.randomBytes(3).toString('hex')}`, based_in: basedIn, currency_code: 'INR',
      country: basedIn === 'india' ? 'India' : 'Netherlands', email: `d504-${crypto.randomBytes(4).toString('hex')}@assoc.test`, phone: '+91-0000000000', status: 'invited' }, staffId);
    await db.execute('UPDATE associates SET portal_enabled = 1 WHERE id = :id', { id });
    return associateRepository.find(id);
  }

  async function portal(a) {
    const agent = request.agent(app);
    const token = await associatePortalService.issueToken(Number(a.id), 'set_password', 60);
    const csrf = csrfOf((await agent.get(`/associate/set-password/${token}`)).text);
    await agent.post(`/associate/set-password/${token}`).type('form').send({ _csrf: csrf, new_password: PASSWORD, confirm_password: PASSWORD });
    const loginCsrf = csrfOf((await agent.get('/associate/login')).text);
    await agent.post('/associate/login').type('form').send({ _csrf: loginCsrf, email: a.email, password: PASSWORD });
    const codePage = (await agent.get('/associate/login/code')).text;
    const code = codePage.match(/your login code is (\d{6})/)[1];
    await agent.post('/associate/login/code').type('form').send({ _csrf: csrfOf(codePage), code });
    return agent;
  }

  test('a new associate lands on "Finish your registration" and sends his details, ID proof and address proof', async () => {
    const a = await invited();
    const agent = await portal(a);
    const home = await agent.get('/associate');
    expect([home.status, home.headers.location]).toEqual([302, '/associate/registration']);
    const page = (await agent.get('/associate/registration')).text;
    for (const needle of ['<h1>Finish your registration</h1>', 'name="phone"', 'name="address"', 'name="pan"', 'name="gstin"', 'name="id_kind"', 'name="id_doc_type"',
      'name="id_reference"', 'name="id_file"', 'name="address_file"', 'data-required-unless-ticked="id_shows_address"', 'name="id_shows_address"',
      'Send for checking', 'Save and finish later', 'formnovalidate', 'before your first payment']) {
      expect([needle, page.includes(needle)]).toEqual([needle, true]);
    }
    // Send for checking without the proofs: refused.
    let r = await agent.post('/associate/registration').field('_csrf', csrfOf(page)).field('phone', '+91-0000000000').field('address', '12 Demo Street, City 000000, India').field('pan', 'abcde1234f');
    expect(r.headers.location).toBe('/associate/registration');
    expect((await agent.get('/associate/registration')).text).toContain('Upload your ID proof.');
    // With an Aadhaar card that also shows his address.
    const page2 = (await agent.get('/associate/registration')).text;
    r = await agent.post('/associate/registration').field('_csrf', csrfOf(page2)).field('phone', '+91-0000000000').field('address', '12 Demo Street, City 000000, India')
      .field('pan', 'abcde1234f').field('id_kind', 'aadhaar').field('id_reference', '1234').field('id_shows_address', '1')
      .attach('id_file', PDF, { filename: 'aadhaar.pdf', contentType: 'application/pdf' });
    expect(r.headers.location).toBe('/associate');
    const docs = await associateDocumentRepository.forAssociate(Number(a.id));
    expect(docs.map((d) => [d.kind, d.status, d.reference || null]).sort()).toEqual([['aadhaar', 'received', 'XXXX XXXX 1234'], ['address', 'received', null]]);
    expect(Number(docs[0].file_id)).toBe(Number(docs[1].file_id)); // the same file serves as both proofs
    const after = await associateRepository.find(Number(a.id));
    expect([after.address, after.pan]).toEqual(['12 Demo Street, City 000000, India', 'ABCDE1234F']);
    expect(await associateKyc.needsRegistration(after)).toBe(false);
    expect((await agent.get('/associate')).status).toBe(200); // no more redirect
    const audit = await db.queryOne("SELECT COUNT(*) AS n FROM audit_log WHERE action_type = 'ASSOCIATE_REGISTRATION_SENT' AND entity_id = :id", { id: Number(a.id) });
    expect(Number(audit.n)).toBe(1);
  });

  test('abroad: Tax ID, an ID document with its type, a separate address proof; "Look around first" skips the page', async () => {
    const a = await invited('abroad');
    const agent = await portal(a);
    const page = (await agent.get('/associate/registration')).text;
    expect(page).toContain('name="tax_id"');
    expect(page).not.toContain('name="pan"');
    expect(page).not.toContain('name="id_kind"');
    const r = await agent.post('/associate/registration').field('_csrf', csrfOf(page)).field('phone', '+31-0000000000').field('address', '1 Demo Straat, 1000 AA City, Netherlands')
      .field('tax_id', 'NL123456789B01').field('id_doc_type', 'national_id').field('id_reference', 'n.123#45')
      .attach('id_file', PDF, { filename: 'id.pdf', contentType: 'application/pdf' }).attach('address_file', PDF, { filename: 'bill.pdf', contentType: 'application/pdf' });
    expect(r.headers.location).toBe('/associate');
    const docs = await associateDocumentRepository.forAssociate(Number(a.id));
    expect(docs.map((d) => [d.kind, d.reference || null, d.id_doc_type || null]).sort()).toEqual([['address', null, null], ['identity', 'N.123#45', 'national_id']]);
    expect((await associateRepository.find(Number(a.id))).tax_id).toBe('NL123456789B01');

    const b = await invited();
    const agentB = await portal(b);
    expect((await agentB.get('/associate')).status).toBe(302);
    await agentB.get('/associate/registration?later=1');
    const homeB = await agentB.get('/associate');
    expect(homeB.status).toBe(200);
    expect(homeB.text).toContain('Finish your registration'); // the to-do on Home
  });

  test('the agreement waits only for the start items, payouts for the rest', async () => {
    const a = await invited();
    const id = Number(a.id);
    await db.execute("UPDATE associates SET address = '12 Demo Street, City 000000, India', pan = 'ABCDE1234F' WHERE id = :id", { id });
    const addDoc = async (kind, ref = null) => {
      const f = await db.execute("INSERT INTO file_store (file_origin, server_path, uuid_filename, original_filename, file_size_bytes, mime_type) VALUES ('RECEIVED', '/tmp/none.pdf', :u, 'p.pdf', 10, 'application/pdf')",
        { u: `d504-${crypto.randomBytes(5).toString('hex')}.pdf` });
      await associateDocumentRepository.add(id, kind, Number(f.insertId), null, ref, true, null);
      await db.execute("UPDATE associate_documents SET status = 'accepted' WHERE associate_id = :id AND kind = :k", { id, k: kind });
    };
    await addDoc('aadhaar', 'XXXX XXXX 1234');
    expect(await associateKyc.missingToStart(await associateRepository.find(id))).toEqual(['Address proof']);
    await addDoc('address');
    const a2 = await associateRepository.find(id);
    expect(await associateKyc.missingToStart(a2)).toEqual([]);
    expect(await associateKyc.complete(a2)).toBe(true);
    expect(await associateKyc.missingBeforePayout(a2)).toEqual(['PAN card', associateKyc.VIDEO_LABEL]);
    expect(await associateKyc.missingForPayout(a2)).toEqual(expect.arrayContaining([associateKyc.VIDEO_LABEL, 'PAN card']));
    expect(await associateKyc.missingForActive(a2)).toEqual([associateKyc.AGREEMENT_LABEL]);
    const steps = await portalView.steps(a2);
    expect(steps.items.map((i) => i.key)).toEqual(['details', 'documents', 'agreement', 'payout']);
    expect(steps.items.map((i) => i.done)).toEqual([true, true, false, false]);
    expect(steps.items[3].detail).toContain('video KYC');
  });
});
