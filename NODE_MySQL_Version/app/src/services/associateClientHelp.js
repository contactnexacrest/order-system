'use strict';

const db = require('../config/db');
const env = require('../config/env');
const associateEventRepository = require('../repositories/associateEventRepository');
const associateInvitationRepository = require('../repositories/associateInvitationRepository');
const auditLogRepository = require('../repositories/auditLogRepository');
const notificationRepository = require('../repositories/notificationRepository');

// Port of App\Services\AssociateClientHelp — owner decision D-463 (4 Dec 2026): an associate is never stuck watching his
// client in a list. Every entry under "My buyer registration links and codes used" shows what is happening, and he can
// act: resend the confirmation e-mail, correct the buyer's e-mail, send a new link, ask NexaCrest. Logged; staff told.

const RESEND_MINUTES = 10;
const MAX_RESENDS = 5;
const MAX_ASKS_PER_DAY = 3;
const ASK_REASONS = {
  remind: 'Please remind — no reply yet',
  look_again: 'Please look at this request again',
  help: 'Please help with this client',
};
const len = (s) => [...String(s)].length;

async function submissionFor(inv) {
  if (!inv || !inv.submission_id) return null;
  return (await db.queryOne('SELECT * FROM client_intake_submissions WHERE id = :id', { id: Number(inv.submission_id) })) || null;
}

/** What the associate sees on an entry and what he can do: {label, detail, actions}. */
async function state(inv) {
  const s = await submissionFor(inv);
  const actions = ['ask'];
  if (s) {
    if (s.status === 'converted') return { label: 'Accepted — your client', detail: null, actions };
    if (s.status === 'rejected') return { label: 'Not accepted', detail: String(s.rejection_reason || ''), actions };
    const unconfirmed = !s.email_verified_at && !s.staff_checked_at;
    if (unconfirmed) actions.unshift('resend', 'email');
    return { label: 'Request received — NexaCrest is preparing the quotation',
      detail: unconfirmed ? `The buyer has not clicked the confirmation link in our e-mail yet (sent to ${s.email}). That does not stop anything.` : null, actions };
  }
  const usable = associateInvitationRepository.isUsable(inv);
  if (['expired', 'cancelled', 'not_accepted'].includes(inv.status) || (inv.kind === 'client_link' && !usable)) {
    actions.unshift('new_link');
    return { label: inv.status === 'cancelled' ? 'Link cancelled' : 'Link expired — not used', detail: null, actions };
  }
  return { label: inv.status === 'opened' ? 'The buyer opened the link — request not sent yet' : 'Link sent — not used yet', detail: null, actions };
}

async function own(a, invId) {
  const inv = await associateInvitationRepository.find(Number(invId));
  return inv && Number(inv.associate_id) === Number(a.id) ? inv : null;
}

async function tellStaff(a, message) {
  await notificationRepository.notifyRouted(await require('../repositories/permissionRepository').usersWithPermission('manage_associates'),
    await require('./staffRouting').forAssociate(a), 'associate_client_help', null, [...message].slice(0, 500).join(''));
}

/** Resends the one-click confirmation e-mail. Returns [ok, message]. */
async function resendConfirmation(a, invId) {
  const inv = await own(a, invId);
  const s = inv ? await submissionFor(inv) : null;
  if (!s || s.status !== 'pending' || !(await state(inv)).actions.includes('resend')) return [false, 'There is nothing to resend for this entry.'];
  if (Number(s.confirm_sent_count) > MAX_RESENDS) {
    return [false, `The confirmation e-mail was already sent ${Number(s.confirm_sent_count)} times. Please check the buyer's e-mail address, or ask NexaCrest.`];
  }
  const recent = await db.queryOne('SELECT confirm_sent_at > DATE_SUB(NOW(), INTERVAL :m MINUTE) AS r FROM client_intake_submissions WHERE id = :id', { m: RESEND_MINUTES, id: Number(s.id) });
  if (s.confirm_sent_at && Number(recent.r) === 1) {
    return [false, `The confirmation e-mail was sent less than ${RESEND_MINUTES} minutes ago — please wait a little before sending it again.`];
  }
  await require('./associateIntakeService').sendConfirmLink(Number(s.id), String(s.email));
  await associateEventRepository.add(Number(a.id), 'client_help', `You resent the confirmation e-mail to ${s.company_legal_name} (${s.email}).`, null, null, Number(invId), null, false);
  await auditLogRepository.log(null, 'ASSOCIATE_RESENT_BUYER_CONFIRMATION', 'client_intake_submissions', Number(s.id), 'email', null, String(s.email));
  return [true, `The confirmation e-mail was sent again to ${s.email}.`];
}

/** Corrects the buyer's e-mail on a pending request; staff then confirm the buyer themselves. Returns [ok, message]. */
async function correctBuyerEmail(a, invId, email) {
  const inv = await own(a, invId);
  const s = inv ? await submissionFor(inv) : null;
  const e = String(email || '').trim().toLowerCase();
  if (!s || s.status !== 'pending' || !(await state(inv)).actions.includes('email')) {
    return [false, "The e-mail can only be corrected while the request waits for the buyer's confirmation."];
  }
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(e) || len(e) > 190) return [false, "Enter the buyer's e-mail address, e.g. purchase@buyer-company.com."];
  if (e === String(s.email || '').toLowerCase()) return [false, 'That is already the e-mail on the request.'];
  await db.execute('UPDATE client_intake_submissions SET email = :e, email_changed_by_associate = 1, email_verified_at = NULL WHERE id = :id', { e, id: Number(s.id) });
  await require('./associateIntakeService').sendConfirmLink(Number(s.id), e);
  await auditLogRepository.log(null, 'ASSOCIATE_CHANGED_BUYER_EMAIL', 'client_intake_submissions', Number(s.id), 'email', String(s.email), e, `Changed by associate ${a.name}`);
  await associateEventRepository.add(Number(a.id), 'client_help', `You corrected the e-mail of ${s.company_legal_name} to ${e}; we sent the confirmation e-mail there.`, null, null, Number(invId), null, false);
  await tellStaff(a, `Associate ${a.name} corrected the buyer's e-mail on the quotation request of ${s.company_legal_name} (${s.email} → ${e}). Please confirm the buyer before accepting.`);
  return [true, `Saved — the confirmation e-mail went to ${e}. NexaCrest will also check the buyer.`];
}

/** A new buyer registration link for the same company. Returns [ok, message, link]. */
async function newLink(a, invId) {
  const inv = await own(a, invId);
  if (!inv || !(await state(inv)).actions.includes('new_link')) return [false, 'A new link is only needed when the old one expired or was cancelled.', null];
  if (a.status !== 'active') return [false, 'You can invite clients once your account is active.', null];
  const created = await associateInvitationRepository.createLink(Number(a.id), String(inv.company_name), String(inv.country || ''));
  await associateEventRepository.add(Number(a.id), 'link_created', `New buyer registration link created for ${inv.company_name} (the earlier one had expired or was cancelled).`, null, null, Number(created.id), null, false);
  return [true, `A new buyer registration link for ${inv.company_name} is ready — copy it below and send it to your buyer.`,
    `${String(env.get('APP_URL', '') || '').replace(/\/+$/, '')}/invite/${created.token}`];
}

/** Asks NexaCrest about this client — a message to his relationship manager. Returns [ok, message]. */
async function ask(a, invId, reason, note) {
  const inv = await own(a, invId);
  const n = String(note || '').trim();
  if (!inv) return [false, 'Entry not found.'];
  if (!Object.prototype.hasOwnProperty.call(ASK_REASONS, String(reason))) return [false, 'Choose what you need from NexaCrest.'];
  if (len(n) > 1000) return [false, 'The note can be up to 1,000 characters.'];
  const asked = await db.queryOne("SELECT COUNT(*) AS n FROM audit_log WHERE action_type = 'ASSOCIATE_ASKED_ABOUT_CLIENT' AND entity_type = 'associate_invitations' AND entity_id = :i AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)", { i: Number(invId) });
  if (Number(asked.n) >= MAX_ASKS_PER_DAY) return [false, `You already asked about this client ${MAX_ASKS_PER_DAY} times today — your relationship manager will reply in Messages.`];
  const body = `About ${inv.company_name}: ${ASK_REASONS[reason]}.${n !== '' ? ` ${n}` : ''}`;
  await associateEventRepository.addMessage(Number(a.id), true, null, body);
  for (const uid of await require('./staffRouting').forAssociate(a)) {
    await notificationRepository.create(uid, null, 'associate_message', null, [...`${reason === 'remind' ? 'URGENT — ' : ''}Associate ${a.name}: ${body}`].slice(0, 500).join(''));
  }
  await auditLogRepository.log(null, 'ASSOCIATE_ASKED_ABOUT_CLIENT', 'associate_invitations', Number(invId), 'reason', null, reason, n !== '' ? [...n].slice(0, 300).join('') : null);
  return [true, 'Sent to your relationship manager — the reply comes in Messages.'];
}

module.exports = { RESEND_MINUTES, MAX_RESENDS, MAX_ASKS_PER_DAY, ASK_REASONS, submissionFor, state, resendConfirmation, correctBuyerEmail, newLink, ask };
