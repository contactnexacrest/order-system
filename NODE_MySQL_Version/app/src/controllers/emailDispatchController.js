'use strict';

const flash = require('../helpers/flash');
const documentRepository = require('../repositories/documentRepository');
const emailLogRepository = require('../repositories/emailLogRepository');
const emailTemplateRepository = require('../repositories/emailTemplateRepository');
const orderRepository = require('../repositories/orderRepository');
const emailDispatchService = require('../services/emailDispatchService');

// Port of App\Controllers\EmailDispatchController. Spec Section 10 — Email
// & Deferred Send System, Level 1 + Level 2.

/**
 * Level 1 — compose/preview screen for one document. Loading the page with
 * ?template_key=... also renders the exact merged subject/body that would
 * be queued — the spec's "Preview: exact watermarked PDF + email content +
 * recipient" before submission for Level-2 approval.
 */
async function compose(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const documentId = parseInt(req.params.documentId, 10);
  // QA Round 5, R5-23: an internal document (CAFIN, Supplier PO, BL
  // instructions, ...) can never be sent to the buyer, so its send
  // screen is never offered — same rule requestSend() enforces.
  const document = await documentRepository.find(documentId);
  if (!document || Number(document.order_id) !== orderId) {
    res.status(404).send('Document not found.');
    return;
  }
  if (Number(document.document_type_never_shown_to_buyer) === 1) {
    flash.set(req, 'error', `${document.document_type_name} is an internal document and can never be sent to the buyer.`);
    res.redirect(`/orders/${orderId}`);
    return;
  }
  await renderCompose(req, res, orderId, documentId);
}

/**
 * Same screen, no document — for a generic template (docs/schema.sql
 * Section AI's email template CRUD; e.g. a payment reminder) that isn't
 * tied to sending a specific buyer-facing PDF. Preview + copy only, no
 * approval-queue submission (see email/compose.njk).
 */
async function composeGeneric(req, res) {
  const orderId = parseInt(req.params.id, 10);
  await renderCompose(req, res, orderId, null);
}

async function renderCompose(req, res, orderId, documentId) {
  let templateKey = String(req.query.template_key || '').trim() || null;
  const document = documentId ? await documentRepository.find(documentId) : null;

  // docs/schema.sql Section AU: every seeded template_key follows the
  // convention send_{lowercase document_type_code} (send_qt, send_pi,
  // send_oc, send_ci, send_fdn, ...) — when the buyer-facing document being
  // sent is known and nothing was explicitly picked yet, try that exact
  // match so staff land on a ready preview instead of an empty "Select a
  // template…" dropdown. Silently falls back to the ordinary manual picker
  // if no template with that key exists yet (e.g. a document type nobody
  // has added a template for).
  if (!templateKey && document && document.document_type_code) {
    const guess = `send_${String(document.document_type_code).toLowerCase()}`;
    const guessedTemplate = await emailTemplateRepository.find(guess);
    if (guessedTemplate && guessedTemplate.is_active) {
      templateKey = guess;
    }
  }

  let preview = null;
  let previewError = null;
  if (templateKey) {
    try {
      preview = await emailDispatchService.buildPreview(orderId, documentId, templateKey, req.user.id);
    } catch (e) {
      previewError = e.message;
    }
  }

  res.renderView(
    'email/compose',
    {
      order: await orderRepository.find(orderId),
      document,
      orderId,
      documentId,
      templates: await emailTemplateRepository.all(),
      templateKey,
      preview,
      previewError,
    },
    'layout/base'
  );
}

/** Level 1 — submit for Level 2 approval. */
async function requestSend(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const documentId = parseInt(req.params.documentId, 10);
  const templateKey = String(req.body.template_key || '');
  const scheduledAtRaw = String(req.body.scheduled_at || '').trim(); // empty = immediate
  // <input type="datetime-local"> posts "YYYY-MM-DDTHH:MM" — normalize to a
  // MySQL DATETIME/TIMESTAMP-compatible string.
  const scheduledAt = scheduledAtRaw !== '' ? `${scheduledAtRaw.replace('T', ' ')}:00` : null;

  try {
    const result = await emailDispatchService.requestSend(orderId, documentId, templateKey, scheduledAt, req.user.id);
    if (result.dispatched && !result.sent && result.held) {
      flash.set(req, 'warning', emailDispatchService.heldMessage(result.held)); // QA MTX-003
    } else if (result.dispatched) {
      flash.set(req, result.sent ? 'success' : 'error', result.sent
        ? 'Sent immediately — the 2-level approval queue is currently switched off (Settings).'
        : 'Send attempted immediately (approval queue is off) but it failed — check Settings for the SMTP/mail configuration.');
    } else {
      flash.set(req, 'success', 'Send submitted for approval.');
    }
  } catch (e) {
    flash.setErrorFromException(req, e);
  }

  res.redirect(`/orders/${orderId}`);
}

/**
 * External QA report L-42: the generic counterpart to requestSend() above,
 * for the 4 templates not tied to any document (payment reminder,
 * shipment readiness, scanned BL copy, balance received) —
 * composeGeneric()'s preview screen used to dead-end here with no submit
 * route at all, so staff had to email these from outside the app with no
 * record of when (EM-NODOC).
 */
async function requestSendGeneric(req, res) {
  const orderId = parseInt(req.params.id, 10);
  const templateKey = String(req.body.template_key || '');
  const scheduledAtRaw = String(req.body.scheduled_at || '').trim();
  const scheduledAt = scheduledAtRaw !== '' ? `${scheduledAtRaw.replace('T', ' ')}:00` : null;

  try {
    const result = await emailDispatchService.requestSend(orderId, null, templateKey, scheduledAt, req.user.id);
    if (result.dispatched && !result.sent && result.held) {
      flash.set(req, 'warning', emailDispatchService.heldMessage(result.held)); // QA MTX-003
    } else if (result.dispatched) {
      flash.set(req, result.sent ? 'success' : 'error', result.sent
        ? 'Sent immediately — the 2-level approval queue is currently switched off (Settings).'
        : 'Send attempted immediately (approval queue is off) but it failed — check Settings for the SMTP/mail configuration.');
    } else {
      flash.set(req, 'success', 'Send submitted for approval.');
    }
  } catch (e) {
    flash.setErrorFromException(req, e);
  }

  res.redirect(`/orders/${orderId}`);
}

/** Level 2 — approval queue. Shows both awaiting-approval and already-approved-but-not-yet-sent rows, since both are still cancellable. */
async function approvalQueue(req, res) {
  const pending = await emailLogRepository.awaitingDispatch();
  // App audit 5 Dec 2026 (mockup a02): the two tabs — Waiting for you / Approved, not sent yet.
  res.renderView('email/approvals', {
    pending,
    waiting: pending.filter((r) => r.status === 'pending_approval'),
    approved: pending.filter((r) => r.status === 'approved'),
  }, 'layout/base');
}

async function approve(req, res) {
  const id = parseInt(req.params.emailLogId, 10);
  try {
    await emailDispatchService.approveSend(id, req.user.id);
    flash.set(req, 'success', 'Send approved — will go out once its scheduled time arrives (dispatched by the background job).');
  } catch (e) {
    flash.setErrorFromException(req, e);
  }
  // App audit 5 Dec 2026: back to the card, which is now on the "Approved, not sent yet" tab.
  res.redirect(`/email-approvals#email-${id}`);
}

/** 90-item backlog Phase 4: force an already-approved deferred send out now, instead of waiting for scheduled_at + the next job tick. */
async function sendNow(req, res) {
  const id = parseInt(req.params.emailLogId, 10);
  try {
    const sent = await emailDispatchService.sendNowOverride(id, req.user.id);
    if (!sent && emailDispatchService.dispatchState.lastHoldReason !== null) {
      flash.set(req, 'warning', emailDispatchService.heldMessage(emailDispatchService.dispatchState.lastHoldReason)); // QA MTX-003
    } else {
      flash.set(req, sent ? 'success' : 'error', sent ? 'Sent.' : 'Send attempted now but it failed — check the mail configuration in Settings.');
    }
  } catch (e) {
    flash.setErrorFromException(req, e);
  }
  res.redirect('/email-approvals');
}

async function reject(req, res) {
  const id = parseInt(req.params.emailLogId, 10);
  try {
    await emailDispatchService.rejectSend(id, req.user.id, String(req.body.reason || '').trim());
    flash.set(req, 'success', 'Send rejected.');
  } catch (e) {
    flash.setErrorFromException(req, e);
  }
  res.redirect('/email-approvals');
}

/**
 * Cancel a send still in its deferred window (pending_approval or approved,
 * not yet sent). Open to a Level-2 approver for any row, or to anyone else
 * only for a row they themselves requested — enforced in the service, not
 * by route-level permission, since ownership can't be checked until the
 * row is loaded. redirectTo is rebuilt from a validated integer order id
 * rather than trusted from the request body, so this can't be used as an
 * open redirect.
 */
async function cancel(req, res) {
  const id = parseInt(req.params.emailLogId, 10);
  const reason = String(req.body.reason || '').trim();
  const isApprover = !!(req.permissions && req.permissions.approve_email_send);

  let redirectTo = '/email-approvals';
  const orderId = parseInt(req.body.order_id, 10);
  if (Number.isInteger(orderId) && orderId > 0) {
    redirectTo = `/orders/${orderId}`;
  }

  try {
    await emailDispatchService.cancelSend(id, req.user.id, reason, isApprover);
    flash.set(req, 'success', 'Send cancelled before it went out.');
  } catch (e) {
    flash.setErrorFromException(req, e);
  }
  res.redirect(redirectTo);
}

module.exports = { compose, composeGeneric, requestSend, requestSendGeneric, approvalQueue, approve, sendNow, reject, cancel };
