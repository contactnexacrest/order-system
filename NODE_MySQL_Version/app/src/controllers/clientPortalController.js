'use strict';

const fs = require('fs');
const fieldValidator = require('../helpers/fieldValidator');
const orderStorage = require('../helpers/orderStorage');
const crypto = require('crypto');

const env = require('../config/env');
const flash = require('../helpers/flash');
const emailService = require('../services/emailService');
const passwordHash = require('../helpers/passwordHash');
const reasonValidator = require('../helpers/reasonValidator');
const clientPasswordResetTokenRepository = require('../repositories/clientPasswordResetTokenRepository');
const clientLoginRepository = require('../repositories/clientLoginRepository');
const clientPaymentReportRepository = require('../repositories/clientPaymentReportRepository');
const clientRepository = require('../repositories/clientRepository');
const companySettingsRepository = require('../repositories/companySettingsRepository');
const disputeRepository = require('../repositories/disputeRepository');
const orderComplaintRepository = require('../repositories/orderComplaintRepository');
const orderComplaintReplyRepository = require('../repositories/orderComplaintReplyRepository');
const orderFeedbackRepository = require('../repositories/orderFeedbackRepository');
const testimonialSuggestionService = require('../services/testimonialSuggestionService');
const documentRepository = require('../repositories/documentRepository');
const emailTemplateRepository = require('../repositories/emailTemplateRepository');
const fileStoreRepository = require('../repositories/fileStoreRepository');
const lookupRepository = require('../repositories/lookupRepository');
const orderBuyerPoDocumentRepository = require('../repositories/orderBuyerPoDocumentRepository');
const orderCommentRepository = require('../repositories/orderCommentRepository');
const orderOcAcknowledgmentRepository = require('../repositories/orderOcAcknowledgmentRepository');
const orderPaymentStatusRepository = require('../repositories/orderPaymentStatusRepository');
const orderProductRepository = require('../repositories/orderProductRepository');
const orderRepository = require('../repositories/orderRepository');
const associatePortalRepository = require('../repositories/associatePortalRepository');
const clientPortalView = require('../services/clientPortalView');
const documentDataAssembler = require('../services/documentDataAssembler');
const outsideDeviceService = require('../services/outsideDeviceService');
const db = require('../config/db');
const orderReorderRequestRepository = require('../repositories/orderReorderRequestRepository');
const auditLogRepository = require('../repositories/auditLogRepository');
const permissionRepository = require('../repositories/permissionRepository');
const notificationRepository = require('../repositories/notificationRepository');
const clientPortalService = require('../services/clientPortalService');
const twoFactorService = require('../services/twoFactorService');
const buyerActionService = require('../services/buyerActionService');
const documentGenerationService = require('../services/documentGenerationService');
const orderCommentService = require('../services/orderCommentService');
const orderComplaintService = require('../services/orderComplaintService');
const passwordPolicyService = require('../services/passwordPolicyService');
const fileUploadService = require('../services/fileUploadService');
const workingDaysCalculator = require('../services/workingDaysCalculator');
const { todayIst, formatForDb } = require('../helpers/dbDateTime');

function todayYmd() {
  return todayIst();
}


/**
 * Port of App\Controllers\ClientPortalController. The client-facing
 * portal — structurally separate screens from the staff app (own layout,
 * own nav, own session key via clientPortalService). Read-only for the
 * client's own profile/order data throughout (no editing, no audit
 * visibility) — the exceptions are the client's own password;
 * reportPayment(), which is purely an informational note to staff and
 * never writes to the order/payment records itself; and acknowledgeOc(),
 * the one real state change a client can trigger, gated to only ever
 * move the Stage 4->5 gate forward, never anything else.
 */

function showLogin(req, res) {
  if (clientPortalService.currentClientId(req)) {
    res.redirect('/client');
    return;
  }
  res.renderView('client_portal/login', {}, 'layout/bare');
}

async function login(req, res) {
  const email = String(req.body.email || '').trim().toLowerCase();
  const password = String(req.body.password || '');

  const result = await clientPortalService.attemptLogin(req, email, password);

  switch (result.status) {
    case 'ok': // D-463: a remembered device — signed in without a code
      res.redirect(result.force_password_change ? '/client/account' : '/client');
      return;
    case 'requires_code':
      // D-265: the buyer finishes signing in with the 6-digit code e-mailed to them.
      req.session._client_2fa_dev_code = result.dev_code || '';
      res.redirect('/client/login/code');
      return;
    case 'too_many_codes': // HNT-L04: at most 5 codes in 15 minutes
      flash.set(req, 'error', twoFactorService.TOO_MANY_CODES_MESSAGE);
      break;
    case 'locked_out':
      flash.set(req, 'error', `Too many failed attempts. Try again after ${result.locked_until}.`);
      break;
    case 'account_disabled':
      flash.set(req, 'error', 'This account is disabled. Contact NexaCrest if you believe this is a mistake.');
      break;
    default:
      flash.set(req, 'error', 'Incorrect email or password.');
  }
  res.redirect('/client/login');
}

/** D-265: the code screen. */
function showLoginCode(req, res) {
  if (!twoFactorService.pendingUserId(req, 'client')) {
    res.redirect('/client/login');
    return;
  }
  res.renderView('client_portal/login_code', { devCode: req.session._client_2fa_dev_code || '' }, 'layout/bare');
}

async function verifyLoginCode(req, res) {
  const result = await clientPortalService.completeLogin(req, String(req.body.code || '').trim(), res);
  if (result.status === 'ok') {
    delete req.session._client_2fa_dev_code;
    res.redirect(result.force_password_change ? '/client/account' : '/client');
    return;
  }
  if (result.status === 'invalid_code') {
    flash.set(req, 'error', 'That code is wrong or too old. Please try again, or ask for a new code.');
    res.redirect('/client/login/code');
    return;
  }
  delete req.session._client_2fa_dev_code;
  flash.set(req, 'error', 'That code can no longer be used. Please sign in again to get a new one.');
  res.redirect('/client/login');
}

async function resendLoginCode(req, res) {
  const r = await twoFactorService.resend(req, 'client');
  if (r.status === 'none') {
    res.redirect('/client/login');
    return;
  }
  if (r.status === 'too_soon') {
    flash.set(req, 'error', `Please wait ${r.wait} second(s) before asking for a new code.`);
  } else if (r.status === 'too_many') {
    flash.set(req, 'error', twoFactorService.TOO_MANY_CODES_MESSAGE); // HNT-L04
  } else {
    req.session._client_2fa_dev_code = r.dev_code || '';
    flash.set(req, 'success', 'A new code has been sent to your e-mail.');
  }
  res.redirect('/client/login/code');
}

async function logout(req, res) {
  await clientPortalService.logout(req);
  res.redirect('/client/login');
}

/**
 * docs/schema.sql Section AV — ends a staff-started impersonation and
 * returns the staff member to that client's own staff-side page. Their
 * own staff session (preserved through regeneratePreserving() the whole
 * time) is still intact, so this is "stop viewing as the client", not a
 * logout. No permission gate here deliberately — matches /client/logout
 * — the worst case of calling this with nothing to end is a no-op
 * redirect to /client/login.
 */
async function endImpersonation(req, res) {
  const clientId = await clientPortalService.endImpersonation(req);
  res.redirect(clientId ? `/clients/${clientId}` : '/client/login');
}

async function showForgotPassword(req, res) {
  res.renderView('client_portal/forgot_password', {}, 'layout/bare');
}

/**
 * Port of ClientPortalController::forgotPassword() (PHP). 90-item backlog
 * #88: the client portal had no self-service password recovery at all —
 * client_password_reset_tokens and clientPasswordResetTokenRepository
 * already existed (built for the initial "set your password" email) but
 * nothing ever let a client who forgot their password request a fresh
 * one. Mirrors authController.forgotPassword() exactly: a generic "if
 * that address exists..." response regardless of whether the email
 * matched, reusing the same /client/set-password/{token} flow and token
 * table the original provisioning email already uses.
 */
async function forgotPassword(req, res) {
  const email = String(req.body.email || '').trim().toLowerCase();
  const genericMessage = `If we have an account for ${email}, we have sent a password reset link to it. The link works for 72 hours.`;

  const emailValid = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);
  // QA Round 5: a blank or malformed address is answered on the form
  // ("If  matches an account…" read oddly). This only checks the format,
  // so it still never reveals whether an account exists.
  if (email === '' || !emailValid) {
    flash.set(req, 'error', email === '' ? 'Enter your e-mail address.' : 'Enter a valid e-mail address.');
    res.redirect('/client/forgot-password');
    return;
  }

  const login = await clientLoginRepository.findByEmail(email);

  if (login && login.client_is_active && login.is_active) {
    if ((await clientPasswordResetTokenRepository.countRecentForClient(login.client_id, 60)) < 5) {
      const rawToken = crypto.randomBytes(32).toString('hex');
      const tokenHash = crypto.createHash('sha256').update(rawToken).digest('hex');
      // External QA report L-21/L-02: toISOString() is always UTC — see
      // dbDateTime.formatForDb()'s docblock.
      const expiresAt = formatForDb(new Date(Date.now() + 72 * 3600000));
      const ip = req.ip || null;

      await clientPasswordResetTokenRepository.create(login.client_id, tokenHash, expiresAt, ip);

      const resetUrl = `${env.get('APP_URL', '').replace(/\/+$/, '')}/client/set-password/${rawToken}`;

      // 90-item backlog #37: admin-editable (Admin > Settings > Email
      // Templates) — this exact original wording is the fallback.
      const rendered = await emailTemplateRepository.renderOrDefault(
        'client_portal_password_reset',
        { '{email}': email, '{reset_link}': resetUrl },
        'Reset your NexaCrest order portal password',
        'Hello,\n\n'
          + 'Someone asked to reset the password of your NexaCrest buyer account ({email}).\n\n'
          + 'To set a new password, open this link within 72 hours:\n{reset_link}\n\n'
          + "If you didn't request this, you can ignore this email — your password will not be changed."
      );

      await emailService.sendPlainText(email, rendered.subject, rendered.body, { isSecurityEmail: true, kind: 'forgot_password', audience: 'buyer' });
      await auditLogRepository.log(null, 'CLIENT_PASSWORD_RESET_REQUESTED', 'clients', login.client_id, null, null, null, `Requested from IP ${ip}`);
    }
  }

  flash.set(req, 'success', genericMessage);
  res.redirect('/client/login');
}

async function showSetPassword(req, res) {
  const token = String(req.params.token || '');
  const row = await clientPasswordResetTokenRepository.findValidByHash(crypto.createHash('sha256').update(token).digest('hex'));
  if (!row) {
    flash.set(req, 'error', 'This link is invalid or has expired. Contact NexaCrest for a new one.');
    res.redirect('/client/login');
    return;
  }
  res.renderView('client_portal/set_password', { token, email: row.client_email }, 'layout/bare');
}

async function setPassword(req, res) {
  const token = String(req.params.token || '');
  const row = await clientPasswordResetTokenRepository.findValidByHash(crypto.createHash('sha256').update(token).digest('hex'));
  if (!row) {
    flash.set(req, 'error', 'This link is invalid or has expired. Contact NexaCrest for a new one.');
    res.redirect('/client/login');
    return;
  }

  const newPassword = String(req.body.new_password || '');
  const confirm = String(req.body.confirm_password || '');
  const policyError = await passwordPolicyService.validate(newPassword);
  if (policyError !== null) {
    flash.set(req, 'error', policyError);
    res.redirect(`/client/set-password/${token}`);
    return;
  }
  if (newPassword !== confirm) {
    flash.set(req, 'error', 'Passwords do not match.');
    res.redirect(`/client/set-password/${token}`);
    return;
  }

  await clientPortalService.changePassword(row.client_id, newPassword);
  await clientPasswordResetTokenRepository.markUsed(row.id);
  await clientPasswordResetTokenRepository.invalidateAllForClient(row.client_id);

  flash.set(req, 'success', 'Password set. Sign in below.');
  res.redirect('/client/login');
}

async function dashboard(req, res) {
  const clientId = clientPortalService.currentClientId(req);
  const client = await clientPortalService.currentClient(req);
  const historyHidden = !(await clientRepository.orderHistoryVisible(client));
  const orders = await orderRepository.forClient(clientId, historyHidden);
  const downloadsHidden = !(await clientRepository.documentDownloadsVisible(client));
  // D-471: per order — product, progress track and what waits for the buyer; "Latest from us" across orders.
  const todo = [];
  const perOrder = [];
  for (const o of orders) {
    const w = await waitingFor(o);
    o.waiting = w;
    o.product_line = clientPortalView.productLine(await orderProductRepository.forOrder(o.id));
    o.track = clientPortalView.track(o);
    o.waiting_chip = clientPortalView.waitingChip(w);
    for (const item of w) todo.push({ ...item, order_id: o.id, order_reference: String(o.order_reference || '') });
    if (!['cancelled', 'lost'].includes(o.status)) {
      perOrder.push({ order: o, documents: await documentRepository.customerFacingForOrder(o.id), comments: await orderCommentRepository.forOrder(o.id) });
    }
  }
  res.renderView('client_portal/dashboard', {
    client,
    orderGroups: groupOrdersByClientFacingStatus(orders),
    orderCount: orders.length,
    historyHidden,
    todo,
    latest: clientPortalView.latest(perOrder, downloadsHidden),
    steps: clientPortalView.STEPS,
    company: await documentDataAssembler.companyBlock(),
  }, 'layout/client');
}

/** D-471: what waits for the buyer on one order (see clientPortalView.waiting). */
async function waitingFor(order) {
  const id = order.id;
  const ps = await orderPaymentStatusRepository.find(id);
  return clientPortalView.waiting(
    order,
    await ocAcknowledgmentFor(id),
    (await orderBuyerPoDocumentRepository.forOrder(id)).length,
    !!ps && ps.advance_cleared_at !== null,
    await clientPortalService.paymentReportRefusal(order),
    await clientPaymentReportRepository.forOrder(id),
    (await orderFeedbackRepository.find(id)) || null,
  );
}

/**
 * User-reported batch item 10 — the acknowledgement row is made lazily once the OC counts as issued
 * (approved while e-mail is off, sent while it is on), the same rule the Stage 4 gate applies.
 */
async function ocAcknowledgmentFor(orderId) {
  let ack = await orderOcAcknowledgmentRepository.find(orderId);
  if (!ack) {
    const ocDoc = await documentRepository.findLatestForOrderAndTypeCode(orderId, 'OC');
    if (ocDoc && !(await documentGenerationService.stageDocumentBlockedBy(orderId, 4)).length) {
      await orderOcAcknowledgmentRepository.ensureRowExists(orderId, ocDoc.id);
      ack = await orderOcAcknowledgmentRepository.find(orderId);
    }
  }
  return ack || null;
}

/**
 * A lightweight "group by status" split for the client's own My Orders
 * list — not a full Kanban board (the client portal stays the simple
 * list it is), just a quick visual split once a client has more than a
 * couple of orders on file. Grouped by the client-FACING label
 * (docs/schema.sql Section BU), not the raw status, so shipped_docs_sent
 * and complete share one "Complete" group rather than rendering as two
 * separate ones — the client was never meant to see that internal
 * distinction at all, let alone as two buckets. Only labels that
 * actually have an order are returned, in this fixed, most-relevant-
 * first order; a future status not in this list still renders, appended
 * at the end.
 */
function groupOrdersByClientFacingStatus(orders) {
  // D-330: the buyer never sees the word "lost" — such an order "did not go ahead".
  // D-471: shipped orders are "Shipped" (the buyer's own step name), was "Complete".
  const clientStatusLabels = { shipped_docs_sent: 'Shipped', complete: 'Shipped', lost: 'Did not go ahead' };
  const labelOrder = ['Active', 'Shipped', 'Disputed', 'Did not go ahead', 'Cancelled'];

  const grouped = {};
  for (const o of orders) {
    // D-330: the stage in the buyer's words (the associate portal's mapping), never our internal step name.
    o.buyer_stage = associatePortalRepository.stageLabel(o);
    const label = clientStatusLabels[o.status] || (o.status.charAt(0).toUpperCase() + o.status.slice(1));
    if (!grouped[label]) grouped[label] = [];
    grouped[label].push(o);
  }

  const seen = new Set();
  const orderedLabels = [];
  for (const label of labelOrder) {
    if (grouped[label] && !seen.has(label)) { orderedLabels.push(label); seen.add(label); }
  }
  for (const label of Object.keys(grouped)) {
    if (!seen.has(label)) { orderedLabels.push(label); seen.add(label); }
  }

  return orderedLabels.map((label) => ({ label, orders: grouped[label] }));
}

async function showOrder(req, res) {
  const clientId = clientPortalService.currentClientId(req);
  const orderId = parseInt(req.params.id, 10) || 0;
  const order = await orderRepository.find(orderId);

  // Ownership check — the one thing this whole controller exists to
  // enforce: a client can never reach another client's order by
  // guessing/changing the id in the URL. Treated identically to "not
  // found" so no information about other clients' orders leaks.
  if (!order || order.client_id !== clientId) {
    res.status(404).send('Order not found.');
    return;
  }

  const paymentStatus = await orderPaymentStatusRepository.find(orderId);

  const ocAcknowledgment = await ocAcknowledgmentFor(orderId);
  const waiting = await waitingFor(order); // D-471

  const client = await clientPortalService.currentClient(req);

  res.renderView('client_portal/order_show', {
    client,
    order,
    paymentReportRefusal: await clientPortalService.paymentReportRefusal(order),
    oldCommentBody: String((flash.pullOld(req) || {}).body || ''),
    products: await orderProductRepository.forOrder(orderId),
    totalFobValue: await orderProductRepository.totalFobValue(orderId),
    documents: await documentRepository.customerFacingForOrder(orderId),
    // External QA report M-02: global + per-client download visibility,
    // independent of the order-history one above.
    downloadsHidden: !(await clientRepository.documentDownloadsVisible(client)),
    paymentReports: await clientPaymentReportRepository.forOrder(orderId),
    ocAcknowledgment,
    comments: await orderCommentRepository.forOrder(orderId),
    buyerPoDocuments: await orderBuyerPoDocumentRepository.forOrder(orderId),
    // 90-item backlog #19: gates the self-upload form below once the
    // advance has cleared — see buyerActionService.uploadBuyerPo(), which
    // this page's own form submits to.
    advanceCleared: !!paymentStatus && paymentStatus.advance_cleared_at !== null,
    orderFeedback: await orderFeedbackRepository.find(orderId),
    testimonialSuggestion: await testimonialSuggestionService.forOrder(orderId),
    orderComplaints: await complaintsWithReplies(orderId),
    // D-471: what waits for the buyer, the track and the "Next:" line.
    waiting,
    nextLine: clientPortalView.nextLine(order, waiting),
    steps: clientPortalView.STEPS,
    track: clientPortalView.track(order),
    stageLabel: associatePortalRepository.stageLabel(order),
    productLine: clientPortalView.productLine(await orderProductRepository.forOrder(orderId)),
    poNumber: clientPortalView.poNumber(order),
    qty: clientPortalView.qty,
    company: await documentDataAssembler.companyBlock(),
  }, 'layout/client');
}

/** each complaint plus its 'replies' array. */
async function complaintsWithReplies(orderId) {
  const complaints = await orderComplaintRepository.forOrder(orderId);
  for (const c of complaints) {
    c.replies = await orderComplaintReplyRepository.forComplaint(c.id);
  }
  return complaints;
}

/**
 * Lets the client attach their own scanned/signed copy of the Buyer PO at
 * any time — a self-service supplement to the staff-side upload
 * (ordersController.uploadBuyerPoDocument), sharing the same
 * order_buyer_po_documents table so every copy, staff- or client-uploaded,
 * shows up in one place with full version history (never overwrites a
 * prior upload).
 */
async function uploadBuyerPo(req, res) {
  const clientId = clientPortalService.currentClientId(req);
  const orderId = parseInt(req.params.id, 10) || 0;
  const order = await orderRepository.find(orderId);
  if (!order || order.client_id !== clientId) {
    res.status(404).send('Order not found.');
    return;
  }

  // 90-item backlog #75: shared with the no-login buyerActionController
  // route — see buyerActionService's docblock.
  const result = await buyerActionService.uploadBuyerPo(req, order);
  flash.set(req, result.ok ? 'success' : 'error', result.message);
  res.redirect(`/client/orders/${orderId}`);
}

/**
 * Order-Edit feature — a client wants to place a repeat order from one
 * they've already placed, even long after it closed. Pre-fills the form
 * from this order's own product lines; the client may edit, remove, or
 * add lines before submitting. Never becomes a live order itself — lands
 * in the staff reorder-request review queue exactly like the intake
 * queues (see reorderRequestController).
 */
async function showReorderForm(req, res) {
  const clientId = clientPortalService.currentClientId(req);
  const orderId = parseInt(req.params.id, 10) || 0;
  const order = await orderRepository.find(orderId);
  if (!order || order.client_id !== clientId) {
    res.status(404).send('Order not found.');
    return;
  }

  // Buyer-portal fixes (7 Nov 2026): the earlier order's unit is matched whatever its case or spacing
  // ("sqm" = "SQM"); a unit not in the list is never swapped for the default (PCS) — the buyer picks.
  const units = await lookupRepository.dropdownOptions('unit');
  const unitKey = (v) => String(v == null ? '' : v).replace(/\s+/g, '').toUpperCase();
  const products = (await orderProductRepository.forOrder(orderId)).map((p) => {
    const unitText = String(p.unit == null ? '' : p.unit).trim();
    const match = unitText === '' ? null : units.find((o) => unitKey(o.option_value) === unitKey(unitText));
    return { ...p, unitText, unitPick: match ? match.option_value : null, unitUnknown: unitText !== '' && !match };
  });

  res.renderView('client_portal/reorder', {
    client: await clientPortalService.currentClient(req),
    order,
    products,
    units,
    surfaceFinishes: await lookupRepository.dropdownOptions('surface_finish'),
  }, 'layout/client');
}

async function submitReorder(req, res) {
  const clientId = clientPortalService.currentClientId(req);
  const orderId = parseInt(req.params.id, 10) || 0;
  const order = await orderRepository.find(orderId);
  if (!order || order.client_id !== clientId) {
    res.status(404).send('Order not found.');
    return;
  }

  const body = req.body;
  const hasAtLeastOneProduct = Object.values(body.product_description || {}).some((d) => String(d || '').trim() !== '');
  if (!hasAtLeastOneProduct) {
    flash.set(req, 'error', 'At least one product line (with a description) is required.');
    res.redirect(`/client/orders/${orderId}/reorder`);
    return;
  }

  // D-338 (1a): "As per annexure" — never with "Quantity not decided yet", and the quantity stays required.
  {
    let lineCheck = 0;
    for (const i of Object.keys(body.product_description || {})) {
      if (String(body.product_description[i] || '').trim() === '') continue;
      lineCheck++;
      const annexureError = require('../services/annexureChoice').reorderLineError(lineCheck, !!(body.product_as_per_annexure || {})[i],
        !!(body.product_quantity_tbc || {})[i], String((body.product_quantity || {})[i] || ''), 'Quantity not decided yet');
      if (annexureError !== null) {
        flash.set(req, 'error', annexureError);
        res.redirect(`/client/orders/${orderId}/reorder`);
        return;
      }
    }
  }

  const notes = String(body.notes || '').trim() || null;
  const requestId = await orderReorderRequestRepository.create(clientId, orderId, notes);

  let lineNo = 1;
  for (const i of Object.keys(body.product_description || {})) {
    const description = String(body.product_description[i] || '').trim();
    if (description === '') continue;
    const perAnnexure = !!(body.product_as_per_annexure || {})[i];
    await orderReorderRequestRepository.addProductLine(
      requestId,
      lineNo++,
      description,
      perAnnexure ? null : (String((body.product_dimensions || {})[i] || '').trim() || null),
      String((body.product_finish || {})[i] || '').trim() || null,
      String((body.product_quantity || {})[i] || '').trim() || null,
      !!(body.product_quantity_tbc || {})[i],
      String((body.product_unit || {})[i] || '').trim() || null,
      null, // pricing is never client-set — staff fills it in when reviewing
      null, // HS code likewise — staff confirms/assigns from the master list on review
      perAnnexure
    );
  }

  // D-281: in-app as before; e-mailed only to the department on the order (no order: its manager).
  {
    const staffRouting = require('../services/staffRouting');
    await notificationRepository.notifyRouted(await permissionRepository.usersWithPermission('manage_orders'), (await staffRouting.forOrder(Number(orderId), staffRouting.departmentFor('reorder_request_submitted'))).email, 'reorder_request_submitted', orderId, `Client submitted a reorder request based on order ${order.order_reference}.`);
  }
  await auditLogRepository.log(null, 'REORDER_REQUEST_SUBMITTED', 'orders', orderId, null, null, null, 'Reorder request submitted by the client via the client portal.');

  flash.set(req, 'success', 'Reorder request submitted — our team will review it and confirm the new order with you shortly.');
  res.redirect(`/client/orders/${orderId}`);
}

/** docs/schema.sql Section AI — the client's side of the order progress chat. */
async function postComment(req, res) {
  const clientId = clientPortalService.currentClientId(req);
  const orderId = parseInt(req.params.id, 10) || 0;
  const order = await orderRepository.find(orderId);
  if (!order || order.client_id !== clientId) {
    res.status(404).send('Order not found.');
    return;
  }

  const body = String(req.body.body || '').trim();
  try {
    const subPath = orderStorage.folder(order, 'order_updates');
    const fileIds = await fileUploadService.handleMultipleUploads(
      req,
      'attachments',
      'order_comment_media',
      subPath,
      clientId,
      orderId,
      null,
      'Buyer',
      'Order Update Attachment'
    );
    await orderCommentService.postAsClient(orderId, clientId, body !== '' ? body : null, fileIds);
    flash.set(req, 'success', 'Message sent.');
  } catch (e) {
    flash.setErrorFromException(req, e);
  }
  res.redirect(`/client/orders/${orderId}#order-updates`);
}

/** Client download of a comment attachment — same ownership check as every other client-facing file. */
async function downloadCommentAttachment(req, res) {
  const clientId = clientPortalService.currentClientId(req);
  const orderId = parseInt(req.params.id, 10) || 0;
  const fileId = parseInt(req.params.fileId, 10) || 0;
  const order = await orderRepository.find(orderId);
  if (!order || order.client_id !== clientId) {
    res.status(404).send('Order not found.');
    return;
  }

  const file = await orderCommentRepository.findAttachmentForOrder(fileId, orderId);
  if (!file || !fs.existsSync(file.server_path)) {
    res.status(404).send('File not found.');
    return;
  }
  const safeDownloadName = file.original_filename.replace(/[\x00-\x1F\x7F"/\\]/g, '');
  res.setHeader('Content-Type', file.mime_type || 'application/octet-stream');
  res.setHeader('Content-Disposition', `attachment; filename="${safeDownloadName}"`);
  fs.createReadStream(file.server_path).pipe(res);
}

/** A client's own previously-uploaded payment screenshot — same ownership-check pattern as downloadCommentAttachment(). */
async function downloadPaymentScreenshot(req, res) {
  const clientId = clientPortalService.currentClientId(req);
  const orderId = parseInt(req.params.id, 10) || 0;
  const reportId = parseInt(req.params.reportId, 10) || 0;
  const order = await orderRepository.find(orderId);
  if (!order || order.client_id !== clientId) {
    res.status(404).send('Order not found.');
    return;
  }

  const report = await clientPaymentReportRepository.find(reportId);
  if (!report || report.order_id !== orderId || !report.screenshot_file_id) {
    res.status(404).send('Attachment not found.');
    return;
  }

  const file = await fileStoreRepository.find(report.screenshot_file_id);
  if (!file || !fs.existsSync(file.server_path)) {
    res.status(404).send('File is missing from storage.');
    return;
  }
  const safeDownloadName = file.original_filename.replace(/[\x00-\x1F\x7F"/\\]/g, '');
  res.setHeader('Content-Type', file.mime_type || 'application/octet-stream');
  res.setHeader('Content-Disposition', `attachment; filename="${safeDownloadName}"`);
  fs.createReadStream(file.server_path).pipe(res);
}

/**
 * Client's own "I've paid" note — transaction ref + optional screenshot
 * of the remittance advice. Purely informational (docs/schema.sql
 * Section AD): staff still verify the real bank statement by hand before
 * recording the payment the normal way; nothing here ever touches
 * order_payment_status or unlocks a stage gate.
 */
async function reportPayment(req, res) {
  const clientId = clientPortalService.currentClientId(req);
  const orderId = parseInt(req.params.id, 10) || 0;
  const order = await orderRepository.find(orderId);
  if (!order || order.client_id !== clientId) {
    res.status(404).send('Order not found.');
    return;
  }

  const refusal = await clientPortalService.paymentReportRefusal(order);
  if (refusal) {
    flash.set(req, 'error', refusal);
    res.redirect(`/client/orders/${orderId}`);
    return;
  }
  const paymentType = String(req.body.payment_type || '');
  const transactionRef = String(req.body.transaction_ref || '').trim();
  if (!['advance', 'balance', 'freight'].includes(paymentType) || transactionRef === '') {
    flash.set(req, 'error', 'Choose which payment this is, and enter the bank reference number.');
    res.redirect(`/client/orders/${orderId}`);
    return;
  }
  // QA Round 6, R6-N19/N20/N21: an amount above 0 that can be stored, and a
  // real payment date that is not in the future.
  const reportError = fieldValidator.reportedPayment(req.body.amount, req.body.payment_date);
  if (reportError !== null) {
    flash.set(req, 'error', reportError);
    res.redirect(`/client/orders/${orderId}`);
    return;
  }

  let screenshotFileId = null;
  if (req.file) {
    try {
      screenshotFileId = await fileUploadService.handleUpload(
        req,
        'screenshot',
        'received_remittance',
        orderStorage.folder(order, 'payments'),
        clientId,
        orderId,
        null,
        null,
        'Client (self-reported)',
        'Client payment self-report screenshot'
      );
    } catch (e) {
      flash.setErrorFromException(req, e);
      res.redirect(`/client/orders/${orderId}`);
      return;
    }
  }

  const amount = String(req.body.amount || '').trim();
  const paymentDate = String(req.body.payment_date || '').trim();
  await clientPaymentReportRepository.create(
    orderId,
    paymentType,
    transactionRef,
    String(req.body.payer_bank_details || '').trim() || null,
    amount !== '' ? parseFloat(amount) : null,
    paymentDate !== '' ? paymentDate : null,
    screenshotFileId
  );
  // External QA report L-30/M-07: same missing-notification gap as
  // buyerActionService.reportAdvancePayment() — see its own comment.
  await notificationRepository.notifyOrderTeam(orderId, 'client_payment_reported', `The buyer reported a ${paymentType} payment on order ${order.order_reference} — verify it against the bank statement.`);
  await auditLogRepository.log(null, 'CLIENT_PAYMENT_REPORTED', 'orders', orderId, 'payment_type', null, paymentType, `Client self-reported a ${paymentType} payment: ref ${transactionRef}.`);

  flash.set(req, 'success', 'Thank you — we have noted your payment details. Our team will verify this against our bank statement and update your order.');
  res.redirect(`/client/orders/${orderId}`);
}

/**
 * The client's own Order Confirmation acknowledgment — the single button
 * offered (docs/schema.sql Section AE). Deliberately no decline/dispute
 * option here: raising doubt at this exact step isn't the confirmed
 * design, and a genuine dispute has its own channel (the per-order
 * dispute button, where enabled) once the order is further along.
 */
async function acknowledgeOc(req, res) {
  const clientId = clientPortalService.currentClientId(req);
  const orderId = parseInt(req.params.id, 10) || 0;
  const order = await orderRepository.find(orderId);
  if (!order || order.client_id !== clientId) {
    res.status(404).send('Order not found.');
    return;
  }

  // 90-item backlog #75: shared with the no-login buyerActionController
  // route — see buyerActionService's docblock.
  const result = await buyerActionService.acknowledgeOc(orderId);
  flash.set(req, result.ok ? 'success' : 'error', result.message);
  res.redirect(`/client/orders/${orderId}`);
}

/**
 * docs/schema.sql Section AF — only reachable when staff have switched
 * the per-order flag on; re-checked here server-side (not just hidden in
 * the view) so a client can't file one on an order it wasn't enabled for
 * by guessing the URL.
 */
async function raiseDispute(req, res) {
  const clientId = clientPortalService.currentClientId(req);
  const orderId = parseInt(req.params.id, 10) || 0;
  const order = await orderRepository.find(orderId);
  if (!order || order.client_id !== clientId) {
    res.status(404).send('Order not found.');
    return;
  }
  if (order.dispute_button_visible_to_client !== 1) {
    flash.set(req, 'error', 'You cannot ask to cancel this order here. Please send our team a message.');
    res.redirect(`/client/orders/${orderId}`);
    return;
  }

  const description = String(req.body.description || '').trim();
  if (description === '') {
    flash.set(req, 'error', 'Please describe the issue before submitting.');
    res.redirect(`/client/orders/${orderId}`);
    return;
  }

  const noticeDate = todayYmd();
  const responseDays = parseInt((await companySettingsRepository.get('dispute_response_days_n')) || '10', 10);
  const responseDueDate = await workingDaysCalculator.addWorkingDays(noticeDate, responseDays);
  const disputeId = await disputeRepository.create(orderId, noticeDate, 'Buyer (via client portal)', description, null, responseDueDate);
  // External QA report N-07: this only ever wrote the audit log (the
  // catch-all notification email), so the one team actually responsible
  // for disputes — manage_disputes holders — never got a targeted
  // in-app alert, same dual-channel pattern submitFeedback() above
  // already uses for manage_orders.
  // D-281: in-app as before; e-mailed only to the department on the order (no order: its manager).
  {
    const staffRouting = require('../services/staffRouting');
    await notificationRepository.notifyRouted(await permissionRepository.usersWithPermission('manage_disputes'), (await staffRouting.forOrder(Number(orderId), staffRouting.departmentFor('dispute_raised'))).email, 'dispute_raised', orderId, `Client raised a dispute on order ${order.order_reference}.`);
  }
  await auditLogRepository.log(null, 'DISPUTE_RAISED', 'disputes', disputeId, null, null, description, 'Raised by the client via the client portal.');

  flash.set(req, 'success', `We have received your request. Our team will reply by ${responseDueDate}.`);
  res.redirect(`/client/orders/${orderId}`);
}

/**
 * docs/schema.sql Section BX — a Complaint / Process Issue, not a
 * Dispute: no refund/cancellation intent, always available on any
 * order regardless of the dispute_button_visible_to_client toggle.
 */
async function raiseComplaint(req, res) {
  const clientId = clientPortalService.currentClientId(req);
  const orderId = parseInt(req.params.id, 10) || 0;
  const order = await orderRepository.find(orderId);
  if (!order || order.client_id !== clientId) {
    res.status(404).send('Order not found.');
    return;
  }

  const description = String(req.body.description || '').trim();
  if (description === '') {
    flash.set(req, 'error', 'Please describe the issue before submitting.');
    res.redirect(`/client/orders/${orderId}`);
    return;
  }

  await orderComplaintService.raiseAsClient(orderId, clientId, description);

  flash.set(req, 'success', 'Thank you. We have received your message and our team will reply.');
  res.redirect(`/client/orders/${orderId}`);
}

async function postComplaintReply(req, res) {
  const clientId = clientPortalService.currentClientId(req);
  const orderId = parseInt(req.params.id, 10) || 0;
  const complaintId = parseInt(req.params.complaintId, 10) || 0;
  const order = await orderRepository.find(orderId);
  if (!order || order.client_id !== clientId) {
    res.status(404).send('Order not found.');
    return;
  }
  const complaint = await orderComplaintRepository.find(complaintId);
  if (!complaint || complaint.order_id !== orderId || complaint.client_id !== clientId) {
    res.status(404).send('Complaint not found.');
    return;
  }

  const body = String(req.body.body || '').trim();
  if (body === '') {
    flash.set(req, 'error', 'Write a message before posting.');
    res.redirect(`/client/orders/${orderId}`);
    return;
  }

  await orderComplaintService.replyAsClient(complaintId, clientId, body);

  flash.set(req, 'success', 'Your message has been sent.');
  res.redirect(`/client/orders/${orderId}`);
}

/**
 * docs/schema.sql Section BV — export process step 14. Resubmission is
 * allowed (upsert), not a one-shot submission — there's no stated reason
 * to stop a client revising their own rating/comments.
 */
async function submitFeedback(req, res) {
  const clientId = clientPortalService.currentClientId(req);
  const orderId = parseInt(req.params.id, 10) || 0;
  const order = await orderRepository.find(orderId);
  if (!order || order.client_id !== clientId) {
    res.status(404).send('Order not found.');
    return;
  }

  // External QA report N-12: step 14 is a post-shipment step — feedback
  // on an order that's still active (production/shipping in progress)
  // asks the client to rate work that isn't finished yet. Same status
  // pair addExportBenefit() already gates on.
  if (!['shipped_docs_sent', 'complete'].includes(order.status)) {
    flash.set(req, 'error', "You can leave a review after we send you the shipping documents for this order.");
    res.redirect(`/client/orders/${orderId}`);
    return;
  }

  const rating = parseInt(req.body.rating, 10);
  if (!Number.isInteger(rating) || rating < 1 || rating > 5) {
    flash.set(req, 'error', 'Please choose a rating between 1 and 5 stars.');
    res.redirect(`/client/orders/${orderId}`);
    return;
  }
  const comments = String(req.body.comments || '').trim() || null;

  await orderFeedbackRepository.upsert(orderId, clientId, rating, comments);

  // "SYSTEM MUST SEND NOTIFICATION FOR ALL ACTIONS ... THIS IS NON
  // NEGOTIABLE" — same dual-channel pattern as
  // orderCommentService.postAsClient(): an in-app notification per
  // manage_orders holder, plus the catch-all email via the audit log.
  // D-281: in-app as before; e-mailed only to the department on the order (no order: its manager).
  {
    const staffRouting = require('../services/staffRouting');
    await notificationRepository.notifyRouted(await permissionRepository.usersWithPermission('manage_orders'), (await staffRouting.forOrder(Number(orderId), staffRouting.departmentFor('order_feedback_submitted'))).email, 'order_feedback_submitted', orderId, `Client submitted feedback (${rating}/5) on order ${order.order_reference}.`);
  }
  await auditLogRepository.log(null, 'ORDER_FEEDBACK_SUBMITTED', 'orders', orderId, null, null, String(rating), 'Order feedback submitted by the client via the client portal.');

  flash.set(req, 'success', 'Thank you — your feedback has been recorded.');
  res.redirect(`/client/orders/${orderId}`);
}

async function downloadDocument(req, res) {
  const clientId = clientPortalService.currentClientId(req);
  const documentId = parseInt(req.params.id, 10) || 0;
  const document = await documentRepository.find(documentId);

  if (!document || document.order_id === null) {
    res.status(404).send('Document not found.');
    return;
  }
  const order = await orderRepository.find(document.order_id);
  if (!order || order.client_id !== clientId) {
    res.status(404).send('Document not found.');
    return;
  }
  // External QA report M-02: the "Download PDF" link is hidden on the
  // page itself when downloads are off, but a client could still
  // guess/replay this exact URL — so it's refused here too, not just
  // hidden client-side.
  if (!(await clientRepository.documentDownloadsVisible(await clientPortalService.currentClient(req)))) {
    res.status(404).send('Document not found.');
    return;
  }
  // A client only ever sees the FINAL, approved/sent PDF of a
  // customer-facing document type — never a draft, never an internal-only
  // DOCX, regardless of what's asked for in the URL. An allow-list, not a
  // block-list (owner review 2026-10-26): the old check refused only
  // category 'internal', so a guessed id could still fetch a 'procurement'
  // document (Supplier PO with its INR prices, COO Prep Sheet). CAFIN and
  // every never-shown-to-buyer type are refused however the id is reached.
  if (!['approved', 'sent'].includes(document.status)
    || document.document_type_category !== 'customer_facing'
    || Number(document.document_type_never_shown_to_buyer)) {
    res.status(404).send('Document not found.');
    return;
  }
  if (!document.pdf_file_id) {
    res.status(404).send('Document not found.');
    return;
  }

  const file = await fileStoreRepository.find(document.pdf_file_id);
  if (!file || !fs.existsSync(file.server_path)) {
    res.status(404).send('File is missing from storage.');
    return;
  }

  // Owner points 5/8/9 (2 Nov 2026): the client now has this copy — flag it so the
  // document copies clean-up never removes it.
  await fileStoreRepository.markSentToClient(file.id);

  let safeDownloadName = file.original_filename.replace(/[\\/]/g, '-');
  // eslint-disable-next-line no-control-regex
  safeDownloadName = safeDownloadName.replace(/[\x00-\x1F\x7F"]/g, '');
  res.setHeader('Content-Type', file.mime_type);
  res.setHeader('Content-Disposition', `attachment; filename="${safeDownloadName}"`);
  res.setHeader('Content-Length', String((() => { try { return require('fs').statSync(file.server_path).size; } catch (e) { return file.file_size_bytes; } })())); // the real size on disk, so a stale size in the database can never break the download
  fs.createReadStream(file.server_path).pipe(res);
}

async function showAccount(req, res) {
  const client = await clientPortalService.currentClient(req);
  // D-471: company details (read-only), our contact, password and the remembered computers.
  const devices = (await db.queryOne("SELECT COUNT(*) AS n, MAX(COALESCE(last_used_at, created_at)) AS last_used FROM outside_remembered_devices WHERE party = 'client' AND party_id = :id AND expires_at > NOW()", { id: client.id })) || { n: 0, last_used: null };
  res.renderView('client_portal/account', {
    client, company: await documentDataAssembler.companyBlock(), devices: { n: Number(devices.n), last_used: devices.last_used }, rememberDays: await outsideDeviceService.days(),
  }, 'layout/client');
}

/** D-471: "Forget all remembered computers" — the e-mailed login code is asked again on every computer. */
async function forgetDevices(req, res) {
  const clientId = clientPortalService.currentClientId(req);
  await db.execute("DELETE FROM outside_remembered_devices WHERE party = 'client' AND party_id = :id", { id: clientId });
  res.clearCookie(outsideDeviceService.cookieName('client'), { path: '/' });
  flash.set(req, 'success', 'Done. We will ask for the e-mailed login code again on every computer.');
  res.redirect('/client/account#login');
}

async function changePassword(req, res) {
  const clientId = clientPortalService.currentClientId(req);
  const current = String(req.body.current_password || '');
  const newPassword = String(req.body.new_password || '');
  const confirm = String(req.body.confirm_password || '');

  const login = await clientLoginRepository.findByClientId(clientId);
  if (!login || !(await passwordHash.verify(current, login.password_hash))) {
    flash.set(req, 'error', 'Current password is incorrect.');
    res.redirect('/client/account');
    return;
  }
  const policyError = await passwordPolicyService.validate(newPassword);
  if (policyError !== null) {
    flash.set(req, 'error', policyError);
    res.redirect('/client/account');
    return;
  }
  if (newPassword !== confirm) {
    flash.set(req, 'error', 'New passwords do not match.');
    res.redirect('/client/account');
    return;
  }

  await clientPortalService.changePassword(clientId, newPassword, req);
  flash.set(req, 'success', 'Password updated.');
  res.redirect('/client/account');
}

module.exports = {
  showLogin, login, showLoginCode, verifyLoginCode, resendLoginCode, logout, endImpersonation, showForgotPassword, forgotPassword, showSetPassword, setPassword, dashboard, showOrder,
  showReorderForm, submitReorder,
  downloadDocument, showAccount, forgetDevices, changePassword, reportPayment, acknowledgeOc, raiseDispute,
  raiseComplaint, postComplaintReply,
  postComment, downloadCommentAttachment, downloadPaymentScreenshot, uploadBuyerPo, submitFeedback,
};
