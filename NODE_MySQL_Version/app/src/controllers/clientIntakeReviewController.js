'use strict';

const associateIntakeService = require('../services/associateIntakeService');

const flash = require('../helpers/flash');
const reasonValidator = require('../helpers/reasonValidator');
const auditLogRepository = require('../repositories/auditLogRepository');
const clientIntakeRepository = require('../repositories/clientIntakeRepository');
const clientRepository = require('../repositories/clientRepository');
const referenceNumberService = require('../services/referenceNumberService');
const uiTemplateService = require('../services/uiTemplateService');
const clientIntakeController = require('./clientIntakeController');
const prospectService = require('../services/prospectService');

/**
 * Port of App\Controllers\ClientIntakeReviewController. Staff review queue
 * for public quotation-details submissions (client_intake_submissions).
 * Accepting a submission creates the real `clients` row through the exact
 * same clientRepository.create() path a manually-entered walk-in client
 * goes through — never a separate, parallel creation path — then hands
 * off to the normal /clients/{id} screen so staff proceeds through order
 * creation and Quotation generation exactly as they always have. Per the
 * confirmed flow, this never auto-generates a Quotation.
 */

/** Owner decision 1 Nov 2026 (AS-5, guarantees 1–2): who introduced the buyer, and warnings — same on the list and the board. */
async function withAssociateInfo(rows) {
  for (const s of rows) {
    const info = await associateIntakeService.reviewInfo(s);
    s.associateInfo = { associate: info.associate, verified: info.verified, confirmed: info.confirmed, flags: info.flags };
    s.needs_staff_check = associateIntakeService.needsStaffCheck(s); // D-463
    // Owner decision D-394: the request's e-mail is a prospect's (active or deactivated, case-insensitive).
    s.prospect_match = await prospectService.matchingProspect(s.email);
  }
  return rows;
}

/** D-394: "Update this prospect" — each change, old → new, before anything is saved. */
async function updateProspectForm(req, res) {
  if (!exportScope(res)) return;
  const submission = await clientIntakeRepository.find(parseInt(req.params.id, 10) || 0);
  if (!submission || submission.status !== 'pending') {
    flash.set(req, 'error', 'Submission not found, or already resolved.');
    res.redirect('/client-intake');
    return;
  }
  const client = await prospectService.matchingProspect(submission.email);
  if (!client) {
    flash.set(req, 'error', 'This request no longer matches a prospect.');
    res.redirect('/client-intake');
    return;
  }
  res.renderView('client_intake_review/update_prospect', {
    submission,
    client,
    changes: prospectService.intakeChanges(submission, client),
    refusal: await prospectService.intakeUpdateRefusal(submission, client),
  }, 'layout/base');
}

/** D-394: saves "Update this prospect" (same id, Buyer Inquiry Ref and orders; badge cleared; reactivated). */
async function updateProspect(req, res) {
  if (!exportScope(res)) return;
  const submission = await clientIntakeRepository.find(parseInt(req.params.id, 10) || 0);
  if (!submission || submission.status !== 'pending') {
    flash.set(req, 'error', 'Submission not found, or already resolved.');
    res.redirect('/client-intake');
    return;
  }
  const client = await clientRepository.find(parseInt((req.body && req.body.client_id) || 0, 10) || 0);
  const refusal = await prospectService.intakeUpdateRefusal(submission, client);
  if (refusal) {
    flash.set(req, 'error', refusal);
    res.redirect('/client-intake');
    return;
  }
  const result = await prospectService.applyIntake(submission, client, Number(req.user.id));
  flash.set(req, 'success', `${submission.company_legal_name} updated from the request — the same Buyer Inquiry Ref ${client.client_unique_number} and orders; no longer a prospect`
    + (result.reactivated ? ', and active again' : '') + '. To quote again on an order that did not go ahead, open it and use Duplicate order.'
    + (result.associate !== null && result.associate !== undefined ? ` ${result.associate}` : '') + require('../services/buyerDetailsRefreshService').flashText(result.refresh));
  res.redirect(`/clients/${client.id}`);
}

/**
 * QA batch 2 (ORD-05): the public enquiry form is Export's (foreign buyers) — its queue is reviewed only by
 * people working in Export (or "All divisions"). False after answering 403.
 */
function exportScope(res) {
  const divisionService = require('../services/divisionService');
  if (divisionService.allows(divisionService.EXPORT_ID)) return true;
  res.status(403).send('The quotation enquiry queue belongs to the Export division.');
  return false;
}

async function index(req, res) {
  if (!exportScope(res)) return;
  if ((await uiTemplateService.showsBoard(req))) {
    await indexKanban(req, res);
    return;
  }

  res.renderView('client_intake_review/index', {
    pending: await withAssociateInfo(await clientIntakeRepository.pending()),
    resolved: await clientIntakeRepository.recentResolved(resolvedLimit(req)),
    resolvedAll: showsAllResolved(req),
    // Owner hard rule 2026-11-01: a Kanban user who switched to the list can switch back.
    kanbanUser: (await uiTemplateService.resolve(req.user.ui_template_preference_id || null)) === 'kanban',
  }, 'layout/base');
}

/** The Kanban UI template's Client Intake Review board: Pending / Converted / Rejected columns. */
async function indexKanban(req, res) {
  const pending = await withAssociateInfo(await clientIntakeRepository.pending());
  const resolved = await clientIntakeRepository.recentResolved(resolvedLimit(req));
  const converted = resolved.filter((s) => s.status === 'converted');
  const rejected = resolved.filter((s) => s.status === 'rejected');

  res.renderView('client_intake_review/index_kanban', { pending, converted, rejected, resolvedAll: showsAllResolved(req) }, 'layout/base');
}

/** App audit 5 Dec 2026 (mockup a03): the Resolved tab shows the last 20; "Show all" (?resolved=all) shows every one. */
function showsAllResolved(req) {
  return String((req.query || {}).resolved || '') === 'all';
}

function resolvedLimit(req) {
  return showsAllResolved(req) ? 100000 : 20;
}

async function accept(req, res) {
  if (!exportScope(res)) return;
  const user = req.user;
  const id = parseInt(req.params.id, 10) || 0;
  let submission = await clientIntakeRepository.find(id);

  if (!submission || submission.status !== 'pending') {
    flash.set(req, 'error', 'Submission not found, or already resolved.');
    res.redirect('/client-intake');
    return;
  }

  // D-463 (owner 4 Dec 2026): staff may accept an associate's buyer who has not clicked the confirm link after their own check.
  if (associateIntakeService.needsStaffCheck(submission) && String((req.body || {}).staff_checked || '') === '1') {
    const checkError = await associateIntakeService.recordStaffCheck(id, (req.body || {}).staff_check_note, user.id);
    if (checkError) {
      flash.set(req, 'error', checkError);
      res.redirect('/client-intake');
      return;
    }
    submission = await clientIntakeRepository.find(id);
  }
  // Owner decision 1 Nov 2026 (AS-5) as changed by D-463: the buyer clicked the link or staff confirmed him; the first request counts.
  const blocker = await associateIntakeService.acceptBlocker(submission);
  if (blocker) {
    flash.set(req, 'error', blocker);
    res.redirect('/client-intake');
    return;
  }

  // QA Round 5, R5-02: an enquiry from an email another client already
  // uses is not accepted as a new client.
  const other = await clientRepository.findOtherWithEmail(submission.email);
  if (other) {
    flash.set(req, 'error', `${clientRepository.duplicateEmailMessage(submission.email, other)} If this enquiry is from that same buyer, create the order under their existing client record and reject this submission.`);
    res.redirect('/client-intake');
    return;
  }

  const clientUniqueNumber = await referenceNumberService.generateClientUniqueNumber();
  const consigneeSameAsBuyer = parseInt(submission.consignee_same_as_buyer ?? 1, 10) === 1;
  const clientId = await clientRepository.create(
    {
      company_legal_name: submission.company_legal_name,
      billing_address: submission.billing_address,
      billing_address_line1: submission.billing_address_line1 ?? null,
      billing_address_line2: submission.billing_address_line2 ?? null,
      billing_city: submission.billing_city ?? null,
      billing_postcode: submission.billing_postcode ?? null,
      billing_country: submission.billing_country ?? null,
      vat_eori_tax_no: submission.vat_eori_tax_no,
      contact_person: submission.contact_person,
      email: submission.email,
      phone: submission.phone,
      country_of_destination: submission.country_of_destination,
      coo_type: submission.coo_type || 'To Be Confirmed',
      // Section BB — the client's own self-service Consignee split from
      // the quotation-details form; Notify Party is never collected at
      // this stage (see clientIntakeController), so it stays at its
      // default (same-as-consignee) here.
      consignee_same_as_buyer: consigneeSameAsBuyer ? 1 : 0,
      consignee_name: consigneeSameAsBuyer ? null : submission.consignee_name,
      consignee_address_line1: consigneeSameAsBuyer ? null : submission.consignee_address_line1,
      consignee_address_line2: consigneeSameAsBuyer ? null : submission.consignee_address_line2,
      consignee_city: consigneeSameAsBuyer ? null : submission.consignee_city,
      consignee_postcode: consigneeSameAsBuyer ? null : submission.consignee_postcode,
      consignee_country: consigneeSameAsBuyer ? null : submission.consignee_country,
      consignee_vat_eori_tax_no: consigneeSameAsBuyer ? null : submission.consignee_vat_eori_tax_no,
      consignee_contact_person: consigneeSameAsBuyer ? null : submission.consignee_contact_person,
      consignee_phone: consigneeSameAsBuyer ? null : submission.consignee_phone,
      consignee_email: consigneeSameAsBuyer ? null : submission.consignee_email,
    },
    user.id,
    clientUniqueNumber
  );

  await clientIntakeRepository.markConverted(id, clientId, user.id);
  // External QA report N-08: this action never reached the audit log, so
  // it never notified anyone either.
  await auditLogRepository.log(user.id, 'CLIENT_INTAKE_ACCEPTED', 'client_intake_submissions', id, null, 'pending', 'converted', null);
  const associateNote = await associateIntakeService.onAccepted(submission, clientId, user.id);

  flash.set(req, 'success', `Client created — Buyer Inquiry Ref ${clientUniqueNumber}. Proceed to create the order and generate the Quotation.${associateNote !== null ? ` ${associateNote}` : ''}`);
  res.redirect(`/clients/${clientId}`);
}

/**
 * 90-item backlog "resend-lost-intake-link flow": the correction link
 * issued at submit() time (clientIntakeController.issueCorrectionLink)
 * expires after 7 days with no recovery path — if the client never got
 * the email, or it expired before they got to it, the submission was
 * stuck pending forever with no way to correct it themselves. Re-issues
 * a fresh token/expiry and re-emails it, same staff-initiated
 * regenerate-and-send pattern as the PI-stage intake link
 * (ordersController.generatePiFormLink) and the Buyer Action link.
 */
async function resendLink(req, res) {
  if (!exportScope(res)) return;
  const user = req.user;
  const id = parseInt(req.params.id, 10) || 0;
  const submission = await clientIntakeRepository.find(id);

  if (!submission || submission.status !== 'pending') {
    flash.set(req, 'error', 'Submission not found, or already resolved.');
    res.redirect('/client-intake');
    return;
  }

  const link = await clientIntakeController.issueCorrectionLink(id, submission.email);

  await auditLogRepository.log(user.id, 'INTAKE_CORRECTION_LINK_RESENT', 'client_intake_submissions', id);
  flash.set(req, 'success', `Correction link resent to ${submission.email}: ${link}`);
  res.redirect('/client-intake');
}

async function reject(req, res) {
  if (!exportScope(res)) return;
  const user = req.user;
  const id = parseInt(req.params.id, 10) || 0;
  const reason = String(req.body.reason || '').trim();

  const reasonError = reasonValidator.check(reason);
  if (reasonError) {
    flash.set(req, 'error', reasonError);
    res.redirect('/client-intake');
    return;
  }

  // QA batch 2 (ORD-13): only a pending submission can be rejected — never one already accepted or rejected.
  const submission = await clientIntakeRepository.find(id);
  if (!submission || submission.status !== 'pending' || !(await clientIntakeRepository.markRejected(id, user.id, reason))) {
    flash.set(req, 'error', 'Submission not found, or already resolved.');
    res.redirect('/client-intake');
    return;
  }
  await associateIntakeService.onRejected(submission, reason, user.id);
  // External QA report N-08: this action never reached the audit log, so
  // it never notified anyone either.
  await auditLogRepository.log(user.id, 'CLIENT_INTAKE_REJECTED', 'client_intake_submissions', id, null, 'pending', 'rejected', reason);
  flash.set(req, 'success', 'Request rejected.');
  res.redirect('/client-intake');
}

module.exports = { index, accept, reject, resendLink, updateProspectForm, updateProspect };
