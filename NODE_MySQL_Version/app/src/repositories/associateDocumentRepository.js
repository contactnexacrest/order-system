'use strict';

const db = require('../config/db');

/** Port of AssociateDocumentRepository.php — an associate's KYC, tax papers, invoices and NexaCrest's certificates. */
const KINDS = {
  pan: 'PAN card', aadhaar: 'Aadhaar card', identity: 'ID document', bank_proof: 'Bank proof (cancelled cheque / statement)', agreement: 'Signed agreement', address: 'Address proof', gst: 'GST certificate',
  company: 'Company registration', tax_residency: 'Tax residency certificate', form_10f: 'Form 10F',
  no_pe: 'No-PE declaration (no fixed place of business in India)', invoice: 'Commission invoice', form_16a: 'Form 16A (TDS certificate)',
  form_15ca: 'Form 15CA', form_15cb: 'Form 15CB', other: 'Other',
  video_kyc: 'Video KYC recording / screenshots', // D-417 (owner 25 Nov 2026): staff only
};
/** D-417: kinds only staff see — never listed in or downloadable from the associate's portal. */
const STAFF_ONLY_KINDS = ['video_kyc'];
const ASSOCIATE_KINDS = ['pan', 'aadhaar', 'identity', 'bank_proof', 'agreement', 'address', 'gst', 'company', 'tax_residency', 'form_10f', 'no_pe', 'invoice', 'other'];

/** Owner 4 Dec 2026: kinds only for an associate based in India, and only for one based abroad. */
const INDIA_ONLY_KINDS = ['pan', 'aadhaar', 'gst', 'form_16a'];
const ABROAD_ONLY_KINDS = ['tax_residency', 'form_10f', 'no_pe', 'form_15ca', 'form_15cb'];

/** The kinds offered for upload (port of AssociateDocumentRepository::uploadKinds). */
function uploadKinds(basedIn, staff = false) {
  const kinds = staff ? Object.keys(KINDS) : ASSOCIATE_KINDS.filter((k) => k !== 'invoice');
  const drop = basedIn === 'abroad' ? INDIA_ONLY_KINDS : (basedIn === 'india' ? ABROAD_ONLY_KINDS : []);
  return kinds.filter((k) => !drop.includes(k));
}

/** idDocType — D-290: the ID document's type (kind 'identity'). */
async function add(associateId, kind, fileId, payoutId, reference, byAssociate, userId, idDocType = null) {
  const r = await db.execute(
    'INSERT INTO associate_documents (associate_id, kind, payout_id, file_id, reference, uploaded_by_associate, uploaded_by_user, id_doc_type) VALUES (:a, :k, :p, :f, :r, :ba, :u, :t)',
    { a: associateId, k: kind, p: payoutId ?? null, f: fileId, r: reference ?? null, ba: byAssociate ? 1 : 0, u: userId ?? null, t: idDocType ?? null }
  );
  return r.insertId;
}

async function forAssociate(associateId) {
  return db.query(
    `SELECT d.*, f.original_filename, u.name AS reviewed_by_name FROM associate_documents d JOIN file_store f ON f.id = d.file_id
       LEFT JOIN users u ON u.id = d.reviewed_by WHERE d.associate_id = :a ORDER BY d.id DESC`,
    { a: associateId }
  );
}

async function find(id) {
  return db.queryOne(
    'SELECT d.*, f.original_filename, f.server_path, f.mime_type FROM associate_documents d JOIN file_store f ON f.id = d.file_id WHERE d.id = :id',
    { id }
  );
}

async function invoiceForPayout(payoutId) {
  return db.queryOne("SELECT * FROM associate_documents WHERE payout_id = :p AND kind = 'invoice' ORDER BY id DESC LIMIT 1", { p: payoutId });
}

module.exports = { KINDS, ASSOCIATE_KINDS, STAFF_ONLY_KINDS, INDIA_ONLY_KINDS, ABROAD_ONLY_KINDS, uploadKinds, add, forAssociate, find, invoiceForPayout };
