'use strict';

/**
 * D-467 (owner 4 Dec 2026, mockups docs/mockups/2026-12-04-associate-portal approved): what the
 * associate portal's Home, My clients and My profile pages show up front — the "To do" list, the
 * getting-started checklist, the status chip, the order progress bar, and the notices without the
 * lines written for NexaCrest staff. Port of App\Services\AssociatePortalView.
 */
const associateKyc = require('./associateKyc');
const associateClientHelp = require('./associateClientHelp');
const associateBankRepository = require('../repositories/associateBankRepository');
const associateDocumentRepository = require('../repositories/associateDocumentRepository');

const STATUS_CHIPS = {
  active: ['chip-ok', 'Active'], invited: ['chip-wait', 'Getting started'], suspended: ['chip-no', 'Suspended'],
  ended: ['chip-grey', 'Agreement ended'], inactive: ['chip-grey', 'Inactive'],
};

/** Events written for NexaCrest staff — kept in his history, not shown as notices. */
const STAFF_ONLY_EVENTS = ['registered', 'portal_invite', 'portal_disabled'];
const STAFF_ONLY_EVENT_PREFIXES = ['lock_ending_', 'agreement_ending_'];

/** What each KYC item is and how to give it — shown beside the row (D-465). */
const KYC_HELP = {
  pan: 'A clear photo or scan of the front of your PAN card.',
  id_india: 'Aadhaar card, passport or other ID document. For an Aadhaar card we keep only its last 4 digits.',
  id_abroad: 'Passport, national ID card, residence permit or driving licence.',
  address: 'A document that shows your name and your current address.',
  gst: 'Your GST registration certificate.',
  video: 'A short video in which you show your ID proof and address proof and say the code shown when you choose "Video KYC".',
};

/** The upload kind a row's button preselects. */
const KYC_UPLOAD_KIND = { pan: 'pan', id: 'identity', address: 'address', gst: 'gst', video: 'video_kyc' };

function kycHelp(key, india) {
  return key === 'id' ? KYC_HELP[india ? 'id_india' : 'id_abroad'] : (KYC_HELP[key] || '');
}

function statusChip(status) {
  const s = String(status || '');
  return STATUS_CHIPS[s] || ['chip-grey', s.charAt(0).toUpperCase() + s.slice(1)];
}

function isStaffOnlyEvent(event) {
  const e = String(event || '');
  return STAFF_ONLY_EVENTS.includes(e) || STAFF_ONLY_EVENT_PREFIXES.some((p) => e.startsWith(p));
}

function notices(events, limit) {
  return (events || []).filter((e) => !isStaffOnlyEvent(e.event)).slice(0, limit);
}

/** The 9 stages as a bar: 'd' done, 'c' current, '' to come. */
function stageBar(current, orderStatus = '') {
  const n = Math.max(0, Math.min(9, parseInt(current, 10) || 0));
  const out = [];
  for (let i = 1; i <= 9; i += 1) {
    out.push(orderStatus === 'complete' ? 'd' : (i < n ? 'd' : (i === n ? 'c' : '')));
  }
  return out;
}

/** The getting-started checklist on My profile. */
async function steps(a, documents = null) {
  const docs0 = documents || await associateDocumentRepository.forAssociate(Number(a.id));
  const india = (a.based_in || 'india') === 'india';
  const kyc = await associateKyc.checklist(a, docs0);
  // D-504 (owner 5 Dec 2026): to start = details, ID proof and address proof, then the agreement; video KYC, PAN card,
  // GST certificate and bank details come before his first payment.
  const start = kyc.filter((i) => (i.stage || 'start') === 'start');
  const payoutLeft = kyc.filter((i) => (i.stage || 'start') === 'payout' && i.status !== 'accepted');
  const docsLeft = start.filter((i) => i.status !== 'accepted').length;
  const filled = (v) => String(v || '').trim() !== '';
  const detailsDone = filled(a.phone) && filled(a.address) && (!india || filled(a.pan) || await require('./associateAgreementFill').hasDocument(Number(a.id), 'pan'));
  const agreement = (await associateKyc.agreementStatus(a, docs0)).status;
  const bankDone = (await associateBankRepository.usable(Number(a.id))) !== null;
  const payItems = [...(bankDone ? [] : ['bank details']), ...payoutLeft.map((i) => (i.key === 'video' ? 'video KYC' : i.label))];
  const agreementText = { accepted: 'signed by both parties', pending: 'signed by you — waiting for NexaCrest', rejected: 'please upload it again', to_sign: 'ready to download and sign', not_sent: 'we send it once your ID proof and address proof are accepted' };
  const items = [
    { key: 'details', label: 'Your details', detail: india ? 'address, phone and PAN' : 'address and phone', done: detailsDone, tab: 'contact' },
    { key: 'documents', label: 'ID and address proof', detail: docsLeft === 0 ? 'accepted' : (docsLeft === 1 ? '1 still needed or being checked' : `${docsLeft} still needed or being checked`), done: docsLeft === 0, tab: 'kyc' },
    { key: 'agreement', label: 'Sign the agreement', detail: agreementText[agreement] || '', done: agreement === 'accepted', tab: 'agreement' },
    { key: 'payout', label: 'Before your first payment', detail: payItems.length === 0 ? 'all in' : `still needed: ${payItems.join(', ')}`, done: payItems.length === 0, tab: bankDone ? 'kyc' : 'bank' },
  ];
  const done = items.filter((i) => i.done).length;
  let next = true;
  for (const [n, i] of items.entries()) {
    i.number = n + 1;
    i.cls = i.done ? 'done' : (next ? '' : 'later');
    if (!i.done) next = false;
  }
  return { items, done, total: items.length, all: done === items.length, pct: Math.round((100 * done) / items.length) };
}

/** The "To do" list on Home: what needs him first, each with its button. */
async function todo(a, access, invitations) {
  const out = [];
  const done = [];
  // D-504: first the start items (registration), then — once he can work — what is needed before his first payment.
  const missing = await associateKyc.missingToStart(a);
  if (missing.length) {
    out.push({
      title: 'Finish your registration',
      detail: `Still needed or being checked: ${missing.join(', ')}. We send you your agreement once your ID proof and address proof are accepted.`,
      url: '/associate/registration', button: 'Finish registration',
    });
  }
  const agreement = await associateKyc.agreementStatus(a);
  if (agreement.status === 'to_sign') {
    out.push({ title: 'Sign your agreement', detail: 'Download it, sign every page and upload the signed copy. Your account becomes active once NexaCrest has signed it too.', url: '/associate/profile#agreement', button: 'Open my agreement' });
  } else if (agreement.status === 'rejected') {
    out.push({ title: 'Upload your signed agreement again', detail: String((agreement.doc && agreement.doc.review_reason) || 'NexaCrest could not accept the signed copy.'), url: '/associate/profile#agreement', button: 'Open my agreement' });
  }
  if (a.status === 'active' && (await associateBankRepository.usable(Number(a.id))) === null) {
    const open = (await associateBankRepository.forAssociate(Number(a.id))).filter((b) => ['awaiting_confirmation', 'pending'].includes(b.status));
    if (open.length === 0) {
      out.push({ title: 'Add your bank details', detail: 'We need them before your first payment. Only our accounts team sees them.', url: '/associate/profile#bank', button: 'Add bank details' });
    }
  }
  if (a.status === 'active') { // D-504
    const later = await associateKyc.missingBeforePayout(a);
    if (later.length) {
      out.push({ title: 'Before your first payment', detail: `Still needed or being checked: ${later.map((l) => require('./associateStaffView').shortLabel(l)).join(', ')}. Your commission is recorded from your first order and paid once these are accepted.`, url: '/associate/profile#kyc', button: 'Open my documents' });
    }
  }
  if (access && access.registration_links) {
    for (const inv of invitations || []) {
      const s = await associateClientHelp.state(inv);
      if (s.actions.includes('resend')) {
        out.push({ title: `${String(inv.company_name || '').trim()} has not confirmed their e-mail yet`, detail: 'Resend the confirmation e-mail, or correct the address if it was typed wrongly. It does not stop NexaCrest preparing the quotation.', url: '/associate/clients#clients', button: 'Open' });
      }
    }
  }
  if (missing.length === 0 && agreement.status === 'accepted') {
    done.push({ title: 'Registration and agreement', detail: 'ID proof and address proof accepted; agreement signed by both parties.' });
  }
  return { todo: out, done };
}

module.exports = { STATUS_CHIPS, STAFF_ONLY_EVENTS, STAFF_ONLY_EVENT_PREFIXES, KYC_HELP, KYC_UPLOAD_KIND, kycHelp, statusChip, isStaffOnlyEvent, notices, stageBar, steps, todo };
