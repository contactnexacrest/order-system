'use strict';

/**
 * D-475 (owner 4 Dec 2026: "approve agreement mockups, active after both sign, sign every page"; mockups
 * docs/mockups/2026-12-04-agreement-flow 1–3): every copy of an associate's agreement in one list for staff —
 * the generated copies, his signed uploads and the copy signed by both — with which one is ACTIVE and whether he
 * can see it, and the five-step bar. The agreement wording does not change. PHP twin: Services/AssociateAgreementCopies.php.
 */
const db = require('../config/db');
const dates = require('../helpers/dates');

async function generated(associateId) {
  return db.query(`SELECT d.*, u.name AS by_name FROM associate_agreement_documents d LEFT JOIN users u ON u.id = d.generated_by
    WHERE d.associate_id = :a ORDER BY d.id DESC`, { a: Number(associateId) });
}

async function final(a) {
  if (!a.agreement_file_id) return null;
  const row = await db.queryOne('SELECT f.id, f.uploaded_at, u.name AS by_name FROM file_store f LEFT JOIN users u ON u.id = f.uploaded_by WHERE f.id = :id', { id: Number(a.agreement_file_id) });
  return row || { id: Number(a.agreement_file_id), uploaded_at: null, by_name: null };
}

async function forStaff(a, documents) {
  const associateKyc = require('./associateKyc');
  const id = Number(a.id);
  const fin = await final(a);
  const gen = await generated(id);
  const uploads = documents.filter((d) => d.kind === 'agreement');
  const status = (await associateKyc.agreementStatus(a, documents)).status;
  const latestUpload = uploads.find((u) => u.status !== 'removed') || null;
  const latestSent = gen.find((g) => g.sent_to_portal_at && g.file_id) || null;
  const d = (v) => (v ? dates.short(String(v).slice(0, 10)) : '—');

  const rows = [];
  if (fin) {
    rows.push({ copy: 'Signed by both parties', number: String((latestSent && latestSent.agreement_no) || (gen[0] && gen[0].agreement_no) || '—'), added: d(fin.uploaded_at), by: String(fin.by_name || '—'),
      status: 'Final copy', active: true, sees: 'yes — his copy to keep', download: `/associates/${id}/agreement`, make_available: null });
  }
  for (const u of uploads) {
    const st = String(u.status);
    const isLatest = latestUpload && Number(u.id) === Number(latestUpload.id);
    rows.push({ copy: 'Signed by him', number: String((latestSent && latestSent.agreement_no) || '—'), added: d(u.created_at), by: String(a.name),
      status: st === 'received' && !isLatest ? 'Replaced by his newer upload' : { received: "Waiting for NexaCrest's signature", accepted: 'Accepted — signed by both uploaded', rejected: `Sent back: ${u.review_reason || ''}`, removed: 'Removed by him' }[st] || st,
      active: !fin && !!isLatest && st === 'received', sees: !fin && isLatest ? 'yes — his upload' : 'hidden from him',
      download: `/associates/${id}/documents/${u.id}`, make_available: null });
  }
  for (const g of gen) {
    const sent = !!g.sent_to_portal_at;
    const isTheSent = latestSent && Number(g.id) === Number(latestSent.id);
    const shownToSign = !!isTheSent && ['to_sign', 'rejected'].includes(status);
    rows.push({ copy: `Generated — ${g.kind === 'addendum' ? 'Addendum, ' : ''}${g.signature === 'wet' ? 'wet ink' : 'seal and signature images'}, ${String(g.file_format).toUpperCase()}`,
      number: String(g.agreement_no), added: d(g.generated_at), by: String(g.by_name || '—'),
      status: sent ? (shownToSign ? `Made available ${d(g.sent_to_portal_at)} — to sign` : (isTheSent ? 'Replaced by his signed copy' : `Made available ${d(g.sent_to_portal_at)} — replaced by a later copy`))
        : (!g.file_id ? 'Downloaded only (no copy kept)' : 'Not made available'),
      active: !fin && !latestUpload && shownToSign,
      sees: shownToSign ? 'yes — to sign' : (sent ? 'hidden from him' : 'never shown'),
      download: g.file_id ? `/associates/${id}/agreement-documents/${g.id}/download` : null,
      make_available: g.file_id && !sent && status !== 'accepted' && status !== 'pending' ? `/associates/${id}/agreement-documents/${g.id}/make-available` : null });
  }

  const state = (done, current) => (done ? 'd' : (current ? 'c' : ''));
  const hasGen = gen.length > 0;
  const hasSent = !!latestSent;
  const hasUpload = !!latestUpload && latestUpload.status !== 'rejected';
  const steps = [
    { label: '1 · Generated', detail: hasGen ? `${d(gen[0].generated_at)} · ${gen[0].by_name || ''}` : 'not yet', state: state(hasGen || !!fin, !hasGen && !fin) },
    { label: '2 · Made available to him', detail: hasSent ? `${d(latestSent.sent_to_portal_at)} · e-mailed` : 'not yet', state: state(hasSent || !!fin, hasGen && !hasSent && !fin) },
    { label: '3 · Signed by him', detail: hasUpload ? `uploaded ${d(latestUpload.created_at)}` : (status === 'rejected' ? 'sent back — waiting for him' : 'waiting for him'), state: state(hasUpload || !!fin, hasSent && !hasUpload && !fin) },
    { label: '4 · Signed by NexaCrest', detail: fin ? `uploaded ${d(fin.uploaded_at)}` : (status === 'pending' ? 'waiting for you — download, sign, upload' : 'after he signs'), state: state(!!fin, status === 'pending' && !fin) },
    { label: '5 · Done', detail: a.status === 'active' ? 'he is Active' : 'he becomes Active', state: state(!!fin && a.status === 'active', false) },
  ];
  return { rows, steps, waiting: status === 'pending' && !fin, upload: latestUpload };
}

module.exports = { generated, final, forStaff };
