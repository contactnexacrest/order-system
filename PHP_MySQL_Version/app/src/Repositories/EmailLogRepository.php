<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Config\Database;

/**
 * Spec Section 10 — "EMAIL & DEFERRED SEND SYSTEM", 2-level approval.
 * Level 1 (any user with send permission) creates a row here in
 * 'pending_approval'. Level 2 (a privileged approver) flips it to
 * 'approved'/'rejected'. A cron script (app/cron/dispatch_deferred_emails.php)
 * is what actually sends 'approved' rows once scheduled_at has passed —
 * see that script's own docblock for why this isn't done synchronously.
 */
final class EmailLogRepository
{
    public static function create(
        ?int $orderId,
        ?int $documentId,
        ?string $templateKey,
        string $recipientEmail,
        string $subject,
        string $bodySnapshot,
        ?string $scheduledAt,
        int $requestedBy
    ): int {
        $pdo = Database::connection();
        $stmt = $pdo->prepare(
            'INSERT INTO email_log
                (order_id, document_id, template_key, recipient_email, subject, body_snapshot, scheduled_at, requested_by, status)
             VALUES
                (:order_id, :document_id, :template_key, :recipient_email, :subject, :body_snapshot, :scheduled_at, :requested_by, \'pending_approval\')'
        );
        $stmt->execute([
            'order_id'        => $orderId,
            'document_id'     => $documentId,
            'template_key'    => $templateKey,
            'recipient_email' => $recipientEmail,
            'subject'         => $subject,
            'body_snapshot'   => $bodySnapshot,
            'scheduled_at'    => $scheduledAt,
            'requested_by'    => $requestedBy,
        ]);
        return (int) $pdo->lastInsertId();
    }

    public static function find(int $id): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM email_log WHERE id = :id');
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    /** @return array<int, array<string,mixed>> */
    public static function forOrder(int $orderId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT * FROM email_log WHERE order_id = :order_id ORDER BY created_at DESC'
        );
        $stmt->execute(['order_id' => $orderId]);
        return $stmt->fetchAll();
    }

    /**
     * True if this document already has a send in flight — either awaiting
     * Level-2 approval or approved and waiting for its scheduled dispatch.
     * Used to block a second Level-1 request for the same document while
     * one is still active, rather than letting the buyer end up with two
     * competing sends.
     */
    public static function hasActiveSendFor(int $documentId): bool
    {
        $stmt = Database::connection()->prepare(
            // QA batch 3 MAIL-9: a row being sent right now ('sending') is in flight too.
            "SELECT 1 FROM email_log WHERE document_id = :document_id AND status IN ('pending_approval', 'approved', 'sending') LIMIT 1"
        );
        $stmt->execute(['document_id' => $documentId]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * External QA report L-42: same "already in flight" guard as
     * hasActiveSendFor(), for a generic (document_id IS NULL) template —
     * keyed on (order, template_key) since there's no document id to key
     * on. document_id = NULL never matches `= :document_id` in SQL, so
     * this can't just reuse the query above with a null parameter.
     */
    public static function hasActiveGenericSendFor(int $orderId, string $templateKey): bool
    {
        $stmt = Database::connection()->prepare(
            "SELECT 1 FROM email_log WHERE order_id = :order_id AND document_id IS NULL AND template_key = :template_key AND status IN ('pending_approval', 'approved') LIMIT 1"
        );
        $stmt->execute(['order_id' => $orderId, 'template_key' => $templateKey]);
        return (bool) $stmt->fetchColumn();
    }

    /** Level 2 approval queue. */
    public static function pendingApproval(): array
    {
        $stmt = Database::connection()->query(
            "SELECT el.*, o.order_reference
             FROM email_log el LEFT JOIN orders o ON o.id = el.order_id
             WHERE el.status = 'pending_approval'
             ORDER BY el.created_at"
        );
        return $stmt->fetchAll();
    }

    /**
     * The full deferred window — awaiting Level-2 approval, or already
     * approved but not yet dispatched (scheduled_at still in the future or
     * the cron job hasn't ticked yet). This is everything a "Cancel" action
     * can still stop before it becomes 'sent'.
     */
    /**
     * User-reported batch item 16: the Email Approvals sidebar link had
     * no pending-count badge, unlike Quotation Intake Review/PI Intake
     * Review/Notifications. Counts the exact same rows
     * awaitingDispatch() lists (pending_approval + approved-but-not-yet-
     * dispatched), so the badge number always matches what staff see
     * when they click through.
     */
    public static function awaitingDispatchCount(): int
    {
        $stmt = Database::connection()->query(
            "SELECT COUNT(*) AS c FROM email_log WHERE status IN ('pending_approval', 'approved')" . \App\Services\DivisionService::orderIdSql('order_id', true)
        );
        return (int) $stmt->fetch()['c'];
    }

    public static function awaitingDispatch(): array
    {
        // d.document_reference/document_type_code label the attachment link
        // in the approvals screen — an approver needs to see exactly what
        // they're sending (body_snapshot, already on el.*) and exactly what
        // PDF goes out with it before they can meaningfully decide.
        $stmt = Database::connection()->query(
            "SELECT el.*, o.order_reference, d.document_reference, dt.code AS document_type_code, dt.name AS document_type_name, ru.name AS requested_by_name
             FROM email_log el
             LEFT JOIN orders o ON o.id = el.order_id
             LEFT JOIN documents d ON d.id = el.document_id
             LEFT JOIN document_types dt ON dt.id = d.document_type_id
             LEFT JOIN users ru ON ru.id = el.requested_by
             WHERE el.status IN ('pending_approval', 'approved')" . \App\Services\DivisionService::orderIdSql('el.order_id', true) . "
             ORDER BY el.created_at DESC"
        );
        return $stmt->fetchAll();
    }

    public static function approve(int $id, int $approvedBy): void
    {
        Database::connection()->prepare(
            "UPDATE email_log SET status = 'approved', approved_by = :approved_by, approved_at = NOW() WHERE id = :id"
        )->execute(['approved_by' => $approvedBy, 'id' => $id]);
    }

    public static function reject(int $id, int $approvedBy, string $reason): void
    {
        Database::connection()->prepare(
            "UPDATE email_log SET status = 'rejected', approved_by = :approved_by, approved_at = NOW(), rejection_reason = :reason WHERE id = :id"
        )->execute(['approved_by' => $approvedBy, 'reason' => $reason, 'id' => $id]);
    }

    /** Approved rows due to send (cron dispatcher only). */
    public static function dueForSend(): array
    {
        $stmt = Database::connection()->query(
            "SELECT * FROM email_log WHERE status = 'approved' AND (scheduled_at IS NULL OR scheduled_at <= NOW())"
        );
        return $stmt->fetchAll();
    }

    /**
     * QA-5 EML-06: dispatch_deferred_emails.php can overlap itself (a slow
     * run still going when cPanel's next tick fires, or an in-process
     * scheduler racing an OS cron entry pointed at the same script) and
     * both runs' SELECT dueForSend() would see the same 'approved' row —
     * whichever thread reads first, both would then send it. Claiming the
     * row atomically first (UPDATE ... WHERE status = 'approved', checked
     * via affected-row count) means only one of the two racing UPDATEs can
     * ever win; the loser sees 0 rows affected and skips the send.
     *
     * @return bool true if THIS call won the claim (row was 'approved' and
     *   is now 'sending'); false if another run already claimed it first.
     */
    public static function claimForSend(int $id): bool
    {
        $stmt = Database::connection()->prepare(
            "UPDATE email_log SET status = 'sending' WHERE id = :id AND status = 'approved'"
        );
        $stmt->execute(['id' => $id]);
        return $stmt->rowCount() > 0;
    }

    public static function markSent(int $id): void
    {
        Database::connection()->prepare(
            "UPDATE email_log SET status = 'sent', sent_at = NOW() WHERE id = :id"
        )->execute(['id' => $id]);
    }

    /**
     * QA MTX-003 (D-280): the e-mail was held by testing mode or its switch in Admin › E-mail settings — nothing
     * failed and nothing was sent. Recorded as cancelled by the system (no cancelled_by) with the hold as the reason,
     * so it is not counted as a failure and the same send can be submitted again once the hold is lifted.
     */
    public static function markHeld(int $id, string $reason): void
    {
        Database::connection()->prepare(
            "UPDATE email_log SET status = 'cancelled', cancelled_by = NULL, cancelled_at = NOW(), cancellation_reason = :reason WHERE id = :id"
        )->execute(['reason' => mb_substr($reason, 0, 500), 'id' => $id]);
    }

    public static function markFailed(int $id): void
    {
        Database::connection()->prepare(
            "UPDATE email_log SET status = 'failed' WHERE id = :id"
        )->execute(['id' => $id]);
    }

    /**
     * Pulls a send back before it goes out — from 'pending_approval'
     * (Level-1 requester changed their mind before anyone reviewed it) or
     * from 'approved' (still sitting in its deferred window, not yet
     * picked up by the cron dispatcher). Once a row is 'sent' this can no
     * longer apply to it — see EmailDispatchService::cancelSend()'s status
     * check.
     */
    public static function cancel(int $id, int $cancelledBy, string $reason): void
    {
        Database::connection()->prepare(
            "UPDATE email_log SET status = 'cancelled', cancelled_by = :cancelled_by, cancelled_at = NOW(), cancellation_reason = :reason WHERE id = :id"
        )->execute(['cancelled_by' => $cancelledBy, 'reason' => $reason, 'id' => $id]);
    }
}
