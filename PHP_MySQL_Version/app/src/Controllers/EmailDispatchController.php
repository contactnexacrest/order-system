<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\Flash;
use App\Helpers\View;
use App\Repositories\DocumentRepository;
use App\Repositories\EmailLogRepository;
use App\Repositories\EmailTemplateRepository;
use App\Repositories\OrderRepository;
use App\Services\AuthService;
use App\Services\EmailDispatchService;
use App\Services\PermissionService;

/** Spec Section 10 — Email & Deferred Send System, Level 1 + Level 2. */
final class EmailDispatchController
{
    /**
     * Level 1 — compose/preview screen for one document. Loading the page
     * with ?template_key=... also renders the exact merged subject/body
     * that would be queued — the spec's "Preview: exact watermarked PDF +
     * email content + recipient" before submission for Level-2 approval.
     */
    public function compose(array $params): void
    {
        $orderId = (int) $params['id'];
        $documentId = (int) $params['documentId'];
        // QA Round 5, R5-23: an internal document (CAFIN, Supplier PO, BL
        // instructions, ...) can never be sent to the buyer, so its send
        // screen is never offered — same rule requestSend() enforces.
        $document = DocumentRepository::find($documentId);
        if (!$document || (int) $document['order_id'] !== $orderId) {
            http_response_code(404);
            echo 'Document not found.';
            return;
        }
        if (!empty($document['document_type_never_shown_to_buyer'])) {
            Flash::set('error', $document['document_type_name'] . ' is an internal document and can never be sent to the buyer.');
            header("Location: /orders/{$orderId}");
            return;
        }
        $this->renderCompose($orderId, $documentId);
    }

    /**
     * Same screen, no document — for a generic template (docs/schema.sql
     * Section AI's email template CRUD; e.g. a payment reminder) that isn't
     * tied to sending a specific buyer-facing PDF. Preview + copy only, no
     * approval-queue submission (see email/compose.php).
     */
    public function composeGeneric(array $params): void
    {
        $orderId = (int) $params['id'];
        $this->renderCompose($orderId, null);
    }

    private function renderCompose(int $orderId, ?int $documentId): void
    {
        $templateKey = trim((string) ($_GET['template_key'] ?? '')) ?: null;
        $document = $documentId ? DocumentRepository::find($documentId) : null;

        // docs/schema.sql Section AU: every seeded template_key follows the
        // convention send_{lowercase document_type_code} (send_qt, send_pi,
        // send_oc, send_ci, send_fdn, ...) — when the buyer-facing document
        // being sent is known and nothing was explicitly picked yet, try
        // that exact match so staff land on a ready preview instead of an
        // empty "Select a template…" dropdown. Silently falls back to the
        // ordinary manual picker if no template with that key exists yet
        // (e.g. a document type nobody has added a template for).
        if ($templateKey === null && $document && !empty($document['document_type_code'])) {
            $guess = 'send_' . strtolower((string) $document['document_type_code']);
            $guessedTemplate = EmailTemplateRepository::find($guess);
            if ($guessedTemplate && $guessedTemplate['is_active']) {
                $templateKey = $guess;
            }
        }

        $preview = null;
        $previewError = null;
        if ($templateKey) {
            try {
                $preview = EmailDispatchService::buildPreview($orderId, $documentId, $templateKey, (int) AuthService::currentUser()['id']);
            } catch (\Throwable $e) {
                $previewError = Flash::describeException($e, 'Could not build the preview — check the server error log.');
            }
        }

        View::render('email/compose', [
            'order'        => OrderRepository::find($orderId),
            'document'     => $document,
            'orderId'      => $orderId,
            'documentId'   => $documentId,
            'templates'    => EmailTemplateRepository::all(),
            'templateKey'  => $templateKey,
            'preview'      => $preview,
            'previewError' => $previewError,
        ], 'layout/base');
    }

    /** Level 1 — submit for Level 2 approval. */
    public function requestSend(array $params): void
    {
        $orderId = (int) $params['id'];
        $documentId = (int) $params['documentId'];
        $templateKey = (string) ($_POST['template_key'] ?? '');
        $scheduledAtRaw = trim((string) ($_POST['scheduled_at'] ?? '')); // empty = immediate
        // <input type="datetime-local"> posts "YYYY-MM-DDTHH:MM" — normalize
        // to a MySQL DATETIME/TIMESTAMP-compatible string.
        $scheduledAt = $scheduledAtRaw !== '' ? str_replace('T', ' ', $scheduledAtRaw) . ':00' : null;

        try {
            $result = EmailDispatchService::requestSend($orderId, $documentId, $templateKey, $scheduledAt, (int) AuthService::currentUser()['id']);
            if ($result['dispatched'] && !$result['sent'] && !empty($result['held'])) {
                Flash::set('warning', EmailDispatchService::heldMessage($result['held'])); // QA MTX-003
            } elseif ($result['dispatched']) {
                Flash::set($result['sent'] ? 'success' : 'error', $result['sent']
                    ? 'Sent immediately — the 2-level approval queue is currently switched off (Settings).'
                    : 'Send attempted immediately (approval queue is off) but it failed — check Settings for the SMTP/mail configuration.');
            } else {
                Flash::set('success', 'Send submitted for approval.');
            }
        } catch (\Throwable $e) {
            Flash::setErrorFromException($e);
        }

        header("Location: /orders/{$orderId}");
    }

    /**
     * External QA report L-42: the generic counterpart to requestSend()
     * above, for the 4 templates not tied to any document (payment
     * reminder, shipment readiness, scanned BL copy, balance received) —
     * composeGeneric()'s preview screen used to dead-end here with no
     * submit route at all, so staff had to email these from outside the
     * app with no record of when (EM-NODOC).
     */
    public function requestSendGeneric(array $params): void
    {
        $orderId = (int) $params['id'];
        $templateKey = (string) ($_POST['template_key'] ?? '');
        $scheduledAtRaw = trim((string) ($_POST['scheduled_at'] ?? ''));
        $scheduledAt = $scheduledAtRaw !== '' ? str_replace('T', ' ', $scheduledAtRaw) . ':00' : null;

        try {
            $result = EmailDispatchService::requestSend($orderId, null, $templateKey, $scheduledAt, (int) AuthService::currentUser()['id']);
            if ($result['dispatched'] && !$result['sent'] && !empty($result['held'])) {
                Flash::set('warning', EmailDispatchService::heldMessage($result['held'])); // QA MTX-003
            } elseif ($result['dispatched']) {
                Flash::set($result['sent'] ? 'success' : 'error', $result['sent']
                    ? 'Sent immediately — the 2-level approval queue is currently switched off (Settings).'
                    : 'Send attempted immediately (approval queue is off) but it failed — check Settings for the SMTP/mail configuration.');
            } else {
                Flash::set('success', 'Send submitted for approval.');
            }
        } catch (\Throwable $e) {
            Flash::setErrorFromException($e);
        }

        header("Location: /orders/{$orderId}");
    }

    /** Level 2 — approval queue. Shows both awaiting-approval and already-approved-but-not-yet-sent rows, since both are still cancellable. */
    public function approvalQueue(array $params): void
    {
        $user = AuthService::currentUser();
        $roleId = $user['role_id'] !== null ? (int) $user['role_id'] : null;

        View::render('email/approvals', [
            'pending'      => EmailLogRepository::awaitingDispatch(),
            // An approver needs to see the exact PDF going out, not just
            // trust the subject/body text — the "View attachment" link
            // only renders when they could actually open it.
            'canDownload'  => PermissionService::can((int) $user['id'], $roleId, 'download_pdf'),
        ], 'layout/base');
    }

    public function approve(array $params): void
    {
        $id = (int) $params['emailLogId'];
        try {
            EmailDispatchService::approveSend($id, (int) AuthService::currentUser()['id']);
            Flash::set('success', 'Send approved — will go out once its scheduled time arrives (dispatched by the cron job).');
        } catch (\Throwable $e) {
            Flash::setErrorFromException($e);
        }
        // App audit 5 Dec 2026: back to the card, which is now on the "Approved, not sent yet" tab.
        header('Location: /email-approvals#email-' . $id);
    }

    /** 90-item backlog Phase 4: force an already-approved deferred send out now, instead of waiting for scheduled_at + the next cron tick. */
    public function sendNow(array $params): void
    {
        $id = (int) $params['emailLogId'];
        try {
            $sent = EmailDispatchService::sendNowOverride($id, (int) AuthService::currentUser()['id']);
            if (!$sent && EmailDispatchService::$lastHoldReason !== null) {
                Flash::set('warning', EmailDispatchService::heldMessage(EmailDispatchService::$lastHoldReason)); // QA MTX-003
            } else {
                Flash::set($sent ? 'success' : 'error', $sent ? 'Sent.' : 'Send attempted now but it failed — check the mail configuration in Settings.');
            }
        } catch (\Throwable $e) {
            Flash::setErrorFromException($e);
        }
        header('Location: /email-approvals');
    }

    public function reject(array $params): void
    {
        $id = (int) $params['emailLogId'];
        try {
            EmailDispatchService::rejectSend($id, (int) AuthService::currentUser()['id'], trim((string) ($_POST['reason'] ?? '')));
            Flash::set('success', 'Send rejected.');
        } catch (\Throwable $e) {
            Flash::setErrorFromException($e);
        }
        header('Location: /email-approvals');
    }

    /**
     * Cancel a send still in its deferred window (pending_approval or
     * approved, not yet sent). Open to a Level-2 approver for any row, or
     * to anyone else only for a row they themselves requested — enforced
     * in the service, not by route-level permission, since ownership can't
     * be checked until the row is loaded. The redirect target is rebuilt
     * from a validated integer order id rather than trusted from the
     * request body, so this can't be used as an open redirect.
     */
    public function cancel(array $params): void
    {
        $id = (int) $params['emailLogId'];
        $user = AuthService::currentUser();
        $isApprover = PermissionService::can((int) $user['id'], $user['role_id'] !== null ? (int) $user['role_id'] : null, 'approve_email_send');

        $redirectTo = '/email-approvals';
        $orderId = (int) ($_POST['order_id'] ?? 0);
        if ($orderId > 0) {
            $redirectTo = "/orders/{$orderId}";
        }

        try {
            EmailDispatchService::cancelSend($id, (int) $user['id'], trim((string) ($_POST['reason'] ?? '')), $isApprover);
            Flash::set('success', 'Send cancelled before it went out.');
        } catch (\Throwable $e) {
            Flash::setErrorFromException($e);
        }
        header("Location: {$redirectTo}");
    }
}
