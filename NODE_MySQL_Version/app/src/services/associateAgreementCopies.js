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

/** D-476: every copy signed by both (current, replaced, earlier agreements), newest first. */
async function finals(associateId) {
  return db.query(`SELECT x.*, u.name AS by_name, r.name AS replaced_by_name FROM associate_agreement_finals x
    LEFT JOIN users u ON u.id = x.uploaded_by LEFT JOIN users r ON r.id = x.replaced_by WHERE x.associate_id = :a ORDER BY x.id DESC`, { a: Number(associateId) });
}

async function forStaff(a, documents) {
  const associateKyc = require('./associateKyc');
  const id = Number(a.id);
  const fin = await final(a);
  const fins = await finals(id);
  const gen = await generated(id);
  const uploads = documents.filter((d) => d.kind === 'agreement');
  const st = await associateKyc.agreementStatus(a, documents);
  const status = st.status;
  const round = !!fin && status !== 'accepted'; // D-476: a later agreement is being signed; he stays Active
  const roundDoc = ['pending', 'rejected'].includes(status) ? st.doc : null;
  const latestSent = st.sent;
  const d = (v) => (v ? dates.short(String(v).slice(0, 10)) : '—');
  const ts = (v) => (v ? new Date(v instanceof Date ? v : String(v).replace(' ', 'T')).getTime() || 0 : 0); // for the newest-first order

  const rows = [];
  let listed = false;
  for (const f of fins) {
    const isCurrent = !!fin && Number(f.file_id) === Number(fin.id) && !f.replaced_at;
    listed = listed || isCurrent;
    rows.push({ copy: 'Signed by both parties', number: String(f.agreement_no || '—'), added: d(f.uploaded_at), at: ts(f.uploaded_at), by: String(f.by_name || '—'),
      status: f.replaced_at ? `Replaced ${d(f.replaced_at)} by ${f.replaced_by_name || '—'}: ${f.replaced_reason}` : (isCurrent ? (round ? 'Current agreement — a later one is being signed' : 'Final copy') : 'Earlier agreement'),
      active: isCurrent && !round, sees: isCurrent ? 'yes — their current agreement' : 'hidden from the associate',
      download: isCurrent ? `/associates/${id}/agreement` : `/associates/${id}/agreement-finals/${f.id}/download`, make_available: null });
  }
  if (fin && !listed) { // a copy from before D-476
    rows.push({ copy: 'Signed by both parties', number: String((latestSent && latestSent.agreement_no) || (gen[0] && gen[0].agreement_no) || '—'), added: d(fin.uploaded_at), at: ts(fin.uploaded_at), by: String(fin.by_name || '—'),
      status: round ? 'Current agreement — a later one is being signed' : 'Final copy', active: !round, sees: 'yes — their current agreement', download: `/associates/${id}/agreement`, make_available: null });
  }
  for (const u of uploads) {
    const us = String(u.status);
    const isRound = !!roundDoc && Number(u.id) === Number(roundDoc.id);
    rows.push({ copy: 'Signed by the associate', number: String((latestSent && latestSent.agreement_no) || '—'), added: d(u.created_at), at: ts(u.created_at), by: String(a.name),
      status: us === 'received' && !isRound ? 'Replaced by their newer upload' : ({ received: "Waiting for NexaCrest's signature", accepted: 'Accepted — signed by both uploaded', rejected: `Sent back: ${u.review_reason || ''}` }[us] || us),
      active: isRound && status === 'pending', sees: isRound ? 'yes — their upload' : 'hidden from the associate',
      download: `/associates/${id}/documents/${u.id}`, make_available: null });
  }
  for (const g of gen) {
    const sent = !!g.sent_to_portal_at;
    const isTheSent = !!latestSent && Number(g.id) === Number(latestSent.id);
    const shownToSign = isTheSent && ['to_sign', 'rejected'].includes(status);
    rows.push({ copy: `Generated — ${g.kind === 'addendum' ? 'Addendum, ' : ''}${g.signature === 'wet' ? 'wet ink' : 'seal and signature images'}, ${String(g.file_format).toUpperCase()}`,
      number: String(g.agreement_no), added: d(g.generated_at), at: ts(g.generated_at), by: String(g.by_name || '—'),
      status: sent ? (shownToSign ? `Made available ${d(g.sent_to_portal_at)} — to sign` : (isTheSent ? 'Replaced by their signed copy' : `Made available ${d(g.sent_to_portal_at)} — replaced by a later copy`))
        : (!g.file_id ? 'Downloaded only (no copy kept)' : 'Not made available'),
      active: shownToSign && status === 'to_sign',
      sees: shownToSign ? 'yes — to sign' : (sent ? 'hidden from the associate' : 'never shown'),
      download: g.file_id ? `/associates/${id}/agreement-documents/${g.id}/download` : null,
      make_available: g.file_id && !sent && status !== 'pending' ? `/associates/${id}/agreement-documents/${g.id}/make-available` : null });
  }

  // Owner 5 Dec 2026 ("newly generated document seems buried"): the ACTIVE copy on top, then every other copy
  // newest first, whatever its kind (before: grouped by kind, so a new generated copy sat under older rows).
  rows.sort((x, y) => (Number(!x.active) - Number(!y.active)) || (y.at - x.at));

  // The five steps are for the agreement being signed now (a later round restarts them).
  const stepFinal = round ? null : fin;
  const state = (done, current) => (done ? 'd' : (current ? 'c' : ''));
  const hasGen = gen.length > 0;
  const hasUpload = status === 'pending' || !!stepFinal;
  const steps = [
    { label: '1 · Generated', detail: hasGen ? `${d(gen[0].generated_at)} · ${gen[0].by_name || ''}` : 'not yet', state: state(hasGen || !!stepFinal, !hasGen && !stepFinal) },
    { label: '2 · Made available to the associate', detail: latestSent ? `${d(latestSent.sent_to_portal_at)} · e-mailed` : 'not yet', state: state(!!latestSent || !!stepFinal, hasGen && !latestSent && !stepFinal) },
    { label: '3 · Signed by the associate', detail: status === 'pending' ? `uploaded ${d(roundDoc && roundDoc.created_at)}` : (stepFinal ? 'done' : (status === 'rejected' ? 'sent back — waiting for the associate' : 'waiting for the associate')), state: state(hasUpload, ['to_sign', 'rejected'].includes(status)) },
    { label: '4 · Signed by NexaCrest', detail: stepFinal ? `uploaded ${d(stepFinal.uploaded_at)}` : (status === 'pending' ? 'waiting for you — download, sign, upload' : 'after the associate signs'), state: state(!!stepFinal, status === 'pending') },
    { label: '5 · Done', detail: a.status === 'active' ? 'the associate is Active' : 'the associate becomes Active', state: state(!!stepFinal && a.status === 'active', false) },
  ];
  // D-477: nothing he can sign is shown and no kept copy can be made available — the box says what to do.
  const noneToSend = status !== 'pending' && !rows.some((r) => r.make_available || String(r.sees).startsWith('yes'));
  const notKept = rows.some((r) => !r.download);
  return { rows, steps, waiting: status === 'pending', upload: roundDoc, final: fin, round, none_to_send: noneToSend, not_kept: notKept };
}

module.exports = { generated, final, finals, forStaff };
