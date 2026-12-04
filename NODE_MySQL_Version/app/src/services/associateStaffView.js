'use strict';

/**
 * D-468 (owner 4 Dec 2026: "build staff associate page now"; mockups docs/mockups/2026-12-04-associate-page 1–4):
 * the top of the staff associate page — the "Next step to make him Active" line, the five key facts and the
 * "Waiting for you" list — and the red counts on its tabs. Port of App\Services\AssociateStaffView.
 */
const associateKyc = require('./associateKyc');
const associateCommission = require('./associateCommission');
const associateBankRepository = require('../repositories/associateBankRepository');
const dates = require('../helpers/dates');

/** The next-step words that are something staff do (shown as links); the rest ("waiting for him") is plain text. */
const STAFF_ACTIONS = ['check it', 'send it to his portal'];

/** "ID proof (Aadhaar card, passport or other ID document)" → "ID proof". */
function shortLabel(label) {
  return String(label || '').replace(/\s*\(.*\)$/, '').trim();
}

async function summary(a, kyc, documents, banks, usableBank, clients, orders, messages) {
  const accepted = kyc.filter((i) => i.status === 'accepted').length;
  const toCheck = documents.filter((d) => d.status === 'received').length;
  const agreement = await associateKyc.agreementStatus(a, documents);
  const bankToVerify = banks.filter((b) => b.status === 'pending').length;
  const lastMessage = messages.length ? messages[messages.length - 1] : null;
  const unanswered = !!lastMessage && Number(lastMessage.from_associate) === 1;
  const kycComplete = await associateKyc.complete(a);

  const next = [];
  if (a.status === 'invited') {
    for (const i of kyc) {
      next.push({ label: shortLabel(i.label), ok: i.status === 'accepted', action: i.status === 'pending' ? 'check it' : (i.status === 'accepted' ? null : 'waiting for him'), tab: 'documents' });
    }
    const agAction = { accepted: null, pending: 'check it', rejected: 'waiting for him', to_sign: 'sent — waiting for him', not_sent: kycComplete ? 'send it to his portal' : 'after KYC' }[agreement.status];
    next.push({ label: 'Signed agreement', ok: agreement.status === 'accepted', action: agAction === undefined ? null : agAction, tab: agreement.status === 'pending' ? 'documents' : 'generate-agreement' });
  }
  for (const n of next) n.link = n.action !== null && STAFF_ACTIONS.includes(n.action);

  const mode = String(a.commission_mode || 'ladder');
  const facts = [
    { k: 'Commission', v: Number(a.no_commission) === 1 ? 'No commission' : (associateCommission.RULE_LABELS[mode] || mode.charAt(0).toUpperCase() + mode.slice(1)), s: 'see Commission & agreement', tab: 'commission-rule' },
    { k: 'KYC', v: `${accepted} of ${kyc.length} accepted`, s: toCheck > 0 ? `${toCheck} waiting for you` : (accepted === kyc.length ? 'complete' : 'waiting for him'), tab: 'documents', alert: toCheck > 0 },
    { k: 'Agreement', v: { accepted: 'Accepted', pending: 'Signed copy to check', rejected: 'Sent back to him', to_sign: 'Sent — not signed yet', not_sent: 'Not sent yet' }[agreement.status] || '—',
      s: agreement.status === 'not_sent' ? 'after KYC' : (a.agreement_ends_on ? `ends ${dates.short(String(a.agreement_ends_on))}` : ''), tab: 'generate-agreement', alert: agreement.status === 'pending' },
    { k: 'Bank details', v: usableBank ? associateBankRepository.masked(usableBank) : (banks.length === 0 ? 'Not given' : 'Not checked yet'),
      s: bankToVerify > 0 ? `${bankToVerify} to verify` : (usableBank ? 'checked' : 'needed before the first payout'), tab: 'bank', alert: bankToVerify > 0 },
    { k: 'Clients · orders', v: `${clients.length} · ${orders.length}`, s: 'introduced by this associate', tab: 'clients' },
  ];

  const waiting = [];
  if (toCheck > 0) waiting.push({ text: toCheck === 1 ? '1 document uploaded — not checked yet' : `${toCheck} documents uploaded — not checked yet`, tab: 'documents', button: 'Check' });
  if (bankToVerify > 0) waiting.push({ text: 'New bank details — to verify', tab: 'bank', button: 'Verify' });
  if (unanswered) {
    const body = String(lastMessage.body || '');
    waiting.push({ text: `Message: "${body.length > 80 ? `${body.slice(0, 79)}…` : body}"`, tab: 'messages', button: 'Reply' });
  }
  if (a.status === 'invited' && agreement.status === 'not_sent' && kycComplete) {
    waiting.push({ text: 'KYC complete — the agreement can be sent to his portal', tab: 'generate-agreement', button: 'Open' });
  }
  return { next, facts, waiting, counts: { kyc: toCheck + (agreement.status === 'pending' ? 1 : 0), bank: bankToVerify, history: unanswered ? 1 : 0 } };
}

module.exports = { STAFF_ACTIONS, shortLabel, summary };
