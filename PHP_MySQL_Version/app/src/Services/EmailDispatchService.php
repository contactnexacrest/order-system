<?php

declare(strict_types=1);

namespace App\Services;

use App\Helpers\ReasonValidator;
use App\Repositories\AuditLogRepository;
use App\Repositories\ClientRepository;
use App\Repositories\CompanySettingsRepository;
use App\Repositories\DocumentRepository;
use App\Repositories\EmailLogRepository;
use App\Repositories\EmailTemplateRepository;
use App\Repositories\FileStoreRepository;
use App\Repositories\NotificationRepository;
use App\Repositories\OrderRepository;
use App\Repositories\PermissionRepository;
use App\Repositories\RoleRepository;
use App\Repositories\SignatoryRepository;
use App\Repositories\UserRepository;

/**
 * Spec Section 10 — EMAIL & DEFERRED SEND SYSTEM, 2-level approval.
 * "Client only receives watermarked PDF. Never DOCX. Never clean PDF." is
 * enforced structurally here: buildPreview()/requestSend() only ever look
 * at $document['pdf_file_id'] (which, once a document is 'approved', is
 * the finalized-watermark file per DocumentGenerationService::
 * finalizeApproval() — the draft-watermarked PDF's file_store row is a
 * different, earlier id, never referenced from here) and never touch
 * docx_file_id at all.
 */
final class EmailDispatchService
{
    /**
     * $documentId is nullable so a generic, non-document template (e.g. a
     * payment reminder — docs/schema.sql Section AI's email template CRUD)
     * can be previewed/composed against just the order. A template tied to
     * an actual document send still requires it to be approved/sent first.
     *
     * @return array{subject:string, body:string, recipient_email:string, document:?array, order:array}
     */
    /** Owner request (2026-10-27): appended to the PI, Debit Note and CI emails. */
    public const PAYMENT_LINK_PARAGRAPH = "PAYMENT DETAILS: once you have paid, please send us a screenshot of the payment and its details (bank reference number, amount and date) on this secure link. You do not need to sign in:\n{payment_action_link}\nOur team will check them against our bank statement and confirm.";

    public static function buildPreview(int $orderId, ?int $documentId, string $templateKey, int $senderUserId): array
    {
        $order = OrderRepository::find($orderId);
        if (!$order) {
            throw new \RuntimeException("Order {$orderId} not found");
        }
        // The order's client_email is a snapshot frozen at order creation
        // (only re-synced by applyClientSnapshot() when a PI intake is
        // applied) — an email added to the client record afterwards never
        // reached it, so sends failed with "no email address on file" even
        // though the client now has one. Fall back to the live record.
        if (empty($order['client_email'])) {
            $order['client_email'] = ClientRepository::find((int) $order['client_id'])['email'] ?? null;
        }

        $document = null;
        if ($documentId !== null) {
            $document = DocumentRepository::find($documentId);
            if (!$document || (int) $document['order_id'] !== $orderId) {
                throw new \RuntimeException("Document {$documentId} not found for this order");
            }
            if ($document['status'] !== 'approved' && $document['status'] !== 'sent') {
                throw new \RuntimeException('Only an approved document can be sent to the buyer — it must clear internal review first (Section 9).');
            }
            // QA-5 L-40: document_types.never_shown_to_buyer (Business
            // Rule #20) is a hard, server-side gate — the order page only
            // ever offers "Send to Buyer" for category='customer_facing'
            // documents, but that's a UI convenience, not a security
            // boundary; the send route itself must refuse any type this
            // flag covers (Supplier PO with its INR unit prices, BL
            // Instruction Sheet, COO Prep, internal checklists, Amendment
            // drafts, ...) even hit directly by a typed URL.
            if (!empty($document['document_type_never_shown_to_buyer'])) {
                throw new \RuntimeException("{$document['document_type_name']} is an internal document and can never be sent to the buyer.");
            }
            // QA Round 5, R5-03: terms needing MD/ED approval block sending the Quotation too.
            if ($document['document_type_code'] === 'QT' && PaymentTermsApprovalService::isPending($orderId)) {
                throw new \RuntimeException(PaymentTermsApprovalService::pendingMessage($orderId));
            }
            // External QA report L-41: any active template could be picked
            // for any document — a Supplier PO going out under the subject
            // "Quotation SC/SPO/…" — because nothing tied templateKey to
            // the document actually being sent. Every buyer-facing document
            // type has exactly one seeded template, send_<lowercase code>
            // (docs/schema.sql Section AU's own convention, also what
            // EmailDispatchController::renderCompose() guesses from), so a
            // document-bound send must use exactly that one.
            $expectedTemplateKey = 'send_' . strtolower((string) $document['document_type_code']);
            if ($templateKey !== $expectedTemplateKey) {
                throw new \RuntimeException("Wrong template for this document: a {$document['document_type_name']} must be sent with the \"{$expectedTemplateKey}\" template, not \"{$templateKey}\".");
            }
        }
        if (empty($order['client_email'])) {
            throw new \RuntimeException('This client has no email address on file.');
        }
        // External QA report N-06: bl_copy_sent could be requested and
        // approved with no scanned BL on file — dispatchGeneric() then
        // failed silently at send time (status 'failed', nobody told).
        // Refuse up front instead, with a clear message, at the same
        // point L-42 added this template's own document-less branch.
        if ($templateKey === 'bl_copy_sent') {
            $shipping = \App\Repositories\OrderShippingRepository::find($orderId);
            if (!$shipping || !$shipping['bl_copy_file_id']) {
                throw new \RuntimeException('Upload the scanned Bill of Lading copy for this order before requesting this email.');
            }
        }

        $template = EmailTemplateRepository::find($templateKey);
        if (!$template || !$template['is_active']) {
            throw new \RuntimeException("Unknown or inactive email template: {$templateKey}");
        }

        $sender = UserRepository::findById($senderUserId);
        $tokens = self::tokensFor($order, $document, $sender);

        // Owner request (2026-10-27): the PI, Debit Note and CI emails tell
        // the client where to send their payment details — the order's
        // Payment Action Link. Added unless an admin-edited template
        // already places {payment_action_link} itself.
        $body = $template['body'];
        if ($document !== null && in_array($document['document_type_code'], ['PI', 'FDN', 'CI'], true)) {
            $tokens['{payment_action_link}'] = rtrim(\App\Config\Env::get('APP_URL', ''), '/') . '/payment-action/' . OrderRepository::ensurePaymentActionToken($orderId);
            if (!str_contains($body, '{payment_action_link}')) {
                $body = rtrim($body) . "\n\n" . self::PAYMENT_LINK_PARAGRAPH;
            }
        }

        return [
            'subject'         => strtr($template['subject'], $tokens),
            'body'            => strtr($body, $tokens) . "\n\n" . strtr((string) ($template['footer'] ?? ''), $tokens),
            'recipient_email' => $order['client_email'],
            'document'        => $document,
            'order'           => $order,
        ];
    }

    /**
     * Level 1 — submits for Level 2 approval. Never sends directly, whatever
     * the scheduled time — UNLESS company_settings.mail_approval_queue_enabled
     * is off (docs/schema.sql Section AU), in which case there is no Level 2
     * to wait for: the row is still created (so the email log stays a
     * complete record either way), immediately marked approved by the
     * system, and dispatched synchronously in this same request instead of
     * waiting for the cron's next tick.
     *
     * @return array{id:int, dispatched:bool, sent:?bool} dispatched is true
     *   when the queue was bypassed (sent tells you whether that immediate
     *   attempt actually succeeded); false means it's queued for Level 2 as
     *   usual and sent is always null.
     */
    /** QA MTX-003: why the last dispatch() was held (testing mode / switched off), or null when it was not held. */
    public static ?string $lastHoldReason = null;

    /** QA MTX-003: what the screen says when a send was held, not failed (D-280: staff send it outside the app). */
    public static function heldMessage(string $reason): string
    {
        return "Not e-mailed: {$reason}. The send is recorded as held, not sent — send it outside the app, or submit it again once that changes.";
    }

    public static function requestSend(
        int $orderId,
        ?int $documentId,
        string $templateKey,
        ?string $scheduledAt,
        int $requestedByUserId
    ): array {
        $preview = self::buildPreview($orderId, $documentId, $templateKey, $requestedByUserId);

        // External QA report L-42: four generic templates (no document —
        // payment_followup, shipment_readiness, bl_copy_sent,
        // balance_receipt_confirmation) had no way to actually submit a
        // send at all — this method's own signature required a real
        // documentId, so a document-less generic request could never even
        // be constructed, let alone reach the "already in flight" check
        // below. hasActiveSendFor() is keyed on document_id, which is
        // meaningless (and never matches NULL in SQL) for a generic send.
        if ($documentId !== null) {
            if (EmailLogRepository::hasActiveSendFor($documentId)) {
                throw new \RuntimeException('A send for this document is already awaiting approval or scheduled to go out — wait for it to send, be rejected, or fail before submitting another.');
            }
        } elseif (EmailLogRepository::hasActiveGenericSendFor($orderId, $templateKey)) {
            throw new \RuntimeException('A send of this email is already awaiting approval or scheduled to go out for this order — wait for it to send, be rejected, or fail before submitting another.');
        }

        $id = EmailLogRepository::create(
            $orderId,
            $documentId,
            $templateKey,
            $preview['recipient_email'],
            $preview['subject'],
            $preview['body'],
            $scheduledAt,
            $requestedByUserId
        );

        if (CompanySettingsRepository::get('mail_approval_queue_enabled') === '0') {
            EmailLogRepository::approve($id, $requestedByUserId);
            AuditLogRepository::log($requestedByUserId, 'EMAIL_SEND_REQUESTED', 'email_log', $id, 'recipient_email', null, $preview['recipient_email']);
            AuditLogRepository::log($requestedByUserId, 'EMAIL_SEND_AUTO_APPROVED', 'email_log', $id, null, null, null, 'mail_approval_queue_enabled is off — no Level-2 approval required.');
            $row = EmailLogRepository::find($id);
            $sent = $row ? self::dispatch($row) : false;
            return ['id' => $id, 'dispatched' => true, 'sent' => $sent, 'held' => $sent ? null : self::$lastHoldReason];
        }

        // Notify whoever can actually approve this (approve_email_send —
        // the same permission this exact approval route is gated on).
        // Checked by permission, not a hardcoded role name, since roles
        // can be renamed via /admin/roles.
        foreach (PermissionRepository::usersWithPermission('approve_email_send') as $userId) {
            NotificationRepository::create($userId, null, 'email_send_pending_approval', $orderId, "A send to {$preview['recipient_email']} is awaiting your approval.");
        }

        AuditLogRepository::log($requestedByUserId, 'EMAIL_SEND_REQUESTED', 'email_log', $id, 'recipient_email', null, $preview['recipient_email']);
        return ['id' => $id, 'dispatched' => false, 'sent' => null];
    }

    public static function approveSend(int $emailLogId, int $approverUserId): void
    {
        $row = EmailLogRepository::find($emailLogId);
        if (!$row || $row['status'] !== 'pending_approval') {
            throw new \RuntimeException('This send is not awaiting approval.');
        }
        // QA-5 maker-checker (EML-03); owner decisions 1 Nov 2026 (A-3, then
        // D-221): whoever requested this send approves it only when one of
        // their roles is ticked in Admin → Self-approval rules.
        $self = $row['requested_by'] !== null && (int) $row['requested_by'] === $approverUserId;
        if ($self && !MakerCheckerGuard::selfApprovalAllowed('email_send', $approverUserId)) {
            throw new \RuntimeException('You requested this send — a different person must approve it.');
        }
        EmailLogRepository::approve($emailLogId, $approverUserId);
        AuditLogRepository::log($approverUserId, 'EMAIL_SEND_APPROVED', 'email_log', $emailLogId);
        if ($self) {
            AuditLogRepository::log($approverUserId, 'EMAIL_SEND_SELF_APPROVED', 'email_log', $emailLogId, null, null, 'approved by the person who requested it', 'Allowed by Admin → Self-approval rules.');
        }
    }

    public static function rejectSend(int $emailLogId, int $approverUserId, string $reason): void
    {
        if ($error = ReasonValidator::check($reason)) {
            throw new \RuntimeException($error);
        }
        $row = EmailLogRepository::find($emailLogId);
        if (!$row || $row['status'] !== 'pending_approval') {
            throw new \RuntimeException('This send is not awaiting approval.');
        }
        EmailLogRepository::reject($emailLogId, $approverUserId, $reason);
        if ($row['requested_by'] !== null) {
            NotificationRepository::create((int) $row['requested_by'], null, 'email_send_rejected', (int) $row['order_id'], "Your send to {$row['recipient_email']} was rejected: {$reason}");
        }
        AuditLogRepository::log($approverUserId, 'EMAIL_SEND_REJECTED', 'email_log', $emailLogId, null, null, null, $reason);
    }

    /**
     * Pulls a send back before it goes out. Works on both 'pending_approval'
     * (nobody has reviewed it yet) and 'approved' (already cleared Level-2
     * but still waiting out its scheduled_at window) — that whole span is
     * what the spec's "deferred send" was for: giving staff a chance to
     * stop a mail they realize needs changes after clicking send, right up
     * until the cron job actually dispatches it. Once dispatch() has run
     * and marked it 'sent', nothing here can reach it any more — the mail
     * is already gone.
     *
     * Any Level-2 approver can cancel any row (mirrors their reject power).
     * Anyone else may only cancel a row they themselves requested.
     */
    public static function cancelSend(int $emailLogId, int $userId, string $reason, bool $isApprover): void
    {
        if ($error = ReasonValidator::check($reason)) {
            throw new \RuntimeException($error);
        }
        $row = EmailLogRepository::find($emailLogId);
        if (!$row || !in_array($row['status'], ['pending_approval', 'approved'], true)) {
            throw new \RuntimeException('This send can no longer be cancelled — it has already been sent, rejected, or cancelled.');
        }
        if (!$isApprover && (int) $row['requested_by'] !== $userId) {
            throw new \RuntimeException('You can only cancel a send you requested yourself.');
        }

        EmailLogRepository::cancel($emailLogId, $userId, $reason);

        if ($row['requested_by'] !== null && (int) $row['requested_by'] !== $userId) {
            NotificationRepository::create((int) $row['requested_by'], null, 'email_send_cancelled', (int) $row['order_id'], "Your send to {$row['recipient_email']} was cancelled: {$reason}");
        }
        AuditLogRepository::log($userId, 'EMAIL_SEND_CANCELLED', 'email_log', $emailLogId, null, null, null, $reason);
    }

    /**
     * 90-item backlog Phase 4: the "future 'send now' button" the cron
     * script's own docblock anticipated — an approver who approves a
     * deferred send before its scheduled_at window used to have no way
     * to actually make it go out immediately; it still sat waiting for
     * the next cron tick (or for scheduled_at itself to pass). Only
     * usable on a row already 'approved' (not 'pending_approval') —
     * forcing dispatch skips nothing but the TIME it waits, never the
     * Level-2 approval step itself. Shares dispatch()'s exact code path,
     * so a forced send can never diverge from what the cron would have
     * done at the scheduled time.
     */
    public static function sendNowOverride(int $emailLogId, int $userId): bool
    {
        $row = EmailLogRepository::find($emailLogId);
        if (!$row || $row['status'] !== 'approved') {
            throw new \RuntimeException('Only an already-approved send still waiting to go out can be sent now.');
        }

        AuditLogRepository::log($userId, 'EMAIL_SEND_FORCED_NOW', 'email_log', $emailLogId, 'scheduled_at', $row['scheduled_at'], null);
        return self::dispatch($row);
    }

    /**
     * The actual send — called by app/cron/dispatch_deferred_emails.php on
     * its own schedule, or synchronously from sendNowOverride() above when
     * an approver explicitly chooses to skip the remaining wait. Returns
     * true on send success.
     */
    public static function dispatch(array $emailLogRow): bool
    {
        self::$lastHoldReason = null;
        // QA-5 EML-06: atomically claim this row before doing anything
        // else, so an overlapping dispatch run (or a duplicate manual
        // trigger) can never send the same approved email twice. A lost
        // race is not a failure — it just means another run already has
        // it — so it returns false without touching email_log again (a
        // markFailed() here would clobber the winner's later markSent()).
        if (!EmailLogRepository::claimForSend((int) $emailLogRow['id'])) {
            return false;
        }
        // External QA report L-42: a generic (document-less) send used to
        // be marked failed unconditionally here — even once requestSend()
        // above is fixed to accept one, dispatch() (called by both the
        // cron and sendNowOverride()) would still refuse to ever actually
        // send it.
        if ($emailLogRow['document_id'] === null) {
            return self::dispatchGeneric($emailLogRow);
        }
        $document = DocumentRepository::find((int) $emailLogRow['document_id']);
        if (!$document || !$document['pdf_file_id']) {
            self::failed($emailLogRow);
            return false;
        }
        // Defense in depth (QA-4 P0.4): buildPreview()/requestSend() only
        // ever queued this row while the document was 'approved', but a
        // reviewer can still be assigned to, and reject, an already-
        // approved/sent document afterward — ReviewWorkflowService::reject()
        // unconditionally reverts it to 'draft' without touching pdf_file_id
        // or looking at any pending send. Without this re-check here, a
        // stale approved PDF would still go out to the buyer from a send
        // queued before that rejection.
        // QA batch 3 MAIL-9: an already-sent document may be sent again (the
        // preview offers it) — only a document pulled back to draft/review is refused.
        if (!in_array($document['status'], ['approved', 'sent'], true)) {
            self::failed($emailLogRow);
            return false;
        }
        $isResend = $document['status'] === 'sent';
        $file = FileStoreRepository::find((int) $document['pdf_file_id']);
        if (!$file || !is_file($file['server_path'])) {
            self::failed($emailLogRow);
            return false;
        }

        $attachments = [['path' => $file['server_path'], 'name' => $file['original_filename']]];
        $sent = MailSenderService::send(
            $emailLogRow['recipient_email'],
            $emailLogRow['subject'],
            $emailLogRow['body_snapshot'],
            $attachments,
            false,
            'buyer_documents',
            'buyer',
            (string) $document['document_type_code'] // D-496: From / Reply-To / copy by the document's department
        );

        if ($sent) {
            EmailLogRepository::markSent((int) $emailLogRow['id']);
            DocumentRepository::markSent((int) $document['id']);
            self::copyToAssociate($emailLogRow, $attachments, (string) $document['document_type_code']);
            AuditLogRepository::log(null, 'EMAIL_SENT', 'email_log', (int) $emailLogRow['id'], 'recipient_email', null, $emailLogRow['recipient_email']);

            // docs/schema.sql Section AE — the Order Confirmation just went
            // out to the buyer, so this is the moment the 48-hour
            // acknowledgment clock starts (OrderController::
            // recordOcAcknowledgment() / ClientPortalController::
            // acknowledgeOc() / the auto_confirm_oc_acknowledgments.php cron
            // are the three ways it later resolves).
            // QA batch 3 MAIL-9: a re-send does not restart the OC clock or re-pass the stage.
            if (!$isResend) {
                self::startOcAcknowledgmentClock($document);
            }
            // With email sending on, the Quotation completes Stage 1 when it's
            // sent, not when it's approved (ReviewWorkflowService).
            if (!$isResend && $document['document_type_code'] === 'QT' && $document['order_id'] !== null) {
                StageGateService::passAndUnlockNext((int) $document['order_id'], 1, null);
            }
        } elseif (MailSenderService::$lastOutcome === 'held') {
            self::held($emailLogRow, 'buyer_documents', 'buyer');
        } else {
            self::failed($emailLogRow);
        }

        return $sent;
    }

    /**
     * QA batch 3 MAIL-9: a failed send is recorded AND the person who asked
     * for it (and the approver) are told — before, a send that failed (SMTP
     * down, a missing file) was marked failed silently, so e.g. the OC's
     * 48-hour acknowledgement clock never started and nobody knew.
     *
     * @param array<string,mixed> $emailLogRow
     */
    /**
     * QA MTX-003: the send was held by testing mode or its switch in Admin › E-mail settings (D-280). Nothing
     * failed: the log says held with the reason (not "failed — check the mail configuration"), the requester and
     * approver are told why, and — as D-280 says — staff send it outside the app (the full message is in the
     * error log); it can be submitted again once the hold is lifted. Never sent later by itself.
     *
     * @param array<string,mixed> $emailLogRow
     */
    private static function held(array $emailLogRow, string $kind, string $audience): void
    {
        $reason = EmailPolicy::notSentReason($kind, $audience);
        self::$lastHoldReason = $reason;
        EmailLogRepository::markHeld((int) $emailLogRow['id'], "Held, not sent: {$reason}. Send it outside the app, or submit it again once that changes.");
        AuditLogRepository::log(null, 'EMAIL_HELD', 'email_log', (int) $emailLogRow['id'], 'recipient_email', null, $emailLogRow['recipient_email'], $reason);
        $orderId = !empty($emailLogRow['order_id']) ? (int) $emailLogRow['order_id'] : null;
        $message = 'The e-mail "' . ($emailLogRow['subject'] ?? '') . '" to ' . ($emailLogRow['recipient_email'] ?? '') . " was not sent: {$reason}. Send it outside the app, or submit it again once that changes.";
        foreach (array_unique(array_filter([(int) ($emailLogRow['requested_by'] ?? 0), (int) ($emailLogRow['approved_by'] ?? 0)])) as $userId) {
            NotificationRepository::createInAppOnly($userId, 'email_send_failed', $orderId, $message);
        }
    }

    private static function failed(array $emailLogRow): void
    {
        EmailLogRepository::markFailed((int) $emailLogRow['id']);
        $orderId = !empty($emailLogRow['order_id']) ? (int) $emailLogRow['order_id'] : null;
        $message = 'The e-mail "' . ($emailLogRow['subject'] ?? '') . '" to ' . ($emailLogRow['recipient_email'] ?? '') . ' could not be sent. Check the e-mail log and send it again.';
        foreach (array_unique(array_filter([(int) ($emailLogRow['requested_by'] ?? 0), (int) ($emailLogRow['approved_by'] ?? 0)])) as $userId) {
            // In-app only: e-mail is what just failed.
            NotificationRepository::createInAppOnly($userId, 'email_send_failed', $orderId, $message);
        }
    }

    public static function startOcAcknowledgmentClock(array $document): void
    {
        if ($document['document_type_code'] === 'OC' && $document['order_id'] !== null) {
            $now = new \DateTimeImmutable();
            // docs/schema.sql Section AU: admin-configurable, default 48
            // (matches the original hardcoded value exactly).
            $hours = (int) (CompanySettingsRepository::get('oc_ack_auto_confirm_hours') ?? '48');
            \App\Repositories\OrderOcAcknowledgmentRepository::recordSent(
                (int) $document['order_id'],
                (int) $document['id'],
                $now->format('Y-m-d H:i:s'),
                $now->modify("+{$hours} hours")->format('Y-m-d H:i:s')
            );
        }
    }

    /**
     * QA batch 3 MAIL-4: the buyer's e-mail for an order — the order's own
     * snapshot, else the client record's — the same fallback buildPreview()
     * and the payment-action link already use.
     *
     * @param array<string,mixed> $order
     */
    public static function clientEmailFor(array $order): ?string
    {
        $email = trim((string) ($order['client_email'] ?? ''));
        if ($email === '' && !empty($order['client_id'])) {
            $email = trim((string) (\App\Repositories\ClientRepository::find((int) $order['client_id'])['email'] ?? ''));
        }
        return $email !== '' ? $email : null;
    }

    /**
     * D-280: when Admin › E-mail settings has "Documents … — Associate" on (OPTIONAL,
     * off when installed), the associate who introduced the buyer gets a copy of a
     * document e-mail that really went to the buyer — only when their access level
     * shows order documents. Never an internal document (those are never sent).
     *
     * @param array<string,mixed> $emailLogRow
     * @param array<int, array{path:string, name:string}> $attachments
     */
    private static function copyToAssociate(array $emailLogRow, array $attachments, ?string $docType = null): void
    {
        if (empty($emailLogRow['order_id']) || !EmailPolicy::allows('buyer_documents', 'associate')) {
            return;
        }
        try {
            $order = OrderRepository::find((int) $emailLogRow['order_id']);
            $client = $order && !empty($order['client_id']) ? \App\Repositories\ClientRepository::find((int) $order['client_id']) : null;
            $associate = $client && !empty($client['associate_id']) ? \App\Repositories\AssociateRepository::find((int) $client['associate_id']) : null;
            if ($associate === null || empty($associate['email']) || in_array($associate['status'] ?? '', ['ended', 'inactive'], true)
                || !AssociateAccess::allows($associate, 'order_documents')) {
                return;
            }
            MailSenderService::send(
                (string) $associate['email'],
                'Copy: ' . $emailLogRow['subject'],
                self::associateCopyBody($associate, $client, $order, (string) $emailLogRow['body_snapshot']),
                $attachments,
                false,
                'buyer_documents',
                'associate',
                $docType // D-496
            );
        } catch (\Throwable $e) {
            error_log('[ASSOCIATE COPY NOT SENT] ' . $e->getMessage());
        }
    }

    /** D-280: the text of the associate's copy of a buyer document e-mail. */
    public static function associateCopyBody(array $associate, array $client, array $order, string $buyerBody): string
    {
        return 'Hello ' . $associate['name'] . ",\n\n"
            . 'For your information, this is a copy of the e-mail NexaCrest sent to your client '
            . $client['company_legal_name'] . ' (order ' . $order['order_reference'] . ").\n\n---\n\n" . $buyerBody;
    }

    /**
     * QA batch 3 MAIL-2 / D-280: the honest flash wording after a link e-mail —
     * "e-mailed to x" only when the e-mail really went out; otherwise the true
     * reason. The link itself is shown under the message with a Copy button
     * (Flash::set(..., $link)), so it is not repeated in the text.
     */
    public static function linkMailOutcome(string $what, ?string $email, bool $sent, string $link, string $kind = 'buyer_links', string $audience = 'buyer'): string
    {
        $party = $audience === 'supplier' ? 'supplier' : 'client';
        if ($email === null) {
            return "{$what} generated — not e-mailed: no {$party} e-mail on file. Copy the link and send it yourself.";
        }
        if (!$sent) {
            return "{$what} generated — not e-mailed to {$email}: " . EmailPolicy::notSentReason($kind, $audience) . '. Copy the link and send it yourself.';
        }
        return "{$what} e-mailed to {$email}. If they did not get it, copy the link and send it yourself.";
    }

    /**
     * Whether buyer document e-mails go out (D-280: testing mode off and
     * "Documents … — Buyer" on in Admin › E-mail settings). When they do not,
     * there is no "Send to Buyer" action and an approved document counts as sent.
     */
    public static function mailSendingEnabled(): bool
    {
        return EmailPolicy::allows('buyer_documents', 'buyer');
    }

    /**
     * Owner decision (2026-10-25): with buyer document e-mails held (D-280:
     * testing mode, or the switch off) there is
     * no "Send to Buyer" action at all — staff send the PDF themselves
     * outside the app — so a buyer-sendable document counts as sent the
     * moment it is approved. Does exactly what a real send does to the
     * document (status 'sent', the OC acknowledgment clock) minus the
     * email itself. Internal never-shown-to-buyer types are left as-is.
     * Called right after every point a document becomes approved.
     */
    public static function markSentIfMailDisabled(int $documentId): void
    {
        if (self::mailSendingEnabled()) {
            return;
        }
        $document = DocumentRepository::find($documentId);
        if (!$document || $document['status'] !== 'approved' || !empty($document['document_type_never_shown_to_buyer'])) {
            return;
        }
        DocumentRepository::markSent($documentId);
        // Gap list G-6 (owner, 1 Nov 2026): with e-mail off, the buyer's 48 hours start when staff
        // mark the Order Confirmation as sent to the buyer (OrderController::markOcSentToBuyer), not now.
        AuditLogRepository::log(
            null, 'DOCUMENT_MARKED_SENT_MAIL_DISABLED', 'documents', $documentId, 'status', 'approved', 'sent',
            'Buyer document e-mails are held (testing mode or Admin › E-mail settings) — counted as sent on approval; staff send the PDF outside the app.'
        );
    }

    /**
     * External QA report L-42: dispatch path for the 4 generic (no
     * document) templates — payment_followup/shipment_readiness/
     * balance_receipt_confirmation go out with no attachment;
     * bl_copy_sent (the report's explicit named exception) attaches
     * orders' scanned Bill of Lading copy (order_shipping.bl_copy_file_id
     * — see OrderShippingRepository::attachBlCopy(), the same file L-22
     * fixed the upload for) exactly like a document send attaches its PDF.
     */
    private static function dispatchGeneric(array $emailLogRow): bool
    {
        $attachments = [];
        if ($emailLogRow['template_key'] === 'bl_copy_sent') {
            $shipping = \App\Repositories\OrderShippingRepository::find((int) $emailLogRow['order_id']);
            if (!$shipping || !$shipping['bl_copy_file_id']) {
                self::failed($emailLogRow);
                return false;
            }
            $file = FileStoreRepository::find((int) $shipping['bl_copy_file_id']);
            if (!$file || !is_file($file['server_path'])) {
                self::failed($emailLogRow);
                return false;
            }
            $attachments[] = ['path' => $file['server_path'], 'name' => $file['original_filename']];
        }

        $kind = EmailPolicy::TEMPLATE_KINDS[(string) $emailLogRow['template_key']] ?? 'buyer_followups';
        $sent = MailSenderService::send(
            $emailLogRow['recipient_email'],
            $emailLogRow['subject'],
            $emailLogRow['body_snapshot'],
            $attachments,
            false,
            $kind,
            'buyer',
            null,
            (string) $emailLogRow['template_key'] // D-496: payment → Accounts, shipment / BL → Logistics
        );

        if ($sent) {
            EmailLogRepository::markSent((int) $emailLogRow['id']);
            AuditLogRepository::log(null, 'EMAIL_SENT', 'email_log', (int) $emailLogRow['id'], 'recipient_email', null, $emailLogRow['recipient_email']);
        } elseif (MailSenderService::$lastOutcome === 'held') {
            self::held($emailLogRow, $kind, 'buyer');
        } else {
            self::failed($emailLogRow);
        }

        return $sent;
    }

    /**
     * QA-5 EML-08 / L-12 (and QA batch 3 MAIL-5, which reuses it for comment
     * and complaint replies): the sender's own designation, else their role
     * name; the company md_title only when there is no sender at all.
     *
     * @param array<string,mixed>|null $sender
     */
    public static function senderTitle(?array $sender): string
    {
        $senderTitle = $sender ? '' : (string) CompanySettingsRepository::get('md_title');
        if ($sender && !empty($sender['designation_id'])) {
            $designation = SignatoryRepository::findDesignation((int) $sender['designation_id']);
            if ($designation) {
                $senderTitle = $designation['title'];
            }
        }
        if ($sender && $senderTitle === '' && !empty($sender['role_id'])) {
            $role = RoleRepository::find((int) $sender['role_id']);
            if ($role) {
                $senderTitle = $role['name'];
            }
        }
        if ($senderTitle === '') {
            $senderTitle = (string) CompanySettingsRepository::get('md_title');
        }
        return $senderTitle;
    }

    /** @return array<string,string> */
    private static function tokensFor(array $order, ?array $document, ?array $sender): array
    {
        $orderId = (int) $order['id'];
        $qtDoc = DocumentRepository::findLatestForOrderAndTypeCode($orderId, 'QT');
        $piDoc = DocumentRepository::findLatestForOrderAndTypeCode($orderId, 'PI');
        $ocDoc = DocumentRepository::findLatestForOrderAndTypeCode($orderId, 'OC');

        // QA-5 EML-08: {sender_title} used to always resolve to the
        // company-wide md_title setting ("Founder & Managing Director")
        // regardless of who actually sent the email — a Logistics or
        // Accounts user's approved send would go out signed with the MD's
        // own title. Use the real sender's own designation when they have
        // one.
        // External QA report L-12: a sender with no designation set still
        // fell all the way back to md_title, so e.g. an Export Executive's
        // email went out signed "Founder & Managing Director". Fall back to
        // the sender's own role name instead; md_title is now only the
        // fallback when there is no specific sender at all (system emails).
        $senderTitle = self::senderTitle($sender);

        $signature = trim((string) ($sender['email_signature'] ?? ''));
        if ($signature === '') {
            $signature = ($sender['name'] ?? (string) CompanySettingsRepository::get('md_name'))
                . "\n" . $senderTitle;
        }

        return [
            '{buyer_contact_person}' => $order['contact_person'] ?: 'Sir/Madam',
            '{buyer_company_name}'   => $order['company_legal_name'],
            '{document_reference}'   => $document['document_reference'] ?? '—',
            '{generated_date}'       => $document ? (new \DateTimeImmutable(DocumentRepository::printedDate($document)))->format('d F Y') : '—',
            '{order_reference}'      => $order['order_reference'],
            '{buyer_inquiry_ref}'    => $order['buyer_inquiry_ref'],
            '{quotation_ref}'        => $qtDoc['document_reference'] ?? '—',
            '{quotation_valid_until}' => $order['quotation_valid_until'] ? (new \DateTimeImmutable($order['quotation_valid_until']))->format('d F Y') : '—',
            '{pi_ref}'               => $piDoc['document_reference'] ?? '—',
            '{pi_valid_until}'       => $order['pi_valid_until'] ? (new \DateTimeImmutable($order['pi_valid_until']))->format('d F Y') : '—',
            '{oc_ref}'               => $ocDoc['document_reference'] ?? '—',
            '{company_name}'         => (string) CompanySettingsRepository::get('legal_name'),
            '{company_email}'        => (string) CompanySettingsRepository::get('email'),
            '{company_phone}'        => (string) CompanySettingsRepository::get('phone'),
            '{sender_name}'          => $sender['name'] ?? (string) CompanySettingsRepository::get('md_name'),
            '{sender_title}'         => $senderTitle,
            '{sender_signature}'     => $signature,
            // QA batch 3 MAIL-12: the PI / CI e-mail's payment request follows the order.
            '{payment_request_sentence}' => self::paymentRequestSentence($order, $document),
        ];
    }

    /**
     * QA batch 3 MAIL-12: what the PI / CI e-mail asks the buyer to pay —
     * the advance (cash-advance orders), the Letter of Credit (LC orders),
     * the balance (CI), or a thank-you when the balance is already in.
     *
     * @param array<string,mixed> $order
     * @param array<string,mixed>|null $document
     */
    public static function paymentRequestSentence(array $order, ?array $document): string
    {
        $code = $document['document_type_code'] ?? null;
        if ($code === 'CI') {
            $status = \App\Repositories\OrderPaymentStatusRepository::find((int) $order['id']);
            if (!empty($status['balance_remittance_received_at']) || !empty($status['balance_cleared_at'])) {
                return 'Please check the invoice amount and the payment details. We have already received the balance payment — thank you.';
            }
            return 'Please check the invoice amount and the payment details, and pay the balance as agreed.';
        }
        if ((float) ($order['advance_pct'] ?? 0) > 0) {
            return 'Please pay the advance as agreed, so that we can start production.';
        }
        if (($order['payment_method'] ?? null) === 'LC') {
            return 'Please open the letter of credit (LC) as agreed, so that we can start production.';
        }
        return 'Please pay as set out in the payment terms.';
    }
}
