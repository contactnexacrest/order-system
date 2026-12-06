'use strict';

const db = require('../config/db');
const associateDocumentRepository = require('../repositories/associateDocumentRepository');
const { short } = require('../helpers/dates');

/**
 * Port of AssociateKyc.php. Owner decisions 4 Nov 2026:
 * - D-251 (A4): every associate document carries its number / reference,
 *   checked per kind; for an Aadhaar card NexaCrest keeps ONLY the last
 *   4 digits ("XXXX XXXX 1234") — a full Aadhaar number is refused.
 * - D-252 (A3): the KYC checklist — the required documents, each Pending /
 *   Accepted / Rejected (reason), reviewed by staff. Commission cannot be
 *   marked paid until every required item is Accepted.
 * Owner decisions 11 Nov 2026 (D-290, points 6 and 7): the ID document's type
 * is chosen (Passport / National ID card / Residence permit / Driving licence),
 * its number is 5–30 letters, digits, dashes, slashes or spaces (PAN and
 * Aadhaar unchanged); ID proof and Address proof are separate required items
 * in India and abroad (the same document may be uploaded under each — two
 * records, app-set file names; no "use the same file" button); an associate
 * accepted before the change has until address_proof_due_on (60 days) before
 * payouts are held for a missing address proof.
 */

/** Per-kind reference rule: [HTML pattern, placeholder, title shown when wrong]. */
const REFERENCE_RULES = {
  pan: ['[A-Za-z]{5}[0-9]{4}[A-Za-z]', 'e.g. ABCDE1234F', 'PAN: 5 letters, 4 digits, 1 letter, e.g. ABCDE1234F'],
  aadhaar: ['[0-9]{4}', 'last 4 digits only, e.g. 1234', 'Aadhaar: enter only the LAST 4 digits — NexaCrest does not keep the full number'],
  identity: ['[^<>]{1,40}', 'e.g. Z1234567, AB-12/345 or N.123#45', 'Document number: up to 40 characters — letters, digits, spaces and signs such as - / . # ( ) are fine (not < or >)'], // D-502
  gst: ['[0-9]{2}[A-Za-z0-9]{13}', 'e.g. 29ABCDE1234F1Z5', 'GSTIN: 15 characters, e.g. 29ABCDE1234F1Z5'],
  video_kyc: ['.{0,0}', 'leave empty — your code is added for you', 'Leave this empty: the code shown below is added for you'],
};
const OTHER_RULE = ['.{0,50}', 'e.g. certificate or account no.', 'Up to 50 characters'];

/** D-290: the ID document's type, chosen by the associate (kind 'identity'). */
const ID_DOC_TYPES = { passport: 'Passport', national_id: 'National ID card', residence_permit: 'Residence permit', driving_licence: 'Driving licence' };
/** D-290: the kinds that are an ID proof; an address proof is kind 'address'. */
const ID_KINDS = ['aadhaar', 'identity'];
const ADDRESS_PROOF_GRACE_DAYS = 60;

/** D-290: "ID proof — <name> — 11 Nov 2026.pdf" / "Address proof — …" (null for the other kinds). */
function appFileName(kind, associateName, uploadedName, date = null) {
  const label = ID_KINDS.includes(kind) ? 'ID proof' : (kind === 'address' ? 'Address proof' : (kind === 'video_kyc' ? 'Video KYC' : null)); // D-417: the call recording
  if (!label) return null;
  const m = String(uploadedName || '').match(/\.([^./\\]+)$/);
  const ext = m ? m[1].toLowerCase() : '';
  const name = String(associateName || '').replace(/[^\p{L}\p{N} .\-]+/gu, ' ').replace(/\s+/g, ' ').trim() || 'Associate';
  return `${label} — ${name} — ${short(date || new Date().toISOString().slice(0, 10))}${ext ? `.${ext}` : ''}`;
}

/** D-290: the ID document type posted with an identity document, or an error: [type, error]. */
function idDocType(kind, posted) {
  if (kind !== 'identity') return [null, null];
  return ID_DOC_TYPES[posted] ? [posted, null] : [null, 'Choose the type of ID document: Passport, National ID card, Residence permit or Driving licence.'];
}

/** D-251 + D-290: the checks of one uploaded document: [reference, ID document type, error]. */
function checkUpload(kind, reference, idType) {
  const [ref, error] = normaliseReference(kind, reference);
  if (error) return [null, null, error];
  const [type, typeError] = idDocType(kind, String(idType ?? '').trim());
  if (typeError) return [null, null, typeError];
  // Owner 4 Dec 2026 (changes D-290): the number may be left empty — NexaCrest adds it from the document ("Add number").
  return [ref, type, null];
}

const STATUS_LABELS = { accepted: 'Accepted', pending: 'Pending — being checked', rejected: 'Rejected', missing: 'Not uploaded yet' };

const len = (s) => [...String(s)].length;

/** The reference to store for a document kind, or an error: [value, error]. Empty stays empty. */
function normaliseReference(kind, reference) {
  const r = String(reference ?? '').trim();
  if (r === '') return [null, null];
  const upper = r.replace(/\s+/g, '').toUpperCase();
  switch (kind) {
    case 'pan':
      return /^[A-Z]{5}[0-9]{4}[A-Z]$/.test(upper) ? [upper, null] : [null, 'The PAN should look like ABCDE1234F (5 letters, 4 digits, 1 letter).'];
    case 'aadhaar': {
      const digits = r.replace(/\D/g, '');
      if (digits.length >= 12) {
        return [null, 'Enter only the last 4 digits of the Aadhaar number — NexaCrest does not keep the full number.'];
      }
      return digits.length === 4 && digits === r.replace(/[\sX]/gi, '') ? [`XXXX XXXX ${digits}`, null] : [null, 'Enter the last 4 digits of the Aadhaar number, e.g. 1234.'];
    }
    case 'identity': {
      // D-502 (owner 5 Dec 2026, confirmed twice; was D-290 5–30 letters, digits, - / and spaces): any letters, digits,
      // spaces and signs, up to 40 characters; only < and > are refused.
      const v = r.replace(/\s+/g, ' ').trim().toUpperCase();
      return [...v].length <= 40 && !/[<>]/.test(v) ? [v, null] : [null, 'The ID document number can be up to 40 characters — letters, digits, spaces and signs such as - / . # ( ) (not < or >).'];
    }
    case 'gst':
      return /^[0-9]{2}[A-Z0-9]{13}$/.test(upper) ? [upper, null] : [null, 'The GSTIN should be 15 characters, e.g. 29ABCDE1234F1Z5.'];
    default:
      return len(r) <= 50 ? [r, null] : [null, 'The document number / reference can be up to 50 characters.'];
  }
}

/**
 * The required KYC items: India — PAN, ID proof (Aadhaar card or an ID document), address proof, bank proof,
 * signed agreement, GST certificate with a GSTIN; abroad — ID proof, address proof, bank proof, signed agreement.
 * D-290: ID proof and address proof are separate items everywhere.
 */
function requiredItems(a) {
  const india = ((a && a.based_in) || 'india') === 'india';
  // D-504 (owner 5 Dec 2026, "A"; changes D-459): stage 'start' = needed before his agreement (ID proof and address proof, at
  // registration); 'payout' = needed before his first payout (PAN card, GST certificate, video KYC — and the bank proof, D-462).
  const items = [india
    ? { key: 'id', label: 'ID proof (Aadhaar card, passport or other ID document)', kinds: ['aadhaar', 'identity'], stage: 'start' }
    : { key: 'id', label: 'ID proof (passport, national ID card, residence permit or driving licence)', kinds: ['identity'], stage: 'start' }];
  items.push({ key: 'address', label: 'Address proof', kinds: ['address'], stage: 'start' });
  if (india) items.push({ key: 'pan', label: 'PAN card', kinds: ['pan'], stage: 'payout' });
  // D-462 (owner 4 Dec 2026): bank proof is not part of KYC — he may give bank details later; payouts wait for it (missingForPayout).
  // D-459 (owner 4 Dec 2026): the signed agreement is no longer a KYC item — it comes after KYC (agreementStatus()).
  if (india && String((a && a.gstin) || '').trim() !== '') {
    items.push({ key: 'gst', label: 'GST certificate', kinds: ['gst'], stage: 'payout' });
  }
  // Owner decision D-417 (25 Nov 2026): a live video call in which the associate shows the ID proof and the
  // address proof clearly. Not a document: staff record that they saw it (date, who, note).
  items.push({ key: 'video', label: VIDEO_LABEL, kinds: [], stage: 'payout' });
  return items;
}

/** The checklist with each item's status (accepted / pending / rejected / missing). */
async function checklist(a, documents = null) {
  const docs = documents || await associateDocumentRepository.forAssociate(Number(a.id));
  return requiredItems(a).map((item) => {
    if (item.key === 'video') { // D-417: a live call recorded by staff; D-456: or a video the associate recorded and uploaded
      const done = !!a.video_kyc_at;
      const own = docs.filter((d) => d.kind === 'video_kyc' && Number(d.uploaded_by_associate || 0) === 1);
      const latest = own[0] || null; // newest first
      const status = done || (latest && latest.status === 'accepted') ? 'accepted' : (!latest ? 'missing' : (latest.status === 'rejected' ? 'rejected' : 'pending'));
      return { ...item, status, status_label: status === 'accepted' ? 'Done' : (status === 'missing' ? 'Not done yet' : null), doc: latest, by_nexacrest: false,
        video: done ? { on: dayOf(a.video_kyc_at), by: a.video_kyc_by != null ? Number(a.video_kyc_by) : null, note: String(a.video_kyc_note || '') } : null };
    }
    const mine = docs.filter((d) => item.kinds.includes(d.kind));
    const accepted = mine.filter((d) => d.status === 'accepted');
    const latest = mine[0] || null; // forAssociate is newest first
    let status;
    let doc = null;
    if (accepted.length) {
      status = 'accepted';
      doc = accepted[0];
    } else if (item.key === 'agreement' && a.agreement_file_id) {
      status = 'accepted';
    } else if (latest) {
      status = latest.status === 'rejected' ? 'rejected' : 'pending';
      doc = latest;
    } else {
      status = 'missing';
    }
    return { ...item, status, doc, by_nexacrest: item.key === 'agreement' && !doc && status === 'accepted' };
  });
}

/** The labels of the required items not yet accepted (empty = KYC complete). */
async function missing(a) {
  return (await checklist(a)).filter((i) => i.status !== 'accepted').map((i) => i.label);
}

/** D-504: the typed details needed to start — his address, and in India his PAN (number, or a PAN card on file). */
const ADDRESS_LABEL = 'Your address';
const PAN_NUMBER_LABEL = 'Your PAN number';

/**
 * D-504 (owner 5 Dec 2026): what is still needed before his agreement can be made available — the start items (ID proof,
 * address proof) not yet accepted, plus his address and (India) his PAN. Empty = he can be sent his agreement.
 */
async function missingToStart(a, documents = null) {
  const out = (await checklist(a, documents)).filter((i) => (i.stage || 'start') === 'start' && i.status !== 'accepted').map((i) => i.label);
  if (String(a.address || '').trim() === '') out.push(ADDRESS_LABEL);
  if ((a.based_in || 'india') === 'india' && String(a.pan || '').trim() === ''
    && !(await require('./associateAgreementFill').hasDocument(Number(a.id), 'pan'))) out.push(PAN_NUMBER_LABEL);
  return out;
}

/**
 * D-504 (owner 5 Dec 2026): true while he has not yet SENT what is needed to start — his address, (India) his PAN, an ID
 * proof and an address proof on file (being checked counts as sent; a rejected or removed one does not). Staff who entered
 * all of it for him make this false, so the registration page never shows. Port of AssociateKyc::needsRegistration.
 */
async function needsRegistration(a) {
  const has = async (kinds) => !!(await db.queryOne(`SELECT 1 AS x FROM associate_documents WHERE associate_id = :a AND kind IN (${kinds.map((k, i) => `:k${i}`).join(', ')}) AND status NOT IN ('rejected', 'removed') LIMIT 1`,
    Object.assign({ a: Number(a.id) }, ...kinds.map((k, i) => ({ [`k${i}`]: k })))));
  const india = (a.based_in || 'india') === 'india';
  return String(a.address || '').trim() === ''
    || (india && String(a.pan || '').trim() === '' && !(await has(['pan'])))
    || !(await has(india ? ['aadhaar', 'identity'] : ['identity']))
    || !(await has(['address']));
}

/** D-504: the before-payout items not yet accepted (PAN card, GST certificate, video KYC). */
async function missingBeforePayout(a, documents = null) {
  return (await checklist(a, documents)).filter((i) => (i.stage || 'start') === 'payout' && i.status !== 'accepted').map((i) => i.label);
}

/** D-290: what holds a payout on `on` — the missing items, except the address proof within address_proof_due_on. */
async function missingForPayout(a, on = null) {
  const day = String(on || new Date().toISOString()).slice(0, 10);
  const due = a.address_proof_due_on ? (a.address_proof_due_on instanceof Date ? a.address_proof_due_on.toISOString() : String(a.address_proof_due_on)).slice(0, 10) : null;
  const grace = due !== null && day <= due;
  const videoDue = a.video_kyc_due_on ? dayOf(a.video_kyc_due_on) : null; // D-417
  const videoGrace = videoDue !== null && day <= videoDue;
  const out = (await checklist(a)).filter((i) => i.status !== 'accepted' && !(grace && i.key === 'address') && !(videoGrace && i.key === 'video')).map((i) => i.label);
  if (!(await hasSignedAgreement(a))) out.push(AGREEMENT_LABEL); // D-459: still needed before any payout, now outside KYC; D-476: an open later round does not stop payouts
  if (!(await bankProofAccepted(a))) out.push(BANK_PROOF_LABEL); // D-462: bank details may come later, but before the first payout
  return out;
}

/** D-462: bank proof is needed before the first payout (not for KYC or Active). */
const BANK_PROOF_LABEL = 'Bank proof (cancelled cheque or bank statement)';

/** D-462: true when an accepted bank proof is on file. */
async function bankProofAccepted(a, documents = null) {
  return (documents || await associateDocumentRepository.forAssociate(Number(a.id))).some((d) => d.kind === 'bank_proof' && d.status === 'accepted');
}

/** D-459: the label of the signed agreement (needed before Active and before any payout). */
const AGREEMENT_LABEL = 'Signed agreement';

/**
 * D-459 (owner 4 Dec 2026): where the associate's agreement stands, after KYC — accepted / pending / rejected /
 * to_sign (sent to his portal) / not_sent. Port of AssociateKyc::agreementStatus.
 */
async function agreementStatus(a, documents = null) {
  const all = documents || await associateDocumentRepository.forAssociate(Number(a.id));
  const docs = all.filter((d) => d.kind === 'agreement');
  const sent = await agreementSent(Number(a.id));
  const signed = await hasSignedAgreement(a, all);
  // D-476: a copy made available after his current copy signed by both opens a new round (an Addendum or a renewal);
  // he stays Active and keeps his earlier copy until both have signed the new one.
  if (sent && (!signed || await laterRoundOpen(a, sent))) {
    const round = docs.filter((d) => d.status !== 'accepted' && String(d.created_at || '') >= String(sent.sent_to_portal_at));
    const latest = round[0] || null;
    if (!latest) return { status: 'to_sign', doc: null, sent, signed };
    if (latest.status !== 'accepted') return { status: latest.status === 'rejected' ? 'rejected' : 'pending', doc: latest, sent, signed };
  }
  if (signed) {
    const accepted = docs.filter((d) => d.status === 'accepted');
    return { status: 'accepted', doc: accepted[0] || null, sent, signed: true };
  }
  const latest = docs[0] || null;
  if (latest) return { status: latest.status === 'rejected' ? 'rejected' : 'pending', doc: latest, sent, signed: false };
  return { status: sent ? 'to_sign' : 'not_sent', doc: null, sent, signed: false };
}

/** D-476: true once an agreement has ever been signed by both parties (or a signed copy was accepted before D-475). */
async function hasSignedAgreement(a, documents = null) {
  if (a.agreement_file_id) return true;
  return (documents || await associateDocumentRepository.forAssociate(Number(a.id))).some((d) => d.kind === 'agreement' && d.status === 'accepted');
}

/**
 * D-476: true when the copy made available now is a later agreement than the one he and NexaCrest last signed: each copy
 * signed by both remembers the copy it closes; a copy from before D-476 is compared by time.
 */
async function laterRoundOpen(a, sent) {
  const row = await db.queryOne('SELECT agreement_document_id FROM associate_agreement_finals WHERE associate_id = :a AND agreement_document_id IS NOT NULL ORDER BY id DESC LIMIT 1', { a: Number(a.id) });
  if (row) return Number(sent.id) > Number(row.agreement_document_id);
  const finalAt = await finalUploadedAt(a);
  return finalAt !== '' && String(sent.sent_to_portal_at) > finalAt;
}

/** D-476: when the current copy signed by both was uploaded ('' when unknown). */
async function finalUploadedAt(a) {
  if (!a.agreement_file_id) return '';
  let row = await db.queryOne('SELECT uploaded_at FROM associate_agreement_finals WHERE associate_id = :a AND file_id = :f ORDER BY id DESC LIMIT 1', { a: Number(a.id), f: Number(a.agreement_file_id) });
  if (!row) row = await db.queryOne('SELECT uploaded_at FROM file_store WHERE id = :f', { f: Number(a.agreement_file_id) });
  return row ? String(row.uploaded_at) : '';
}

/** D-459: the latest agreement NexaCrest sent to his portal, or null. */
async function agreementSent(associateId) {
  return (await db.queryOne('SELECT * FROM associate_agreement_documents WHERE associate_id = :a AND sent_to_portal_at IS NOT NULL AND file_id IS NOT NULL ORDER BY id DESC LIMIT 1',
    { a: associateId })) || null;
}

// D-475: 'pending' = he signed, NexaCrest has not signed yet; 'accepted' = signed by both parties.
const AGREEMENT_STATUS_LABELS = { accepted: 'Signed by both parties', pending: 'Signed by you — waiting for NexaCrest', rejected: 'Signed copy not accepted — please upload it again',
  to_sign: 'Ready to sign — download it, sign it and upload the signed copy', not_sent: 'Not sent yet — NexaCrest sends it once your ID proof and address proof are accepted' };

/** D-459: true when every KYC item is accepted (no grace). */
async function complete(a) { // D-459, D-504: the start items are in — the agreement can then be sent
  return (await missingToStart(a)).length === 0;
}

/** D-459: what still stands between an Invited associate and Active (KYC, verified bank, accepted signed agreement). */
async function missingForActive(a) {
  const out = await missingToStart(a); // D-462: bank details, D-504: video KYC, PAN card and GST certificate are not needed to become Active
  if (!(await hasSignedAgreement(a))) out.push(AGREEMENT_LABEL); // D-476: an Active associate in a later round stays Active
  return out;
}

/**
 * D-459: once his signed agreement is accepted — with KYC complete and bank details verified — an Invited associate
 * becomes Active by himself; he can invite clients and he is told so. Returns true when he was made Active now.
 */
async function activateIfReady(associateId, userId) {
  const associateRepository = require('../repositories/associateRepository');
  const a = await associateRepository.find(Number(associateId));
  if (!a || a.status !== 'invited' || (await missingForActive(a)).length) return false;
  const reason = 'Agreement signed by both parties; ID proof and address proof accepted (D-459, D-462, D-475, D-504).';
  await associateRepository.setFields(Number(associateId), { status: 'active', status_reason: reason });
  await require('../repositories/auditLogRepository').log(userId, 'ASSOCIATE_STATUS_CHANGED', 'associates', Number(associateId), 'status', 'invited', 'active', reason);
  await require('./associateService').notify(a, 'status_changed', 'Your agreement is signed by both parties and your account is now active. You can now invite clients: create a link for each buyer in My clients → Invite a client.', null, null, null, userId);
  return true;
}

/** D-417 / D-456: the checklist label of the video KYC (a recorded video or a live call). */
const VIDEO_LABEL = 'Video KYC (ID proof and address proof clearly visible)';

/** D-456: days the one-time code shown to the associate stays valid. */
const VIDEO_CODE_DAYS = 7;

/**
 * D-456 (owner 4 Dec 2026): the associate's one-time code for his recorded video — 4 digits, valid VIDEO_CODE_DAYS days;
 * a new one is made when there is none or it has run out (and after each upload). Returns [code, valid-until Y-m-d].
 */
async function videoCode(a, today = null) {
  const day = String(today || require('../helpers/dbDateTime').todayIst()).slice(0, 10);
  let code = String(a.video_kyc_code || '');
  let until = a.video_kyc_code_until ? dayOf(a.video_kyc_code_until) : '';
  if (code !== '' && until !== '' && until >= day) return [code, until];
  code = String(require('crypto').randomInt(1000, 10000));
  const d = new Date(`${day}T00:00:00Z`);
  d.setUTCDate(d.getUTCDate() + VIDEO_CODE_DAYS);
  until = d.toISOString().slice(0, 10);
  await db.execute('UPDATE associates SET video_kyc_code = :c, video_kyc_code_until = :u WHERE id = :id', { c: code, u: until, id: Number(a.id) });
  return [code, until];
}

/** D-456: what the associate shows and says in his recorded video (the portal shows these steps). */
function videoSteps(code) {
  return [
    'Sit in good light, face the camera, nothing covering your face.',
    `Say: "My name is [your full name]. Today is [date]. My code is ${code}. I am an associate of NexaCrest."`,
    'Hold your ID document (the one you uploaded as ID proof) next to your face, then close to the camera so the photo, name and number can be read. Hold it for 3 seconds.',
    'Hold your address proof close to the camera so the name and address can be read. Hold it for 3 seconds.',
    'Say: "I confirm the documents I uploaded are mine and true."',
    'Upload the video here: choose "Video KYC (recorded video)" above and the file (MP4, MOV or WebM, up to 50 MB).',
  ];
}

/** D-456: what staff check before accepting a recorded video. */
const VIDEO_STAFF_CHECKS = [
  "the associate's face matches the photo on the ID proof",
  'the name and number match the uploaded ID proof',
  'the address proof matches the uploaded one',
  'they say the code shown with the upload and the date',
  'it is one continuous recording, not cut together',
];

function dayOf(v) {
  return (v instanceof Date ? require('../helpers/dbDateTime').ymd(v) : String(v)).slice(0, 10);
}

/**
 * D-417: an associate who already had an account when video KYC was added has until video_kyc_due_on
 * (60 days) before payouts wait for it — the same grace as the address proof (D-290).
 */
function videoGraceNote(a, today = null) {
  if (!a || !a.video_kyc_due_on || a.video_kyc_at) return null;
  const day = String(today || require('../helpers/dbDateTime').todayIst()).slice(0, 10);
  const due = dayOf(a.video_kyc_due_on);
  return day <= due
    ? `Video KYC needed by ${short(due)} — after that, commission payouts wait until it is done.`
    : `Video KYC was due by ${short(due)} — commission payouts wait until it is done.`;
}

/**
 * D-417: staff record the live video KYC — the date it was seen (not in the future) and a note on what was
 * seen. Recording it again replaces the earlier record; both are in the audit log. Returns an error or null.
 */
/** D-417: the date (not in the future) and the note (10–300 characters) of a video KYC — an error, or null. */
function videoInputError(seenOn, note, today = null) {
  const day = String(today || require('../helpers/dbDateTime').todayIst()).slice(0, 10);
  const what = String(note ?? '').trim();
  const on = String(seenOn ?? '');
  if (!/^\d{4}-\d{2}-\d{2}$/.test(on) || on > day || on < '2020-01-01') return 'Enter the date of the video call (today or earlier).';
  if (len(what) < 10 || len(what) > 300) return 'Say what was seen on the call, 10 to 300 characters (for example: passport and electricity bill shown, name and address match).';
  return null;
}

async function recordVideo(a, seenOn, note, userId, today = null) {
  const error = videoInputError(seenOn, note, today);
  if (error) return error;
  const what = String(note ?? '').trim();
  const on = String(seenOn ?? '');
  const before = a.video_kyc_at ? `${dayOf(a.video_kyc_at)} — ${a.video_kyc_note || ''}` : '';
  await db.execute('UPDATE associates SET video_kyc_at = :d, video_kyc_by = :u, video_kyc_note = :n WHERE id = :id',
    { d: `${on} 00:00:00`, u: userId, n: what, id: Number(a.id) });
  await require('../repositories/auditLogRepository').log(userId, 'ASSOCIATE_VIDEO_KYC_RECORDED', 'associates', Number(a.id), 'video_kyc', before, `${on} — ${what}`);
  await activateIfReady(Number(a.id), userId); // D-459
  return null;
}

/** D-290: "Address proof needed by … — after that, commission payouts wait until it is accepted." or null. */
async function addressGraceNote(a, today = null) {
  if (!a || !a.address_proof_due_on) return null;
  const day = String(today || new Date().toISOString()).slice(0, 10);
  const due = (a.address_proof_due_on instanceof Date ? a.address_proof_due_on.toISOString() : String(a.address_proof_due_on)).slice(0, 10);
  const item = (await checklist(a)).find((i) => i.key === 'address');
  if (!item || item.status === 'accepted') return null;
  return day <= due
    ? `Address proof needed by ${short(due)} — after that, commission payouts wait until it is accepted.`
    : `Address proof was due by ${short(due)} — commission payouts wait until it is accepted.`;
}

/** Staff accept or reject one document. Returns an error or null. */
/** Owner 4 Dec 2026: kinds whose number staff may not correct here — bank and payment papers, and the video's code. */
const REFERENCE_LOCKED_KINDS = ['bank_proof', 'invoice', 'form_16a', 'form_15ca', 'form_15cb', 'video_kyc'];

/** Owner 4 Dec 2026: staff correct (or add) a document's number / reference and ID type. Same checks as an upload; audited. */
async function correctReference(a, docId, reference, idDocType, userId) {
  const doc = await associateDocumentRepository.find(docId);
  if (!doc || Number(doc.associate_id) !== Number(a.id) || String(doc.status) === 'removed') return 'Document not found.';
  if (REFERENCE_LOCKED_KINDS.includes(String(doc.kind))) return 'The number of a bank or payment document cannot be changed here.';
  const [ref, type, error] = checkUpload(String(doc.kind), String(reference ?? ''), String(idDocType ?? ''));
  if (error) return error;
  const before = `${doc.id_doc_type || ''} ${doc.reference || ''}`.trim();
  const after = `${type || ''} ${ref || ''}`.trim();
  if (before === after) return 'Nothing changed.';
  await db.execute('UPDATE associate_documents SET reference = :r, id_doc_type = :t WHERE id = :id', { r: ref, t: type ?? doc.id_doc_type ?? null, id: docId });
  await require('../repositories/auditLogRepository').log(userId, 'ASSOCIATE_DOCUMENT_REFERENCE_CHANGED', 'associate_documents', Number(docId), 'reference', before, after,
    `Corrected by staff: ${associateDocumentRepository.KINDS[doc.kind] || doc.kind}`);
  return null;
}

async function review(a, docId, decision, reason, userId) {
  const doc = await associateDocumentRepository.find(docId);
  if (!doc || Number(doc.associate_id) !== Number(a.id) || String(doc.status) === 'removed') return 'Document not found.'; // D-458
  if (!['accept', 'reject'].includes(decision)) return 'Choose Accept or Reject.';
  const why = String(reason ?? '').trim();
  if (decision === 'reject' && len(why) < 10) return 'Say why the document is rejected (at least 10 characters) — the associate sees it.';
  if (len(why) > 300) return 'The reason can be up to 300 characters.';
  if (decision === 'accept' && doc.kind === 'agreement') { // D-475: accepted only by uploading the copy signed by both
    return "To accept the associate's signed agreement, sign it for NexaCrest and upload the copy signed by both (Commission & agreement → Agreement).";
  }
  const status = decision === 'accept' ? 'accepted' : 'rejected';
  await db.execute('UPDATE associate_documents SET status = :s, reviewed_by = :u, reviewed_at = NOW(), review_reason = :r WHERE id = :id',
    { s: status, u: userId, r: why !== '' ? why : null, id: docId });
  // D-456: an accepted video the associate recorded himself completes the Video KYC item (as a live call does).
  if (status === 'accepted' && doc.kind === 'video_kyc' && Number(doc.uploaded_by_associate) === 1 && !a.video_kyc_at) {
    const note = `Recorded video accepted${doc.reference ? ` (${doc.reference})` : ''}`;
    await db.execute('UPDATE associates SET video_kyc_at = NOW(), video_kyc_by = :u, video_kyc_note = :n WHERE id = :id', { u: userId, n: note, id: Number(a.id) });
    await require('../repositories/auditLogRepository').log(userId, 'ASSOCIATE_VIDEO_KYC_RECORDED', 'associates', Number(a.id), 'video_kyc', '',
      `${require('../helpers/dbDateTime').todayIst()} — ${note}`);
  }
  const label = associateDocumentRepository.KINDS[doc.kind] || doc.kind;
  await require('../repositories/auditLogRepository').log(userId, status === 'accepted' ? 'ASSOCIATE_DOCUMENT_ACCEPTED' : 'ASSOCIATE_DOCUMENT_REJECTED', 'associate_documents', Number(docId), 'status', String(doc.status), status);
  await require('./associateService').notify(a, status === 'accepted' ? 'document_accepted' : 'document_rejected',
    status === 'accepted' ? `Your ${label} was accepted.` : (doc.kind === 'agreement'
      ? `We could not accept your signed agreement: ${why} Please upload it again in your portal (My profile → Agreement).`
      : `Your ${label} was not accepted: ${why} Please upload it again in your portal (My profile).`), null, null, null, userId);
  if (status === 'accepted') await activateIfReady(Number(a.id), userId); // D-459: the last missing piece may have just been accepted
  return null;
}

/** Tells the staff who manage associates that a document arrived (in-app). */
async function notifyStaffOfUpload(a, kind) {
  const label = associateDocumentRepository.KINDS[kind] || kind;
  const notificationRepository = require('../repositories/notificationRepository');
  // D-281: in-app for everyone who manages associates; e-mailed to the associate's relationship manager.
  await notificationRepository.notifyRouted(await require('../repositories/permissionRepository').usersWithPermission('manage_associates'),
    await require('./staffRouting').forAssociate(a),
    'associate_document_uploaded', null, [...(kind === 'agreement'
      ? `Associate ${a.name} uploaded their signed agreement — check it, sign it for NexaCrest and upload the copy signed by both on the associate's page (Commission & agreement).`
      : `Associate ${a.name} uploaded a ${label} — check it on their page (KYC).`)].slice(0, 500).join(''));
}

/**
 * D-476 (owner 4 Dec 2026: "yes 1"): the MD / ED replace a wrong copy signed by both, with a reason. The old copy keeps
 * its row (who, when, why); he sees only the new one and is told. Port of AssociateKyc::replaceFinal.
 */
async function replaceFinal(a, fileId, reason, userId) {
  const why = String(reason || '').trim();
  if (!a.agreement_file_id) return 'There is no copy signed by both to replace.';
  if (len(why) < 10 || len(why) > 300) return 'Say why the copy is replaced (10 to 300 characters).';
  const old = await db.queryOne('SELECT * FROM associate_agreement_finals WHERE associate_id = :a AND file_id = :f AND replaced_at IS NULL ORDER BY id DESC LIMIT 1', { a: Number(a.id), f: Number(a.agreement_file_id) });
  if (old) {
    await db.execute('UPDATE associate_agreement_finals SET replaced_at = NOW(), replaced_by = :u, replaced_reason = :r WHERE id = :id', { u: userId, r: why, id: Number(old.id) });
  } else { // a copy from before D-476: keep it in the list as replaced
    await db.execute('INSERT INTO associate_agreement_finals (associate_id, file_id, agreement_no, uploaded_by, uploaded_at, replaced_at, replaced_by, replaced_reason) VALUES (:a, :f, NULL, NULL, NOW(), NOW(), :u, :r)',
      { a: Number(a.id), f: Number(a.agreement_file_id), u: userId, r: why });
  }
  await db.execute('INSERT INTO associate_agreement_finals (associate_id, file_id, agreement_no, agreement_document_id, uploaded_by, uploaded_at) VALUES (:a, :f, :n, :d, :u, NOW())',
    { a: Number(a.id), f: Number(fileId), n: old ? old.agreement_no : null, d: old ? old.agreement_document_id : null, u: userId });
  await require('../repositories/associateRepository').setFields(Number(a.id), { agreement_file_id: Number(fileId) });
  await require('../repositories/auditLogRepository').log(userId, 'ASSOCIATE_AGREEMENT_FINAL_REPLACED', 'associates', Number(a.id), 'agreement_file_id', String(a.agreement_file_id), String(fileId), why);
  await require('./associateService').notify(a, 'agreement_signed_both', `We replaced your copy of the agreement signed by both parties: ${why} The new copy is in your portal (My profile → Agreement).`, null, null, null, userId);
  return null;
}

/**
 * D-475 (owner 4 Dec 2026: "active after both sign"): NexaCrest signs the agreement he signed and uploads the copy signed
 * by both. That accepts his signed copy, keeps the final copy on his record (he sees only that one from now on), tells
 * him, and makes him Active when everything else is in place (D-459, D-462). Port of AssociateKyc::countersign.
 */
async function countersign(a, fileId, userId) {
  const st = await agreementStatus(a);
  if (st.status !== 'pending' || !st.doc) return "The associate has not uploaded a signed agreement waiting for NexaCrest's signature.";
  await db.execute("UPDATE associate_documents SET status = 'accepted', reviewed_by = :u, reviewed_at = NOW(), review_reason = NULL WHERE id = :id", { u: userId, id: Number(st.doc.id) });
  const fields = { agreement_file_id: Number(fileId) };
  if (!a.agreement_signed_on) fields.agreement_signed_on = require('../helpers/dbDateTime').todayIst();
  await require('../repositories/associateRepository').setFields(Number(a.id), fields);
  const no = String((st.sent && st.sent.agreement_no) || '');
  await db.execute('INSERT INTO associate_agreement_finals (associate_id, file_id, agreement_no, agreement_document_id, uploaded_by, uploaded_at) VALUES (:a, :f, :n, :d, :u, NOW())',
    { a: Number(a.id), f: Number(fileId), n: no !== '' ? no : null, d: st.sent ? Number(st.sent.id) : null, u: userId }); // D-476
  await require('../repositories/auditLogRepository').log(userId, 'ASSOCIATE_AGREEMENT_COUNTERSIGNED', 'associates', Number(a.id), 'agreement_file_id',
    a.agreement_file_id ? String(a.agreement_file_id) : '', String(fileId), no !== '' ? `Agreement ${no}` : null);
  await require('./associateService').notify(a, 'agreement_signed_both', `NexaCrest has signed your agreement${no !== '' ? ` ${no}` : ''}. Your copy signed by both parties is in your portal (My profile → Agreement) — download it and keep it.`, null, null, null, userId);
  await activateIfReady(Number(a.id), userId);
  return null;
}

module.exports = { needsRegistration, missingToStart, missingBeforePayout, ADDRESS_LABEL, PAN_NUMBER_LABEL,
  REFERENCE_RULES, OTHER_RULE, STATUS_LABELS, ID_DOC_TYPES, ID_KINDS, ADDRESS_PROOF_GRACE_DAYS,
  normaliseReference, requiredItems, checklist, missing, missingForPayout, addressGraceNote, appFileName, idDocType, checkUpload, review, notifyStaffOfUpload, countersign, replaceFinal, hasSignedAgreement, finalUploadedAt, laterRoundOpen,
  VIDEO_LABEL, videoGraceNote, recordVideo, videoInputError,
  REFERENCE_LOCKED_KINDS, correctReference,
  BANK_PROOF_LABEL, bankProofAccepted,
  AGREEMENT_LABEL, AGREEMENT_STATUS_LABELS, agreementStatus, agreementSent, complete, missingForActive, activateIfReady, VIDEO_CODE_DAYS, videoCode, videoSteps, VIDEO_STAFF_CHECKS,
};
