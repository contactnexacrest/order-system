'use strict';

const { documentLabel } = require('../helpers/documentLabel');
const reasonValidator = require('../helpers/reasonValidator');
const auditLogRepository = require('../repositories/auditLogRepository');
const documentCrossVerificationRepository = require('../repositories/documentCrossVerificationRepository');
const documentRepository = require('../repositories/documentRepository');
const documentReviewRepository = require('../repositories/documentReviewRepository');
const notificationRepository = require('../repositories/notificationRepository');
const userRepository = require('../repositories/userRepository');
const documentGenerationService = require('./documentGenerationService');
const emailDispatchService = require('./emailDispatchService');
const stageGateService = require('./stageGateService');

/**
 * Spec Section 9 — REVIEW QUEUE / REVIEWER ASSIGNMENT / REVIEW ACTIONS /
 * CROSS-VERIFICATION. Orchestrates document_reviews + document_types.
 * min_reviewers_default + the DRAFT->FINAL watermark swap
 * (documentGenerationService.finalizeApproval()) — kept out of the
 * controller because "did every required reviewer approve, with none
 * pending or rejected" is real branching logic worth testing on its own,
 * not routing.
 */

/** D-449 (2 Dec 2026, QA R11-N14): internal documents that are never reviewed (the CAFIN never goes to the client). */
const NO_REVIEW_TYPES = ['CAFIN'];
const NO_REVIEW_MESSAGE = 'The CAFIN is an internal document — it never goes to the client and needs no review (D-449).';

/** @param {number[]} reviewerIds */
async function assignReviewers(documentId, reviewerIds, assignedByUserId) {
  const document = await documentRepository.find(documentId);
  if (!document) {
    throw new Error(`Document ${documentId} not found`);
  }
  if (NO_REVIEW_TYPES.includes(String(document.document_type_code || ''))) {
    throw new Error(NO_REVIEW_MESSAGE);
  }
  // QA batch 3 DOC-7: a document already sent to the buyer (or superseded) is
  // never pulled back into review — an approved, not-yet-sent one may still get
  // a second look before it goes out.
  if (['sent', 'superseded'].includes(document.status)) {
    throw new Error(`Reviewers cannot be assigned to this document — it is already ${document.status}.`);
  }

  // QA-5: validate every requested reviewer up front (all-or-nothing)
  // before inserting any — a partial insert followed by a thrown error
  // would leave some reviewers assigned and others not, for reasons the
  // caller never sees.
  const existingReviews = await documentReviewRepository.forDocument(documentId);
  const existingReviewerIds = new Set(existingReviews.map((r) => Number(r.reviewer_id)));
  const generatedBy = document.generated_by !== null && document.generated_by !== undefined ? Number(document.generated_by) : null;

  const toAssign = [];
  for (const rawId of new Set(reviewerIds.map(Number))) {
    if (existingReviewerIds.has(rawId)) {
      // Already has a review row on this document (pending, approved or
      // rejected) — assigning them again would leave a second 'pending'
      // row nobody is ever prompted to resolve, permanently stalling
      // finalizeIfFullyApproved()'s pending-count check (REV-07).
      continue;
    }
    const reviewer = await userRepository.findById(rawId);
    if (!reviewer) {
      throw new Error(`User ${rawId} not found.`);
    }
    if (!reviewer.is_active) {
      // REV-06: an inactive user (e.g. deactivated after leaving) can no
      // longer log in to ever act on this assignment, which would
      // otherwise stall the document in review forever.
      throw new Error(`${reviewer.name} is not an active user and cannot be assigned as a reviewer.`);
    }
    if (generatedBy !== null && rawId === generatedBy && !(await require('./makerCheckerGuard').selfApprovalAllowed('document_review', rawId))) {
      // QA-5 maker-checker (REV-05); owner decisions 1 Nov 2026 (A-2, then
      // D-221): the document's own generator reviews it only when one of
      // their roles is ticked in Admin → Self-approval rules.
      throw new Error("This document's own generator cannot be assigned as its reviewer — a different person must review it.");
    }
    toAssign.push(rawId);
  }

  for (const reviewerId of toAssign) {
    await documentReviewRepository.assign(documentId, reviewerId);
    await notificationRepository.create(
      reviewerId,
      null,
      'review_assigned',
      document.order_id,
      `You've been assigned to review ${await documentLabel(document.document_type_code, document.document_reference, document.order_id)} Rev.${document.revision_number}.`
    );
  }

  if (toAssign.length > 0) {
    if (document.status === 'draft') {
      await documentRepository.markInReview(documentId);
    }
    await auditLogRepository.log(assignedByUserId, 'REVIEWERS_ASSIGNED', 'documents', documentId, 'reviewers', null, toAssign.join(','));
  }
}

/** HNT-004: order statuses on which a document review can no longer be approved (status → wording). */
const DEAD_ORDER_STATUSES = { lost: 'marked lost', cancelled: 'cancelled' };

async function approve(documentReviewId, reviewerUserId, comments) {
  const review = await documentReviewRepository.find(documentReviewId);
  if (!review) {
    throw new Error(`Review ${documentReviewId} not found`);
  }
  if (review.reviewer_id !== reviewerUserId) {
    throw new Error('You are not the assigned reviewer for this document.');
  }
  if (review.status !== 'pending') {
    throw new Error('This review has already been actioned.');
  }

  const document = await documentRepository.find(review.document_id);
  if (document && document.order_id !== null) {
    // A newer revision of this (order, type) may have been generated while
    // this review sat pending (e.g. a reviewer was slow and the creator
    // regenerated to fix something reported out-of-band) — approving a
    // stale revision at this point would immediately get superseded again
    // by finalizeIfFullyApproved() below the moment the real latest
    // revision is later approved, which is confusing at best. Block it
    // outright: only the current latest revision of a document may ever
    // be approved.
    const latest = await documentRepository.findLatestForOrderAndType(document.order_id, document.document_type_id);
    if (latest && latest.id !== document.id) {
      throw new Error('A newer revision of this document has since been generated — this one can no longer be approved. Review the latest revision instead.');
    }
    // HNT-004: once the order is lost or cancelled, nothing on it is approved (no
    // document becomes "sent", no D-342 prices are fixed). Rejecting stays possible.
    const order = await require('../repositories/orderRepository').find(Number(document.order_id));
    if (order && Object.prototype.hasOwnProperty.call(DEAD_ORDER_STATUSES, String(order.status))) {
      throw new Error(`This order is ${DEAD_ORDER_STATUSES[String(order.status)]} — its documents can no longer be approved. Reject the review if it should be closed.`);
    }
  }

  // Owner decision D-221: a self-review is allowed only while the rule allows it, and is logged as such.
  const selfReview = Boolean(document && document.generated_by !== null && document.generated_by !== undefined && Number(document.generated_by) === Number(reviewerUserId));
  if (selfReview && !(await require('./makerCheckerGuard').selfApprovalAllowed('document_review', reviewerUserId))) {
    throw new Error("This document's own generator cannot be assigned as its reviewer — a different person must review it.");
  }
  await documentReviewRepository.approve(documentReviewId, comments);
  await auditLogRepository.log(reviewerUserId, 'DOCUMENT_REVIEW_APPROVED', 'documents', review.document_id, null, null, null, comments);
  if (selfReview) {
    await auditLogRepository.log(reviewerUserId, 'DOCUMENT_SELF_REVIEWED', 'documents', review.document_id, null, null, 'approved by its own generator', 'Allowed by Admin → Self-approval rules.');
  }

  await finalizeIfFullyApproved(review.document_id);
}

async function reject(documentReviewId, reviewerUserId, comments) {
  const reasonError = reasonValidator.check(comments);
  if (reasonError) {
    throw new Error(reasonError);
  }
  const review = await documentReviewRepository.find(documentReviewId);
  if (!review) {
    throw new Error(`Review ${documentReviewId} not found`);
  }
  if (review.reviewer_id !== reviewerUserId) {
    throw new Error('You are not the assigned reviewer for this document.');
  }
  if (review.status !== 'pending') {
    throw new Error('This review has already been actioned.');
  }

  await documentReviewRepository.reject(documentReviewId, comments);

  const document = await documentRepository.find(review.document_id);
  // QA batch 3 DOC-7: a sent or superseded document is never pulled back to draft.
  if (document && !['sent', 'superseded'].includes(document.status)) {
    // "Document returns to creator. New version must be generated and
    // re-submitted." — back to draft; the creator regenerates (a fresh call
    // to documentGenerationService.generate(), a new revision) once
    // whatever was wrong is fixed.
    await documentRepository.markDraft(document.id);
    if (document.generated_by !== null && document.generated_by !== undefined) {
      await notificationRepository.create(
        document.generated_by,
        null,
        'review_rejected',
        document.order_id,
        `${await documentLabel(document.document_type_code, document.document_reference, document.order_id)} Rev.${document.revision_number} was rejected: ${comments}`
      );
    }
  }

  await auditLogRepository.log(reviewerUserId, 'DOCUMENT_REVIEW_REJECTED', 'documents', review.document_id, null, null, null, comments);
}

async function crossVerify(documentId, verifiedByUserId, result, comments) {
  if (result !== 'pass' && result !== 'fail') {
    throw new Error('Cross-verification result must be pass or fail.');
  }
  await documentCrossVerificationRepository.create(documentId, verifiedByUserId, result, comments);
  await auditLogRepository.log(verifiedByUserId, 'DOCUMENT_CROSS_VERIFIED', 'documents', documentId, 'result', null, result, comments);
}

/**
 * All required reviewers approved, none pending, none rejected -> document
 * is fully approved: swap DRAFT watermark for the final one and flip
 * documents.status. Anything short of that (still pending reviewers, or the
 * min_reviewers_default threshold not yet met) leaves the document exactly
 * as it was.
 */
async function finalizeIfFullyApproved(documentId) {
  const document = await documentRepository.find(documentId);
  // QA batch 3 DOC-7: an approved, sent or superseded document is never re-finalised.
  if (!document || ['approved', 'sent', 'superseded'].includes(document.status)) {
    return;
  }

  const pending = await documentReviewRepository.countPending(documentId);
  const rejected = await documentReviewRepository.countRejected(documentId);
  const approved = await documentReviewRepository.countApproved(documentId);
  const minRequired = parseInt(document.min_reviewers_default || 1, 10);

  if (pending === 0 && rejected === 0 && approved >= Math.max(1, minRequired)) {
    await documentGenerationService.finalizeApproval(documentId);
    await auditLogRepository.log(null, 'DOCUMENT_APPROVED', 'documents', documentId, 'status', document.status, 'approved');

    // Point 1 (2026-10-01): this revision is now THE valid copy of this
    // (order, type) — any other revision still sitting as 'approved'/'sent'
    // from an earlier pass through review is now stale and must be
    // invalidated, both in status and visibly on the PDF itself, or
    // staff/buyers could keep relying on an old copy with no way to tell
    // it apart from the current one.
    await documentGenerationService.supersedeOtherApprovedRevisions(documentId);
    await emailDispatchService.markSentIfMailDisabled(documentId);

    // GATE-01: the QT's approval — not its mere draft generation — is
    // Stage 1's real gate (Owner Decision #1: "No stage passes until its
    // document is approved"). With email sending on, owner decision
    // 2026-10-25: only once it's actually sent — emailDispatchService.
    // dispatch() passes it then instead.
    if (document.document_type_code === 'QT'
      && !(await documentGenerationService.stageDocumentBlockedBy(document.order_id, 1)).length) {
      await stageGateService.passAndUnlockNext(document.order_id, 1, null);
    }
  }
}

module.exports = {
  NO_REVIEW_TYPES,
  NO_REVIEW_MESSAGE,
  assignReviewers, approve, reject, crossVerify };
