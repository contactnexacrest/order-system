'use strict';

/**
 * D-458 (owner 4 Dec 2026): an associate removes his own upload while it is still Pending; once NexaCrest has accepted or
 * rejected it, or NexaCrest uploaded it, it stays. The file is kept and the Audit Log records the removal.
 * PHP twin: AssociateDocumentRemoveD458Test.php.
 */
const bcrypt = require('bcrypt');
const crypto = require('crypto');
const request = require('supertest');
const app = require('../../src/server');
const db = require('../../src/config/db');
const associateRepository = require('../../src/repositories/associateRepository');
const associateDocumentRepository = require('../../src/repositories/associateDocumentRepository');
const associateCodeService = require('../../src/services/associateCodeService');
const associateKyc = require('../../src/services/associateKyc');
const associatePortalService = require('../../src/services/associatePortalService');

describe('D-458 an associate removes his own Pending document', () => {
  const PASSWORD = 'D458Assoc12345';
  const csrfOf = (html) => html.match(/name="_csrf"\s+value="([^"]+)"/)[1];
  let staffId;

  afterAll(async () => {
    await db.pool.end();
  });

  beforeEach(async () => {
    const role = await db.queryOne("SELECT id FROM roles WHERE name = 'Admin'");
    staffId = (await db.execute(
      `INSERT INTO users (name, email, phone, password_hash, role_id, is_active, force_password_change, two_fa_enabled, is_super_admin)
       VALUES ('Jest D458 User', :email, NULL, :hash, :r, 1, 0, 0, 0)`,
      { email: `jest-d458-${crypto.randomBytes(4).toString('hex')}@email.com`, hash: await bcrypt.hash('x', 4), r: role.id },
    )).insertId;
  });

  async function associate(basedIn) {
    const id = await associateRepository.create({ name: `D458 Associate ${crypto.randomBytes(3).toString('hex')}`, based_in: basedIn, currency_code: basedIn === 'india' ? 'INR' : 'USD',
      email: `d458-${crypto.randomBytes(4).toString('hex')}@email.com`, status: 'active', portal_enabled: 1 }, staffId);
    await db.execute('UPDATE associates SET portal_enabled = 1 WHERE id = :id', { id });
    await associateCodeService.issue(id, `R${crypto.randomBytes(3).toString('hex').toUpperCase()}`);
    return associateRepository.find(id);
  }

  async function doc(associateId, kind, byAssociate) {
    const f = (await db.execute("INSERT INTO file_store (file_origin, server_path, uuid_filename, original_filename, file_size_bytes, mime_type) VALUES ('RECEIVED', '/tmp/none.pdf', :u, 'x.pdf', 10, 'application/pdf')",
      { u: `rm-${crypto.randomBytes(5).toString('hex')}.pdf` })).insertId;
    return associateDocumentRepository.add(associateId, kind, f, null, null, byAssociate, byAssociate ? null : staffId);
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

  test('only his own upload, only while it is Pending; kept and audited', async () => {
    const a = await associate('abroad');
    const id = Number(a.id);
    const pending = Number(await doc(id, 'address', true));
    const checked = Number(await doc(id, 'bank_proof', true));
    const ours = Number(await doc(id, 'agreement', false));
    const other = await associate('india');
    const notHis = Number(await doc(Number(other.id), 'address', true));
    expect(await associateKyc.review(a, checked, 'accept', '', staffId)).toBeNull();

    const p = await portal(a);
    const page = (await p.get('/associate/profile')).text;
    expect(page).toContain(`action="/associate/documents/${pending}/remove"`);
    expect(page).not.toContain(`/associate/documents/${checked}/remove`); // accepted: stays
    expect(page).not.toContain(`/associate/documents/${ours}/remove`); // uploaded by NexaCrest: stays
    expect(page).toContain('data-confirm="Remove this Address proof?');
    const csrf = csrfOf(page);

    for (const refused of [checked, ours, notHis]) {
      await p.post(`/associate/documents/${refused}/remove`).type('form').send({ _csrf: csrf });
    }
    expect((await associateDocumentRepository.find(notHis)).status).toBe('received');
    expect((await associateDocumentRepository.find(checked)).status).toBe('accepted');
    expect((await associateDocumentRepository.find(ours)).status).toBe('received');

    const res = await p.post(`/associate/documents/${pending}/remove`).type('form').send({ _csrf: csrf });
    expect(res.status).toBe(302);
    const row = await associateDocumentRepository.find(pending);
    expect(row.status).toBe('removed'); // the row and its file are kept
    expect(row.removed_at).not.toBeNull();
    expect((await associateDocumentRepository.forAssociate(id)).map((d) => Number(d.id))).not.toContain(pending);
    const audit = await db.queryOne("SELECT new_value, reason FROM audit_log WHERE action_type = 'ASSOCIATE_DOCUMENT_REMOVED' AND entity_id = :d", { d: pending });
    expect(audit.new_value).toBe('removed');
    expect(audit.reason).toContain('Address proof');
    expect(await associateKyc.review(await associateRepository.find(id), pending, 'accept', '', staffId)).toBe('Document not found.');
    expect((await p.get(`/associate/documents/${pending}`)).status).toBe(404);
  });

  test('staff correct a document number, but not bank or payment papers', async () => {
    // Owner 4 Dec 2026: e.g. an ID uploaded without its number, which the agreement needs.
    const fill = require('../../src/services/associateAgreementFill');
    const a = await associate('abroad');
    const id = Number(a.id);
    const idDoc = Number(await doc(id, 'identity', true));
    const bank = Number(await doc(id, 'bank_proof', true));
    expect(await fill.idDocument(id)).toBe('ID document — copy provided, number not available'); // D-502: on file without a number
    expect(await fill.hasIdUpload(id)).toBe(true); // owner 4 Dec 2026: uploaded without a number
    expect((await fill.associateToDo(a)).filter((t) => t.includes('ID proof'))).toEqual([]); // not asked again — NexaCrest adds the number
    expect(await associateKyc.correctReference(a, idDoc, 'Z1234567', '', staffId)).toMatch(/^Choose the type of ID document/);
    expect(await associateKyc.correctReference(a, idDoc, 'z1234567', 'passport', staffId)).toBeNull();
    expect(await fill.idDocument(id)).toBe('Passport — Z1234567');
    expect(await associateKyc.correctReference(a, idDoc, 'Z1234567', 'passport', staffId)).toBe('Nothing changed.');
    expect(await associateKyc.correctReference(a, bank, '1234', '', staffId)).toBe('The number of a bank or payment document cannot be changed here.');
    const audit = await db.queryOne("SELECT old_value, new_value FROM audit_log WHERE action_type = 'ASSOCIATE_DOCUMENT_REFERENCE_CHANGED' AND entity_id = :d", { d: idDoc });
    expect([String(audit.old_value || ''), audit.new_value]).toEqual(['', 'passport Z1234567']);

    await db.execute('UPDATE users SET is_super_admin = 1, password_hash = :h WHERE id = :id', { h: await bcrypt.hash('JestD458!12345', 4), id: staffId });
    const agent = request.agent(app);
    const email = (await db.queryOne('SELECT email FROM users WHERE id = :id', { id: staffId })).email;
    const loginCsrf = csrfOf((await agent.get('/login')).text);
    await agent.post('/login').type('form').send({ _csrf: loginCsrf, email, password: 'JestD458!12345' });
    const page = (await agent.get(`/associates/${id}`)).text;
    expect(page).toContain(`action="/associates/${id}/documents/${idDoc}/reference"`);
    expect(page).not.toContain(`/documents/${bank}/reference`);
    const res = await agent.post(`/associates/${id}/documents/${idDoc}/reference`).type('form').send({ _csrf: csrfOf(page), reference: 'AB-12/345', id_doc_type: 'national_id' });
    expect(res.status).toBe(302);
    expect(await fill.idDocument(id)).toBe('National ID card — AB-12/345');
  });
});
