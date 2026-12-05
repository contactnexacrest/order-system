<?php
use App\Config\Env;
use App\Helpers\Csrf;
use App\Helpers\Dates;
use App\Helpers\LeadTimeDisplay;
use App\Repositories\CaFyLockRepository;
use App\Repositories\OrderCancellationRepository;
use App\Services\AuthService;
use App\Services\DocumentGenerationService;
use App\Services\OrderEditGuard;
use App\Services\PermissionService;

$currentUser = AuthService::currentUser();
$canViewReports = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'view_reports');
$canEditLockedData = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'edit_locked_data');
$canManageOrders = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'manage_orders');
$canManageSuppliers = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'manage_suppliers');
$canManageLogisticsPartners = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'manage_logistics_partners');
// QA-5 RBAC-03/04: duty-specific split of manage_orders — see docs/seed.sql.
$canManagePayments = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'manage_payments');
// External QA report Q-ROLE-1: clearing a buyer payment (confirming the
// bank actually received it) is split out of manage_payments (recording
// what the client says they sent) so the same person can't do both.
$canClearPayments = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'clear_payments');
// Gap list G-5 (owner, 1 Nov 2026): part payments — each receipt, what is still owed, and a manager's reason to clear short.
$canApproveShort = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'approve_short_payment');
$renderReceipts = static function (string $leg, ?array $milestone = null) use ($order, $sees, $canViewInrActual): void {
    // R9-N01 (QA Round 9/10): the rupees the bank credited and the rate are shown only with inr_actual_view.
    $__inr = !empty($canViewInrActual);
    // Owner decision D-214, phase 2: a department that may not see buyer payments sees no amounts here.
    if (empty($sees['buyer_payments'])) {
        return;
    }
    $__s = \App\Services\PartPaymentService::summary((int) $order['id'], $leg, $milestone);
    if ($__s['receipts'] === [] && $__s['shortfall'] === null) {
        return;
    }
    $__cur = (string) ($order['currency_code'] ?? '');
    echo '<div class="part-payments small" data-part-payments="' . htmlspecialchars($leg) . '"><table class="list compact"><tr><th>Received on</th><th>Amount</th>' . ($__inr ? '<th>INR credited</th><th>Rate</th>' : '') . '<th>Bank reference</th><th>Recorded by</th></tr>';
    foreach ($__s['receipts'] as $__r) {
        // Owner 2 Nov 2026: the reason a receipt differed, and any bank charges the banks deducted.
        $__why = match ($__r['difference_reason'] ?? null) {
            'bank_charges' => ' <small class="muted">+ ' . htmlspecialchars(\App\Services\PartPaymentService::money($__cur, (float) $__r['bank_charges'])) . ' bank charges (' . ($__inr ? '&#8377;' . \App\Helpers\MoneyFormat::indian((float) $__r['bank_charges_inr'], 2) . ', ' : '') . 'order cost)</small>',
            'short' => ' <small class="muted">· buyer paid less</small>',
            'excess' => ' <small class="muted">· buyer paid more</small>',
            default => '',
        };
        // Follow-up (2 Nov 2026): the reason chosen from the Admin list (or typed in).
        if ($__why !== '' && !empty($__r['difference_reason_text'])) {
            $__why .= ' <small class="muted">— ' . htmlspecialchars((string) $__r['difference_reason_text']) . (!empty($__r['difference_reason_custom']) ? ' (typed in)' : '') . '</small>';
        }
        // Owner (2 Nov 2026): our own bank's fee on this credit, booked as an order cost with the receipt.
        if ($__inr && !empty($__r['own_bank_charges_inr'])) {
            $__why .= ' <small class="muted">· our bank\'s charges &#8377;' . \App\Helpers\MoneyFormat::indian((float) $__r['own_bank_charges_inr'], 2) . ' (order cost)</small>';
        }
        // D-244 (4 Nov 2026): the rupees the bank credited, and why they differ from the bank's rate when they do.
        if (!$__inr) {
            // R9-N01: no rupees or rates without inr_actual_view.
        } elseif (($__r['rate_gap_choice'] ?? null) === 'bank_charges') {
            $__why .= ' <small class="muted">· the bank kept &#8377;' . \App\Helpers\MoneyFormat::indian((float) $__r['rate_gap_inr'], 2) . ' at its rate &#8377;' . htmlspecialchars(rtrim(rtrim(number_format((float) $__r['bank_rate'], 4), '0'), '.')) . ' (order cost "Bank Charges")</small>';
        } elseif (($__r['rate_gap_choice'] ?? null) === 'other') {
            $__why .= ' <small class="muted">· &#8377;' . \App\Helpers\MoneyFormat::indian(abs((float) $__r['rate_gap_inr']), 2) . ' apart from the bank\'s rate &#8377;' . htmlspecialchars(rtrim(rtrim(number_format((float) $__r['bank_rate'], 4), '0'), '.')) . ' — ' . htmlspecialchars((string) $__r['rate_gap_reason']) . '</small>';
        }
        $__inrCell = ($__r['inr_credited'] ?? null) !== null ? '&#8377;' . \App\Helpers\MoneyFormat::indian((float) $__r['inr_credited'], 2) : '<span class="muted">not known yet</span>';
        echo '<tr><td>' . htmlspecialchars(Dates::short((string) $__r['received_on'])) . '</td><td>' . htmlspecialchars(\App\Services\PartPaymentService::money($__cur, (float) $__r['amount'])) . $__why . '</td>'
            . ($__inr ? '<td>' . $__inrCell . '</td><td>' . ($__r['exchange_rate'] !== null ? '&#8377;' . htmlspecialchars(rtrim(rtrim(number_format((float) $__r['exchange_rate'], 4), '0'), '.')) : '—') . '</td>' : '')
            . '<td>' . htmlspecialchars((string) ($__r['bank_reference'] ?? '—')) . '</td><td>'
            . htmlspecialchars((string) ($__r['recorded_by_name'] ?? '—')) . '</td></tr>';
    }
    echo '</table><p>';
    if ($__s['expected'] !== null) {
        echo 'Due: <strong>' . htmlspecialchars(\App\Services\PartPaymentService::money($__cur, $__s['expected'])) . '</strong> &middot; received so far: <strong>' . htmlspecialchars(\App\Services\PartPaymentService::money($__cur, $__s['received'])) . '</strong> &middot; ';
        if ($__s['owed'] > \App\Services\PartPaymentService::TOLERANCE) {
            echo '<strong class="text-warning">still owed: ' . htmlspecialchars(\App\Services\PartPaymentService::money($__cur, $__s['owed'])) . '</strong>';
        } elseif ($__s['owed'] < -\App\Services\PartPaymentService::TOLERANCE) {
            echo 'paid ' . htmlspecialchars(\App\Services\PartPaymentService::money($__cur, -$__s['owed'])) . ' more than due';
        } else {
            echo 'received in full';
        }
    } else {
        echo 'Received so far: <strong>' . htmlspecialchars(\App\Services\PartPaymentService::money($__cur, $__s['received'])) . '</strong>';
    }
    echo '</p>';
    if ($__s['shortfall'] !== null) {
        $__sf = $__s['shortfall'];
        echo '<p class="notice notice-warning">Cleared short by ' . htmlspecialchars(\App\Services\PartPaymentService::money($__cur, (float) $__sf['shortfall_amount'])) . ' on ' . htmlspecialchars(Dates::short(substr((string) $__sf['approved_at'], 0, 10)))
            . ': approved by ' . htmlspecialchars((string) ($__sf['approved_by_name'] ?? '—')) . ' — ' . ($__sf['treatment'] === 'carried_to_balance' ? 'carried into the balance' : 'written off') . '. Reason: ' . htmlspecialchars((string) $__sf['reason']) . '</p>';
    }
    echo '</div>';
};
$shortReasonField = static function (string $leg, ?array $milestone = null) use ($order, $canApproveShort, $sees): string {
    if (empty($sees['buyer_payments'])) {
        return '';
    }
    $__s = \App\Services\PartPaymentService::summary((int) $order['id'], $leg, $milestone);
    if ($__s['owed'] === null || $__s['owed'] <= \App\Services\PartPaymentService::TOLERANCE) {
        return '';
    }
    $__owed = htmlspecialchars(\App\Services\PartPaymentService::money((string) ($order['currency_code'] ?? ''), $__s['owed']));
    if (!$canApproveShort) {
        return '<p class="notice notice-warning small">' . $__owed . ' is still owed — record the rest when it arrives. Only a manager with "Approve short payment" can clear it short.</p>';
    }
    // Owner decision D-245 P3: what the shortfall is decides the associate's commission (not asked for the advance — it is carried into the balance).
    $__kind = '';
    if ($leg !== 'advance') {
        $__kind = '<label>What is this shortfall? * <select name="short_kind" required><option value="">Choose…</option>';
        foreach (\App\Services\AssociateCommission::SETTLEMENT_KINDS as $__k => $__l) {
            $__kind .= '<option value="' . $__k . '">' . htmlspecialchars($__l) . '</option>';
        }
        $__kind .= '</select></label>';
    }
    return $__kind . '<label>Reason for clearing it short * <small class="muted">(' . $__owed . ' still owed — recorded and shown on the order)</small><textarea name="short_reason" required minlength="10" maxlength="500" rows="2" placeholder="At least 10 characters — say why"></textarea></label>';
};
// Owner decision 2026-10-30: each stage's gating button says, before the
// click, which of the stage's documents still need generating, approving or
// sending (the rule stageDocumentBlockedBy() enforces), and stays disabled
// until they are done.
$stageGate = [];
foreach ([2, 3, 4, 5, 6, 7, 8] as $__gs) {
    $stageGate[$__gs] = \App\Services\DocumentGenerationService::stageDocumentGate((int) $order['id'], $__gs);
}
$stageGateDisabled = static fn (int $stage): string => $stageGate[$stage] !== [] ? ' disabled title="See the note above: this stage\'s document is not finished yet."' : '';
$stageGateNotice = static function (int $stage, string $action) use ($stageGate): string {
    if ($stageGate[$stage] === []) {
        return '';
    }
    $mailOn = \App\Services\EmailDispatchService::mailSendingEnabled();
    $items = array_map(static function (array $d) use ($mailOn): string {
        $todo = match ($d['todo']) {
            'generate' => 'not generated yet — generate it, then get it approved' . ($d['buyer_facing'] && $mailOn ? ' and sent to the buyer' : ''),
            'approve' => 'waiting for approval',
            'approve_send' => 'waiting for approval, then sending to the buyer',
            default => 'approved — waiting to be sent to the buyer',
        };
        return '<strong>' . htmlspecialchars($d['name']) . '</strong>: ' . $todo;
    }, $stageGate[$stage]);
    return '<p class="review-banner info stage-gate">&#8505; <span>Before you can ' . htmlspecialchars($action) . ': ' . implode('; ', $items)
        . '. <a href="/reviews">Open Document Review &amp; Approval</a></span></p>';
};
// Owner decision 2026-10-30: the team incentive box (Step 12d) — manage_incentives; D-245 P4: the ED
// (view_price_buildup) sees it read-only, and only manage_pricing (the MD) changes or locks it.
$__incRole = $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null;
$canManageIncentives = PermissionService::can((int) $currentUser['id'], $__incRole, 'manage_incentives');
$incentiveCanEdit = PermissionService::can((int) $currentUser['id'], $__incRole, 'manage_pricing');
$__incSee = $canManageIncentives || PermissionService::can((int) $currentUser['id'], $__incRole, 'view_price_buildup');
if ($__incSee) {
    $incentiveRow = \App\Repositories\IncentiveRepository::forOrder((int) $order['id']);
    $incentiveCalc = \App\Services\IncentiveService::calculate((int) $order['id']);
    $incentivePayouts = \App\Repositories\IncentiveRepository::payoutsForOrder((int) $order['id']);
    $incentiveUsers = \App\Repositories\UserRepository::listActive();
    $incentiveHistory = \App\Repositories\IncentiveRepository::history((int) $order['id']);
    // Owner 2 Nov 2026 (point 10): nothing associate-related when the client has no associate.
    $__hasAsStmt = \App\Config\Database::connection()->prepare('SELECT 1 FROM clients WHERE id = :c AND associate_id IS NOT NULL');
    $__hasAsStmt->execute(['c' => (int) $order['client_id']]);
    $incentiveHasAssociate = $__hasAsStmt->fetchColumn() !== false;
    // Owner request (3 Nov 2026): Step 12d only while the team incentive program is on — or, when it is
    // off, for an associate's commission; D-245 P4: also for the MD, who may set an incentive by hand.
    $incentiveProgramOn = \App\Services\IncentiveService::settings()['enabled'];
}
$showIncentiveStep = $__incSee && (($incentiveProgramOn ?? false) || !empty($incentiveHasAssociate) || !empty($incentiveRow['associate_id'])
    || $incentiveCanEdit || ($incentiveRow['incentive_mode'] ?? 'global') !== 'global' || !empty($incentiveRow['locked_at']));
// External QA report Q-ROLE-3: split out of manage_order_financials so
// Accounts can confirm supplier payments without gaining the broader
// financials permission's access to cost entries/export benefits/the
// profitability report.
$canManageSupplierPayments = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'manage_supplier_payments');
$canManageLogisticsBills = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'manage_logistics_bills');
$canManageShipping = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'manage_shipping');
$canCloseOrders = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'close_orders');
// Owner decision D-214, phase 2: the Supplier PO and production belong to Procurement; settling to Finance.
$canManageSupplierPo = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'manage_supplier_po');
$canSettleOrders = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'settle_orders');
// Payment Ledger / Payment Snapshot (new): "only able to see the needed things" —
// general staff see payment STATUS only (received/not received, dates), amounts
// are restricted to manage_payments/close_orders (and Super Admin, already
// covered transitively since PermissionService::can() bypasses for an
// effective Super Admin on either check above).
// Owner decision D-214, phase 2: amounts only for a department that may see buyer payments.
$canViewPaymentAmounts = $sees['buyer_payments'];
$canViewAuditLog = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'view_audit_log');
// docs/schema.sql Section AO — split out of manage_orders so enabling the client-facing dispute button is privileged-only by default.
$canManageDisputes = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'manage_disputes');
// External QA report U-01: the /orders/{id}/disputes route itself accepts
// either of these two (see public_html/index.php) — this page's own link
// to it must use the exact same check, not just $canManageDisputes alone,
// or a respond_to_disputes-only role (e.g. Export Executive) sees a link
// that 403s.
$canRespondToDisputes = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'respond_to_disputes');
$canViewOrderDisputes = $canManageDisputes || $canRespondToDisputes;
// docs/schema.sql Section BX — a Complaint is not a Dispute: same split, own permissions.
$canManageComplaints = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'manage_complaints');
$canRespondToComplaints = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'respond_to_complaints');
$canViewOrderComplaints = $canManageComplaints || $canRespondToComplaints;
// External QA report U-01: /compliance-task-types is Admin-only (the
// close_orders permission that gates the section around this link below
// is a much broader grant).
$canManageComplianceTaskTypes = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'manage_compliance_task_types');
// External QA report U-01: /orders/{id}/email/compose and .../email/send both require this (see public_html/index.php) — Accounts Executive and Viewer / Auditor both lack it.
$canGenerateDocuments = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'generate_documents');
// Owner decision D-226: Export Compliance — the checklist, the COO Prep Sheet, benefit claims and
// government / agency documents, each through its own narrow permission.
$canManageComplianceChecklist = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'manage_compliance_checklist');
$canFileBenefitClaims = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'manage_export_benefit_claims');
$canGenerateComplianceDocuments = $canGenerateDocuments || PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'generate_compliance_documents');
$canUploadOrderDocuments = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'upload_order_documents');
// QA Round 5, R5-20: every form and link on this page is shown only to
// someone its route would let through (the route checks stay as well).
$canApproveDocuments = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'approve_documents');
$canCrossVerifyDocuments = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'cross_verify_documents');
$canDownloadPdf = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'download_pdf');
$canListOrders = \App\Helpers\PermittedLinks::currentUserMayOpen('/orders');
$canOpenClient = \App\Helpers\PermittedLinks::currentUserMayOpen('/clients');
// Phase 7: a narrow exception to a financial year lock — see CaFyLockGuard.
$canOverrideFyLock = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'ca_fy_lock_override');
// Order-Edit feature — product-row edits/duplication once Order Confirmation is reached — see OrderEditGuard.
$isPostConfirmationOrder = OrderEditGuard::isPostConfirmation($order['current_stage_number'] !== null ? (int) $order['current_stage_number'] : null);
$canOverrideOrderEdit = OrderEditGuard::canOverride((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null);
// 90-item backlog Phase 6 Item 4 — the stricter lock check sits in front of the post-confirmation one.
$isLockedOrder = (bool) $order['is_locked'];
$canOverrideLockEdit = OrderEditGuard::canOverrideLock((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null);
$__productCategories = \App\Repositories\ProductCategoryRepository::all();
$canEditProducts = $canManageOrders && $sees['selling'] && (!$isLockedOrder || $canOverrideLockEdit) && (!$isPostConfirmationOrder || $canOverrideOrderEdit);
// Owner decision D-342: once the approved Quotation (D-370: or, failing that, the approved PI) fixed prices and products, the lines change only through an amendment (no override).
$pricesFixed = \App\Services\PriceLock::isFixed($order);
if ($pricesFixed) {
    $canEditProducts = false;
}

// CA / Accounting module (Phase 1) — one small widget per settlement leg,
// rendered inline in the Payment Status section rather than a separate
// page, since the whole point is capturing the INR actual the same day
// the leg clears (see schema.sql comment on order_payment_status).
$usersById = [];
foreach ($activeUsers as $u) {
    $usersById[(int) $u['id']] = $u['name'];
}
// Owner request (2026-10-26): a remittance is recorded together with the
// day's exchange rate, and once recorded the card reads it back as one
// statement — "we received X at today's exchange rate of Y".
$remittanceRecordedNote = function (string $leg, string $nextStep) use ($payment, $order, $sees, $canViewInrActual): string {
    $clearedAt = $payment[$leg . '_cleared_at'] ?? null;
    $after = $clearedAt ? 'Cleared on ' . date('d M Y', strtotime((string) $clearedAt)) . '.' : $nextStep;
    // Owner decision D-214, phase 2: a department that may not see buyer payments sees only that it came in.
    if (!$sees['buyer_payments']) {
        $receivedAt = $payment[$leg . '_remittance_received_at'] ?? null;
        return '<p class="remit-recorded"><strong>&#10003; Remittance recorded' . ($receivedAt ? ' on ' . htmlspecialchars(date('d M Y', strtotime((string) $receivedAt))) : '') . '.</strong> <span class="muted">' . htmlspecialchars($after) . '</span></p>';
    }
    $amount = $payment[$leg . '_amount'] ?? null;
    $rate = $payment[$leg . '_exchange_rate'] ?? null;
    $receivedAt = $payment[$leg . '_remittance_received_at'] ?? null;
    $currency = htmlspecialchars((string) ($order['currency_code'] ?? ''));
    $text = 'Received ' . $currency . ' ' . number_format((float) $amount, 2)
        . ($receivedAt ? ' on ' . htmlspecialchars(date('d M Y', strtotime((string) $receivedAt))) : '');
    $inrActual = $payment[$leg . '_inr_actual'] ?? null;
    // D-244 (4 Nov 2026): the rupees the bank credited, when known, with the rate worked out from them.
    // R9-N01: the rupees and the rate only for inr_actual_view holders; others read just what was received.
    $text .= empty($canViewInrActual) ? '.' : ($inrActual !== null && $rate !== null
        ? ' — &#8377;' . \App\Helpers\MoneyFormat::indian((float) $inrActual, 2) . ' credited by the bank (exchange rate &#8377;' . number_format((float) $rate, 4) . ').'
        : ($rate !== null
        ? ' at today\'s exchange rate of &#8377;' . number_format((float) $rate, 4) . ' (= &#8377;' . \App\Helpers\MoneyFormat::indian((float) $amount * (float) $rate, 2) . ').'
        : ' — exchange rate not recorded yet (record it below).'));
    // Owner rule D-212: the bank reference it was recorded with.
    if (!empty($payment[$leg . '_bank_reference'])) {
        $text .= ' Bank ref ' . htmlspecialchars((string) $payment[$leg . '_bank_reference']) . '.';
    }
    return '<p class="remit-recorded"><strong>&#10003; ' . $text . '</strong> <span class="muted">' . htmlspecialchars($after) . '</span></p>';
};

// Batch 3 #3 — each settlement leg carries its own exchange rate (advance/
// balance/freight each clear on their own date, at their own market
// rate), so the rate widget is rendered per-leg, right alongside that
// leg's own INR Actual widget, instead of one shared order-wide widget.
$renderExchangeRateWidget = function (string $leg, string $label) use ($payment, $order, $canViewInrActual, $canEditInrActual, $canOverrideFyLock, $usersById): void {
    // 90-item backlog "exchange-rate-at-clearing-time": this widget used
    // to only ever render from inside $renderInrActualWidget, which
    // itself returns early until the leg is marked CLEARED — but
    // ca-02-revenue-reports.md's own spec says the rate is "typically
    // entered once that leg is about to clear, whenever your accounts
    // team fixes a working rate for it" — i.e. BEFORE clearing, as an
    // anticipatory estimate, not after. Gating on cleared_at made that
    // impossible: the box simply didn't exist yet, so staff could never
    // record a rate ahead of the INR actual the way the SOP describes,
    // and OrderProfitabilityService's "uncleared leg estimated using its
    // own rate" branch could never have a rate to use in practice. Now
    // gated on the leg's amount being on record (received) instead of
    // cleared — the same point "about to clear" first becomes true.
    if (!$canViewInrActual || ($payment[$leg . '_amount'] ?? null) === null) {
        return;
    }
    $rate = $payment[$leg . '_exchange_rate'] ?? null;
    $setBy = $payment[$leg . '_exchange_rate_set_by'] ?? null;
    $setByName = $setBy !== null ? ($usersById[(int) $setBy] ?? ('User #' . $setBy)) : null;
    $lockMessage = CaFyLockRepository::lockMessageForDate($payment[$leg . '_cleared_at'] ?? null);
    ?>
    <div style="margin-top:8px; padding-top:8px; border-top:1px solid rgba(0,0,0,0.08);">
      <strong style="font-size:0.85em;"><?= htmlspecialchars($label) ?> Exchange Rate</strong><br>
      <?php // Owner decision (2026-10-26, t4): the rate is recorded with the remittance itself, so there is no separate "Record/Update Rate" box any more — only a collapsed, reasoned correction for a mistyped rate, for inr_actual_edit holders. ?>
      <?php if ($rate !== null): ?>
        <span class="muted small">Received @ &#8377;<?= \App\Helpers\MoneyFormat::indian((float) $rate, 4) ?> per 1 <?= htmlspecialchars((string) ($order['currency_code'] ?? '')) ?> — set <?= htmlspecialchars((string) ($payment[$leg . '_exchange_rate_set_at'] ?? '')) ?><?= $setByName ? ' by ' . htmlspecialchars($setByName) : '' ?>. Worked out from the INR credited by the bank — or, where the INR was not known yet, the rate typed with the remittance, used for an estimate until the INR actual is recorded.</span>
      <?php else: ?>
        <span class="muted small">No exchange rate on record for this older entry.</span>
      <?php endif; ?>
      <?php if ($canEditInrActual && $lockMessage !== null && !$canOverrideFyLock): ?>
        <br><span class="muted small">&#128274; <?= htmlspecialchars($lockMessage) ?></span>
      <?php elseif ($canEditInrActual): ?>
        <details class="rate-correction" style="margin-top:6px;">
          <summary class="muted small"><?= $rate !== null ? 'Correct a wrongly typed rate' : 'Add the missing rate' ?></summary>
          <?php if ($lockMessage !== null): ?>
            <p class="muted small" style="margin:6px 0 0;">&#9888; <?= htmlspecialchars($lockMessage) ?> You hold the override permission — submitting below will be logged.</p>
          <?php endif; ?>
          <form method="post" action="/orders/<?= (int) $order['id'] ?>/payment/<?= $leg ?>/exchange-rate" style="margin-top:6px;">
            <?= Csrf::field() ?>
            <label>@ Exchange Rate * <small class="muted">(&#8377; per 1 <?= htmlspecialchars((string) ($order['currency_code'] ?? '')) ?>)</small><input type="number" step="0.0001" min="0.0001" name="<?= $leg ?>_exchange_rate" placeholder="e.g. 88.5000" required></label>
            <?php if ($rate !== null): ?>
            <label>Reason for the correction *<input type="text" name="correction_reason" required minlength="<?= \App\Helpers\ReasonValidator::MIN_LENGTH ?>" placeholder="e.g. typed 8.35 instead of 83.50"></label>
            <?php endif; ?>
            <button type="submit" class="btn-sm"><?= $rate !== null ? 'Correct Rate' : 'Save Rate' ?></button>
          </form>
        </details>
      <?php endif; ?>
    </div>
    <?php
};

$renderInrActualWidget = function (string $leg, string $label) use ($payment, $order, $canViewInrActual, $canEditInrActual, $canDeleteInrActual, $canOverrideFyLock, $usersById): void {
    $clearedAt = $payment[$leg . '_cleared_at'] ?? null;
    if ($clearedAt === null || !$canViewInrActual) {
        return;
    }
    $amount = $payment[$leg . '_inr_actual'] ?? null;
    $recordedAt = $payment[$leg . '_inr_actual_recorded_at'] ?? null;
    $recordedBy = $payment[$leg . '_inr_actual_recorded_by'] ?? null;
    $recordedByName = $recordedBy !== null ? ($usersById[(int) $recordedBy] ?? ('User #' . $recordedBy)) : null;
    $legRate = $payment[$leg . '_exchange_rate'] ?? null;
    $foreignAmount = $payment[$leg . '_amount'] ?? null;
    $forexGainLoss = ($amount !== null && $legRate !== null && $foreignAmount !== null)
        ? (float) $amount - ((float) $foreignAmount * (float) $legRate)
        : null;
    $fircReference = $payment[$leg . '_firc_reference'] ?? null;
    $fircReceivedAt = $payment[$leg . '_firc_received_at'] ?? null;
    $lockMessage = CaFyLockRepository::lockMessageForDate($clearedAt);
    ?>
    <div class="review-banner info" style="margin-top:10px;">
      <div style="width:100%;">
        <strong><?= htmlspecialchars($label) ?> — INR Actual (CA/Accounting)</strong><br>
        <?php if ($amount !== null): ?>
          <span>&#8377;<?= \App\Helpers\MoneyFormat::indian((float) $amount, 2) ?> credited — recorded <?= htmlspecialchars((string) $recordedAt) ?><?= $recordedByName ? ' by ' . htmlspecialchars($recordedByName) : '' ?></span>
          <?php if (($lockMessage === null || $canOverrideFyLock) && $canDeleteInrActual): ?>
            <?php if ($lockMessage !== null): ?>
              <span class="muted small">(&#9888; override — logged)</span>
            <?php endif; ?>
            <form method="post" action="/orders/<?= (int) $order['id'] ?>/payment/<?= $leg ?>/inr-actual/delete" style="display:inline; margin-left:8px;" onsubmit="return confirm('Remove the recorded INR actual amount for this leg? Only do this to correct a mis-entry.');">
              <?= Csrf::field() ?>
              <button type="submit" class="btn-sm btn-danger">Remove</button>
            </form>
          <?php endif; ?>
          <?php if ($forexGainLoss !== null): ?>
            <br><span class="muted small">Forex <?= $forexGainLoss >= 0 ? 'gain' : 'loss' ?>: &#8377;<?= \App\Helpers\MoneyFormat::indian(abs($forexGainLoss), 2) ?> vs. this leg's own recorded rate.</span>
          <?php endif; ?>
        <?php elseif ($lockMessage !== null && !$canOverrideFyLock): ?>
          <span class="muted">&#128274; <?= htmlspecialchars($lockMessage) ?></span>
        <?php elseif ($canEditInrActual): ?>
          <?php if ($lockMessage !== null): ?>
            <p class="muted small" style="margin:0 0 6px;">&#9888; <?= htmlspecialchars($lockMessage) ?> You hold the override permission — submitting below will be logged.</p>
          <?php endif; ?>
          <form method="post" action="/orders/<?= (int) $order['id'] ?>/payment/<?= $leg ?>/inr-actual">
            <?= Csrf::field() ?>
            <label>INR Amount Actually Credited *<input type="text" name="<?= $leg ?>_inr_actual" required placeholder="e.g. 150000.00"></label>
            <button type="submit" class="btn-sm"><?= $lockMessage !== null ? 'Override &amp; Record' : 'Record INR Actual' ?></button>
          </form>
        <?php else: ?>
          <span class="muted">Not yet recorded — needs someone with the "Add/edit INR actual" permission.</span>
        <?php endif; ?>

        <div style="margin-top:8px; padding-top:8px; border-top:1px solid rgba(0,0,0,0.08);">
          <strong style="font-size:0.85em;">FIRC / eBRC Reference</strong><br>
          <?php if ($fircReference !== null): ?>
            <span class="muted small"><?= htmlspecialchars($fircReference) ?> (received <?= htmlspecialchars((string) $fircReceivedAt) ?>)</span>
          <?php elseif ($lockMessage !== null && !$canOverrideFyLock): ?>
            <span class="muted small">&#128274; <?= htmlspecialchars($lockMessage) ?></span>
          <?php elseif ($canEditInrActual): ?>
            <?php if ($lockMessage !== null): ?>
              <p class="muted small" style="margin:0 0 6px;">&#9888; <?= htmlspecialchars($lockMessage) ?> You hold the override permission — submitting below will be logged.</p>
            <?php endif; ?>
            <form method="post" action="/orders/<?= (int) $order['id'] ?>/payment/<?= $leg ?>/firc">
              <?= Csrf::field() ?>
              <label>FIRC/eBRC Reference *<input type="text" name="<?= $leg ?>_firc_reference" required placeholder="e.g. FIRC/HDFC/2026/0412"></label>
              <label>Received On<input type="date" name="<?= $leg ?>_firc_received_at" value="<?= date('Y-m-d') ?>"></label>
              <button type="submit" class="btn-sm"><?= $lockMessage !== null ? 'Override &amp; Record' : 'Record FIRC/eBRC' ?></button>
            </form>
          <?php else: ?>
            <span class="muted small">Not yet recorded.</span>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <?php
};

// 90-item backlog #80: a small sequential sub-step badge (1a, 1b, 2a...)
// placed next to each stage's own primary staff actions — the literal
// order of operations within a stage — so staff can't skip or forget a
// step. Purely a display label: it carries no gating logic of its own,
// gating already lives in the controller actions these buttons post to.
$stepBadge = static fn(string $label): string => '<span class="step-badge" title="Step ' . htmlspecialchars($label) . '">' . htmlspecialchars($label) . '</span> ';

$stage1 = $stageByNumber[1] ?? null;
$stage2 = $stageByNumber[2] ?? null;
$stage3 = $stageByNumber[3] ?? null;
$stage4 = $stageByNumber[4] ?? null;
$stage5 = $stageByNumber[5] ?? null;
$stage6 = $stageByNumber[6] ?? null;
$stage7 = $stageByNumber[7] ?? null;
$stage8 = $stageByNumber[8] ?? null;
$stage9 = $stageByNumber[9] ?? null;

$hasQt = $stage1 && $stage1['status'] === 'gate_passed';
$hasBuyerPo = $stage2 && $stage2['status'] === 'gate_passed';
$advanceCleared = $stage3 && $stage3['status'] === 'gate_passed';
// Step 5 payment-method fork: when this order's preset set payment_method
// = 'LC' (snapshotted onto the order at creation, never Amendment-updatable
// — see docs/schema.sql), the LC leg (Record LC Details / Confirm LC
// Usable) replaces the cash-advance leg (Record Advance Remittance / Mark
// Advance Cleared) entirely — only one of the two ever renders.
$isLcPayment = ($order['payment_method'] ?? 'CASH_ADVANCE') === 'LC';
// Owner decision: with email sending off there is no "Send to Buyer"
// action — a document counts as sent once approved
// (EmailDispatchService::markSentIfMailDisabled()).
$mailSendingEnabled = \App\Services\EmailDispatchService::mailSendingEnabled();
$messageMailOn = \App\Services\EmailPolicy::allows('buyer_messages', 'buyer'); // D-280: order messages have their own switch
$lcConfirmed = $orderLcDetails && $orderLcDetails['lc_confirmed_at'] !== null;
$buyerAcknowledged = $stage4 && $stage4['status'] === 'gate_passed';
$ocDocGenerated = (bool) array_filter($documents, static fn(array $d): bool => $d['document_type_code'] === 'OC');
// 90-item backlog #52/#53: confirmSupplierSigned()/recordBalancePayment() now
// require their commercial document to actually exist — these drive the
// matching UI hints (closest existing precedent: $ocDocGenerated above).
$suppoDocGenerated = (bool) array_filter($documents, static fn(array $d): bool => $d['document_type_code'] === 'SUPPO');
$ciDocGenerated = (bool) array_filter($documents, static fn(array $d): bool => $d['document_type_code'] === 'CI');
$supplierSigned = $stage5 && $stage5['status'] === 'gate_passed';
$isFob = strtoupper((string) $order['incoterm_code']) === 'FOB';
$freightCleared = $stage6 && $stage6['status'] === 'gate_passed';
$blIssued = $stage7 && $stage7['status'] === 'gate_passed';
$balanceCleared = $stage8 && $stage8['status'] === 'gate_passed';
// Gap list G-1: a "before shipment" balance can be cleared before Stage 8 is passed.
$balanceMoneyCleared = $balanceCleared || !empty($payment['balance_cleared_at']);
$orderClosed = $order['status'] === 'complete';

// Payment Snapshot + Payment Ledger data, computed here (rather than down
// where they're displayed) so the Order Details at-a-glance summary below
// can also reference the same $paymentLegs without a second pass. Amounts
// are gated per $canViewPaymentAmounts (see above) — everyone who can view
// the order sees the STATUS of each leg; only manage_payments/close_orders
// (Super Admin already covered transitively) see the actual figures.
$paymentLegs = [
    ['label' => 'Advance', 'amount' => $payment['advance_amount'] ?? null, 'received_at' => $payment['advance_remittance_received_at'] ?? null, 'cleared_at' => $payment['advance_cleared_at'] ?? null],
    ['label' => 'Freight', 'amount' => $payment['freight_amount'] ?? null, 'received_at' => $payment['freight_remittance_received_at'] ?? null, 'cleared_at' => $payment['freight_cleared_at'] ?? null],
    ['label' => 'Balance', 'amount' => $payment['balance_amount'] ?? null, 'received_at' => $payment['balance_remittance_received_at'] ?? null, 'cleared_at' => $payment['balance_cleared_at'] ?? null],
];
// Owner decision (2026-10-26): the full ledger (supplier payments, every
// expense, export benefits, INR values and the net) only for
// manage_order_financials holders — see OrderLedgerService.
$ledger = \App\Services\OrderLedgerService::forOrder((int) $order['id'], (string) ($order['currency_code'] ?? ''), !empty($canManageOrderFinancials));
$ledgerEvents = $ledger['rows'];
$ledgerTotals = $ledger['totals'];
$paymentLegsResolved = count(array_filter($paymentLegs, static fn(array $l): bool => $l['cleared_at'] !== null));
$paymentLegsApplicable = count(array_filter($paymentLegs, static fn(array $l): bool => $l['amount'] !== null || $l['received_at'] !== null));

// Order Details at-a-glance summary (redesign) — quick counts reused from
// data already loaded for other sections, so no extra queries.
$complianceSummary = ['total' => 0, 'approved' => 0, 'outstanding' => 0];
foreach ($complianceTasks as $ct) {
    $complianceSummary['total']++;
    if ($ct['status'] === 'approved' || $ct['status'] === 'skipped') {
        $complianceSummary['approved']++;
    }
}
$complianceSummary['outstanding'] = $complianceSummary['total'] - $complianceSummary['approved'];
$currentStage = null;
foreach ($stages as $s) {
    if ($s['status'] !== 'gate_passed' && $s['status'] !== 'skipped') {
        $currentStage = $s;
        break;
    }
}

// Order detail page rebuild (approved design: "NexaCrest: Standard vs Kanban
// UI" canvas, KanbanDetail.dc.html/Main.dc.html) — the user's own numbered
// 0-17 export process sequence, shown as collapsible step-cards instead of
// a sidebar-nav-switched single-panel-at-a-time page. The lettered
// sub-steps ($stepBadge above) carry no DB-backed state of their own
// (confirmed in the rebuild's own research pass); $stepStatus below
// computes done/current/locked purely from the SAME signals the page
// already reads for each stage, centralized here once instead of
// scattered per-section, and used only to badge/auto-open a card — it
// never gates an action (every existing permission/stage-gate check below
// is completely unchanged).
$stepStatus = static function (?array $stage, bool $pastSignal = false) use ($orderClosed): string {
    if ($orderClosed) {
        return 'done';
    }
    if ($stage === null) {
        return $pastSignal ? 'done' : 'locked';
    }
    if ($stage['status'] === 'gate_passed' || $stage['status'] === 'skipped') {
        return 'done';
    }
    if ($stage['status'] === 'in_progress') {
        return 'current';
    }
    return 'locked';
};
// Steps 1/2/3 used to share stage1's single DB status (which auto-passes
// the instant a QT is generated — see StageGateService's own doc comment),
// so all three opened/closed together and flipped "done" together even
// though sending and client-acceptance hadn't actually happened yet. Each
// now gets its own real signal, independent of the DB stage gate: step 1
// from whether a QT document exists at all, step 2 from that QT's own
// 'sent' status, step 3 from whether work on the next real action (the
// Buyer PO) has actually started — the same thing its own card text already
// tells staff to treat as "client accepted."
$qtDoc = null;
foreach ($documents as $__d) {
    if ($__d['document_type_code'] === 'QT') {
        $qtDoc = $__d;
        break;
    }
}
$hasQtDoc = $qtDoc !== null;
$qtSent = $hasQtDoc && $qtDoc['status'] === 'sent';
$hasBuyerPoDoc = in_array('BUYERPO', array_column($documents, 'document_type_code'), true);
// Once the Buyer PO stage gate has passed, the quotation was evidently sent
// and accepted, even if it went out by email outside the app (QT left
// 'draft') or no BUYERPO document was generated. Without this, steps 2/3
// stayed current/locked on an order already far past them, and the
// "first step that isn't done" below (the card opened and scrolled to on
// every load) was stuck on Step 2.
$quotationAccepted = $hasBuyerPoDoc || $hasBuyerPo;
$step123Status = static function (bool $reached, bool $done) use ($orderClosed): string {
    if ($orderClosed) {
        return 'done';
    }
    if (!$reached) {
        return 'locked';
    }
    return $done ? 'done' : 'current';
};
// One entry per user-facing top-level step (0-19, after the former
// double-"9"/double-"11" collisions were split into distinct numbers; the
// Compliance Checklist runs alongside Steps 7 and 10 — see
// $renderComplianceCard) — 'status' drives the
// card's checkmark/current-highlight/locked styling and open state.
$stepStates = [
    '1'    => $step123Status(true, $hasQtDoc),
    '2'    => $step123Status($hasQtDoc, $qtSent || $quotationAccepted),
    '3'    => $step123Status($qtSent || $quotationAccepted, $quotationAccepted),
    '4'    => $stepStatus($stage2),
    '5'    => $stepStatus($stage3),
    '6'    => $stepStatus($stage4),
    '7'    => $stepStatus($stage5),
    '8'    => $stepStatus($stage5, $supplierSigned), // no own DB stage — unlocked once Stage 5 passes
    '9'    => $stepStatus($stage6), // Freight Payment — auto-skipped (status 'skipped' => 'done') for FOB orders
    '10'   => $stepStatus($stage7),
    '11'   => $stepStatus($stage8),
    // Owner request (2026-10-26, t4): Step 12 can also be skipped with a reason.
    // Owner request (2026-10-26): Step 12 is done once completed in 12c or skipped with a reason.
    '12'   => !empty($order['financials_skipped_at']) || !empty($order['financials_completed_at']) ? 'done' : $stepStatus($stage9),
    // Close Order passes Stage 9's gate, but Step 13 isn't finished until
    // the order is marked fully settled (13h) — owner report 2026-10-26.
    '13'   => $orderClosed ? 'done' : ($stage9 === null || $stage9['status'] === 'locked' ? 'locked' : 'current'),
    '14'   => 'done', // reference/upload card — never gated
    '15'   => 'done',
    '16'   => 'done',
    '17'   => 'done',
    '18'   => 'done',
    '19'   => $orderClosed ? 'done' : 'locked',
];
// Owner report (2026-10-27): confirming the supplier signed (7d) passes
// Stage 5's gate, which used to tick all of Step 7, tick Step 8 with
// nothing entered, and open Group C. Now Step 7 stays open until the
// supplier advance is paid (7e) when the Supplier PO plans one; Step 8
// opens after Step 7 and is done only once production status or the
// estimated shipment has actually been entered; and Group C (Steps 9-11)
// waits until Group B is finished — a step that would be current there, or
// Step 9 auto-skipped on an FOB order, shows waiting instead. Mirrors Node
// helpers/stepFlow.js applyProcurementOrder().
if (!$orderClosed) {
    $supplierAdvancePending = $supplierPo !== null && (float) ($supplierPo['advance_amount_inr'] ?? 0) > 0 && empty($supplierPo['advance_paid_at']);
    // 'Not yet commenced' is the column's default on every new order, not an entry.
    $productionUpdated = !in_array(trim((string) ($order['production_status_text'] ?? '')), ['', 'Not yet commenced'], true)
        || !empty($order['est_shipment_date_text']) || !empty($order['est_shipment_date']);
    if ($stepStates['7'] === 'done' && $supplierAdvancePending) {
        $stepStates['7'] = 'current';
    }
    if ($stepStates['8'] === 'done') {
        $stepStates['8'] = $stepStates['7'] !== 'done' ? 'locked' : ($productionUpdated ? 'done' : 'current');
    }
    if ($stepStates['7'] !== 'done' || $stepStates['8'] !== 'done') {
        foreach (['9', '10', '11'] as $__step) {
            if ($stepStates[$__step] === 'current' || ($__step === '9' && $stage6 !== null && $stage6['status'] === 'skipped')) {
                $stepStates[$__step] = 'locked';
            }
        }
    }
}
// Owner rule (2026-10-25): "when a later step is completed, the previous
// ones must be completed" — so once any later pipeline step is done, every
// earlier one shows done too. (The Compliance Checklist cards keep their
// own honest status — they're never part of this cascade.)
$pipelineSteps = ['1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11', '12', '13'];
$laterDone = false;
foreach (array_reverse($pipelineSteps) as $__step) {
    if ($laterDone) {
        $stepStates[$__step] = 'done';
    } elseif ($stepStates[$__step] === 'done') {
        $laterDone = true;
    }
}
// The single step whose <details> should start open: the first one that
// isn't yet 'done' (the order's real current step), or '19' once the
// order is actually closed — same "first unresolved" logic $currentStage
// above already uses, just applied to the user-facing step numbers.
$currentUserStep = '19';
foreach ($stepStates as $__step => $__status) {
    // PHP casts a purely-numeric array key (e.g. '4') to an int, so
    // $__step here is int(4), not string('4') — cast back to string or
    // every $stepCardOpen('4') call below (string param) fails its strict
    // === against this int and never opens that card.
    $__step = (string) $__step;
    if ($__status !== 'done') {
        $currentUserStep = $__step;
        break;
    }
}
$stepCardOpen = static fn(string $step): string => ($step === $currentUserStep) ? ' open' : '';

// Sub-step progress (owner request, 2026-10-25: "open the lock of one door,
// enter the next room"): each lettered sub-step gets its own done signal,
// from data this page already loads, in the order the cards appear. null =
// no signal of its own (optional/reference) — it just follows its step.
// Within a step a later sub-step done means the earlier ones count as done
// too (the same owner rule as above).
// A "Generate …" sub-step is only done once its document is complete —
// approved, or sent while email sending is on (owner decision 2026-10-25,
// DocumentGenerationService::isDocumentComplete()) — not merely generated.
$docComplete = static function (string $code) use ($documents): bool {
    foreach ($documents as $__doc) {
        if ($__doc['document_type_code'] === $code && $__doc['status'] !== 'superseded') {
            return DocumentGenerationService::isDocumentComplete($__doc);
        }
    }
    return false;
};
$piFormSkipped = !empty($order['pi_form_skipped_at']);
$buyerPoCopyRequired = \App\Repositories\CompanySettingsRepository::get('wet_signature_required_buyer_po') === '1';
$supplierPoCopyRequired = \App\Repositories\CompanySettingsRepository::get('wet_signature_required_supplier_po') === '1';
// Owner decision (2026-10-26): staff can skip the PI-stage form when the
// client won't use it (reason required) — offered on 5a and 5b until the
// form is applied or skipped.
$renderPiFormSkip = static function () use ($order, $piIntake, $piFormSkipped, $canManageOrders): void {
    if ($piFormSkipped) {
        echo '<p class="muted small">PI-stage form skipped on ' . htmlspecialchars((string) $order['pi_form_skipped_at']) . ' — ' . htmlspecialchars((string) $order['pi_form_skip_reason']) . '</p>';
        return;
    }
    if (!$canManageOrders || ($piIntake !== null && $piIntake['status'] === 'applied')) {
        return;
    }
    ?>
    <details class="pi-form-skip" style="margin-top:8px;">
      <summary class="small">Client won't use the PI-stage form? Skip it</summary>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/pi-form/skip" style="display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap;margin-top:6px;">
        <?= \App\Helpers\Csrf::field() ?>
        <label style="flex:1;min-width:240px;">Reason *<input type="text" name="skip_reason" required placeholder="e.g. Repeat buyer — details unchanged from the Quotation"></label>
        <button type="submit" class="btn-sm btn-secondary">Skip PI Form — go to Generate PI</button>
      </form>
    </details>
    <?php
};
// Owner decisions (2026-10-27): bill first, then pay. Whoever asks NexaCrest
// for money — the supplier (7e advance, 10a balance) or a logistics partner
// (CHA, transport, freight forwarder) — sends a bill; staff add it with the
// bill attached, then record the payment against it (date, amount, mode,
// UTR). One table + pay form for both kinds.
$vendorBillPayTo = static function (?array $bank, string $editUrl, bool $canEditVendor): string {
    $editLink = $canEditVendor ? ' <a href="' . htmlspecialchars($editUrl) . '#bank-details" target="_blank" rel="noopener">Open the directory entry</a>' : '';
    if ($bank === null || !$bank['has_bank']) {
        return '<p class="review-banner warn">&#9888; No bank details on file — add them in the directory, or send the Vendor Details Link.' . $editLink . '</p>';
    }
    return '<div class="pay-to"><strong>Pay to:</strong> ' . htmlspecialchars((string) $bank['bank_account_name']) . ' · ' . htmlspecialchars((string) $bank['bank_name'])
        . ($bank['bank_branch'] ? ' (' . htmlspecialchars((string) $bank['bank_branch']) . ')' : '')
        . ' · A/c <code>' . htmlspecialchars((string) $bank['bank_account_number']) . '</code> · IFSC <code>' . htmlspecialchars((string) $bank['bank_ifsc']) . '</code>'
        . ($bank['bank_upi_id'] ? ' · UPI ' . htmlspecialchars((string) $bank['bank_upi_id']) : '')
        . ($bank['bank_verified_at'] ? ' <span class="badge good">&#10003; Verified</span>' : ' <span class="badge warn">&#9888; Not verified — check before paying</span>' . $editLink)
        . '</div>';
};
// Owner decision (2026-10-28, Option B): each bill is a Proforma (an
// advance request — not a cost) or a Tax invoice (the cost); a tax invoice
// can replace an earlier proforma so what was paid on it counts towards the
// invoice; a bill takes as many payments as it needs. $leg is the supplier
// step a payment recorded here counts towards (7e advance, 10a balance);
// $carriedIds are 7e bills shown in 10a until fully paid.
// Owner decision (2 Nov 2026): $canRemove = may remove an unpaid bill (Logistics may add/remove logistics bills; paying needs $canPay).
$renderVendorBills = static function (array $bills, bool $showPartner, bool $canPay, ?string $payBlocked, callable $payToFor, ?string $leg = null, array $carriedIds = [], ?bool $canRemove = null) use ($order): void {
    $canRemove ??= $canPay;
    if ($bills === []) {
        echo '<p class="muted small">No bills added yet.</p>';
        if ($canPay && $payBlocked !== null) {
            echo '<p class="review-banner warn">&#9888; ' . htmlspecialchars($payBlocked) . ' Bills can still be added now.</p>';
        }
        return;
    }
    // Owner report (3 Nov 2026): the Total row counts every payment towards these bills, incl. an advance paid on a replaced proforma.
    ['cost' => $cost, 'paid' => $paid, 'due' => $due] = \App\Repositories\OrderVendorBillRepository::totalsFor($bills);
    $money = static fn ($v): string => number_format((float) $v, 2);
    ?>
    <table class="list vendor-bills">
      <tr><?php if ($showPartner): ?><th>Partner</th><?php endif; ?><th>For</th><?php if ($showPartner): ?><th>Payment</th><?php endif; ?><th>Type</th><th>Bill / invoice</th><th style="text-align:right">Taxable &#8377;</th><th style="text-align:right">GST &#8377;</th><th style="text-align:right">Bill total &#8377;</th><th>Paid</th></tr>
      <?php foreach ($bills as $b): ?>
        <?php $forLabel = $b['vendor_kind'] === 'supplier' ? (\App\Repositories\OrderVendorBillRepository::SUPPLIER_LEGS[$b['bill_for']] ?? $b['bill_for']) : (\App\Repositories\OrderVendorBillRepository::LOGISTICS_SERVICES[$b['bill_for']] ?? $b['bill_for']); ?>
        <?php $__isProforma = $b['doc_kind'] === 'proforma'; ?>
      <tr id="vendor-bill-<?= (int) $b['id'] ?>">
        <?php if ($showPartner): ?><td><?= htmlspecialchars((string) ($b['partner_name'] ?? '—')) ?></td><?php endif; ?>
        <td><?= htmlspecialchars($forLabel) ?></td>
        <?php
        // Owner decision (2026-10-27): a logistics Advance bill is never held back; only the Final bill waits.
        $__isAdvanceBill = $b['vendor_kind'] === 'logistics' && ($b['payment_kind'] ?? 'final') === 'advance';
        $__rowBlocked = $__isAdvanceBill ? null : $payBlocked;
        ?>
        <?php if ($showPartner): ?><td><span class="badge <?= $__isAdvanceBill ? 'badge-advance' : 'badge-final' ?>"><?= $__isAdvanceBill ? 'Advance' : 'Final' ?></span></td><?php endif; ?>
        <td><span class="badge <?= $__isProforma ? 'badge-proforma' : 'badge-invoice' ?>"><?= $__isProforma ? 'Proforma' : 'Tax invoice' ?></span></td>
        <td><?= htmlspecialchars((string) $b['bill_no']) ?> · <?= htmlspecialchars(\App\Helpers\Dates::short((string) $b['bill_date'])) ?><?php if (!empty($b['bill_file_id'])): ?> · <?php if (\App\Services\MoneyVisibility::canSeeFile((int) $b['bill_file_id'])): // QA R7-N06: no link that would answer 403 ?><a href="/file-store/<?= (int) $b['bill_file_id'] ?>/download">bill</a><?php else: ?>bill<?php endif; ?><?php endif; ?>
          <?php if ($__isProforma && $b['requested_amount_inr'] !== null): ?><br><small class="muted">Asks for &#8377;<?= \App\Helpers\MoneyFormat::indian((float) ($b['requested_amount_inr']), 2) ?> now</small><?php endif; ?>
          <?php if ($b['replaces_bill_no'] !== null): ?><br><small class="muted">Replaces proforma <?= htmlspecialchars($b['replaces_bill_no']) ?></small><?php endif; ?>
          <?php if ($b['replaced_by'] !== null): ?><br><small class="muted">Replaced by tax invoice <?= htmlspecialchars($b['replaced_by']) ?></small><?php endif; ?>
          <?php if (!empty($b['gst_reverse_charge'])): ?><br><small class="muted">Reverse charge — we pay the 5% GST</small><?php endif; ?>
          <?php if (in_array((int) $b['id'], $carriedIds, true)): ?><br><small class="muted">Added in Step 7e — shown here until fully paid</small><?php endif; ?>
          <?php if (!empty($b['note'])): ?><br><small class="muted"><?= htmlspecialchars((string) $b['note']) ?></small><?php endif; ?></td>
        <td style="text-align:right"><?= \App\Helpers\MoneyFormat::indian((float) ($b['taxable_inr']), 2) ?></td>
        <td style="text-align:right"><?= \App\Helpers\MoneyFormat::indian((float) ($b['gst_inr']), 2) ?></td>
        <td style="text-align:right"><?= \App\Helpers\MoneyFormat::indian((float) ($b['total_inr']), 2) ?><?php if ($__isProforma): ?><br><small class="muted">not a cost<?= $b['replaced_by'] === null && $b['own_paid'] > 0 ? ' — what is paid counts until its tax invoice arrives' : '' ?></small><?php endif; ?></td>
        <td class="vendor-bill-payments">
          <?php foreach ($b['carried_payments'] as $__p): ?>
            <div><span class="vendor-bill-paid">&#10003; &#8377;<?= \App\Helpers\MoneyFormat::indian((float) ($__p['amount_inr']), 2) ?> on <?= htmlspecialchars(\App\Helpers\Dates::short((string) $__p['paid_at'])) ?></span><br><small class="muted">advance, on proforma <?= htmlspecialchars((string) $b['replaces_bill_no']) ?></small></div>
          <?php endforeach; ?>
          <?php foreach ($b['payments'] as $__p): ?>
            <div><span class="vendor-bill-paid">&#10003; &#8377;<?= \App\Helpers\MoneyFormat::indian((float) ($__p['amount_inr']), 2) ?> on <?= htmlspecialchars(\App\Helpers\Dates::short((string) $__p['paid_at'])) ?></span><br><small class="muted"><?= htmlspecialchars((string) $__p['payment_mode']) ?> · <?= htmlspecialchars((string) $__p['payment_ref']) ?></small></div>
          <?php endforeach; ?>
          <?php if ($b['settled']): ?>
            <?php if ($b['replaced_by'] !== null): ?><small class="muted">Nothing due — replaced</small><?php elseif ($b['payments'] === [] && $b['carried_payments'] === []): ?><small class="muted">Nothing due</small><?php endif; ?>
          <?php else: ?>
            <span class="vendor-bill-due"><?= $b['payments'] === [] && $b['carried_payments'] === [] ? 'Unpaid' : 'Due &#8377;' . \App\Helpers\MoneyFormat::indian((float) ($b['remaining']), 2) ?></span>
            <?php if ($canPay && $__rowBlocked === null): ?>
            <details class="vendor-bill-pay">
              <summary class="btn-sm"><?= $b['payments'] === [] ? 'Mark Paid' : '&#8377; Record another payment' ?></summary>
              <?= $payToFor($b) ?>
              <form method="post" action="/orders/<?= (int) $order['id'] ?>/vendor-bills/<?= (int) $b['id'] ?>/pay" class="field-grid">
                <?= \App\Helpers\Csrf::field() ?>
                <?php if ($leg !== null): ?><input type="hidden" name="leg" value="<?= htmlspecialchars($leg) ?>"><?php endif; ?>
                <?php $__tpn = \App\Repositories\OrderVendorBillRepository::toPayNow($b); // Owner request (3 Nov 2026): read-only, system-calculated ?>
                <p class="full to-pay-now"><strong>To pay now: &#8377;<?= \App\Helpers\MoneyFormat::indian($__tpn['amount'], 2) ?></strong> <small class="muted">(<?= htmlspecialchars($__tpn['working']) ?>)</small></p>
                <label>Amount paid (&#8377;) *<input type="number" step="0.01" min="0.01" max="<?= htmlspecialchars(number_format($b['remaining'], 2, '.', '')) ?>" name="paid_amount_inr" value="<?= htmlspecialchars(number_format($b['remaining'], 2, '.', '')) ?>" required placeholder="e.g. 25000.00"></label>
                <label>Paid on *<input type="date" name="paid_at" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required></label>
                <label>Mode *
                  <select name="payment_mode" required>
                    <option value="">Choose…</option><?php foreach (\App\Repositories\OrderVendorBillRepository::PAYMENT_MODES as $__mode): ?><option><?= htmlspecialchars($__mode) ?></option><?php endforeach; ?>
                  </select>
                </label>
                <label>UTR / reference *<input type="text" name="payment_ref" required minlength="4" maxlength="100" pattern="[A-Za-z0-9][A-Za-z0-9 .\/_#:\(\)\-]*" placeholder="e.g. SBIN1234567890"></label>
                <div><button type="submit" class="btn-sm">Save Payment</button></div>
              </form>
            </details>
            <?php elseif (!$canPay && $canRemove): ?>
            <br><small class="muted">Accounts records the payment.</small>
            <?php endif; ?>
            <?php if ($canRemove && $b['payments'] === []): ?>
            <form method="post" action="/orders/<?= (int) $order['id'] ?>/vendor-bills/<?= (int) $b['id'] ?>/delete" data-confirm="Remove the unpaid bill <?= htmlspecialchars((string) $b['bill_no'], ENT_QUOTES) ?>?" style="display:inline">
              <?= \App\Helpers\Csrf::field() ?>
              <button type="submit" class="btn-link small">Remove</button>
            </form>
            <?php endif; ?>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      <tr><td colspan="<?= $showPartner ? 7 : 5 ?>"><strong>Total cost</strong> <small class="muted">(tax invoices; a proforma only for what is paid on it, until its tax invoice arrives)</small></td><td style="text-align:right"><strong><?= $money($cost) ?></strong></td><td><span class="vendor-bill-paid">Paid &#8377;<?= \App\Helpers\MoneyFormat::indian((float) ($paid), 2) ?></span><br><?= $due > 0.004 ? '<span class="vendor-bill-due">Due &#8377;' . \App\Helpers\MoneyFormat::indian((float) ($due), 2) . '</span>' : '<span class="vendor-bill-paid">Nothing due</span>' ?></td></tr>
    </table>
    <?php if ($canPay && $payBlocked !== null): ?>
      <p class="review-banner warn">&#9888; <?= htmlspecialchars($payBlocked) ?> Bills can still be added now.</p>
    <?php endif; ?>
    <?php
};
// The bill fields both kinds share (type, number, date, taxable, GST, the
// bill itself). Owner decision (2026-10-28, Option B): a Proforma may say
// how much it asks for now; a Tax invoice may replace an earlier proforma.
// Owner request (2 Nov 2026): "I am not sure what to put as taxable value — can you prefill
// taxable value / amount asked now". $prefill carries what the app already knows (the Supplier
// PO's taxable value and GST rate, the advance still to ask for) and the hint naming its source;
// staff change it when the bill shows a different amount. Without a known figure, $prefill['hint']
// alone says what to type.
$vendorBillFields = static function (string $defaultKind = 'invoice', array $replaceable = [], ?string $askedHint = null, array $prefill = []) use ($gstRates): void {
    $__pfTaxable = isset($prefill['taxable']) && (float) $prefill['taxable'] > 0 ? round((float) $prefill['taxable'], 2) : null;
    $__pfRate = isset($prefill['gst_rate']) && is_numeric($prefill['gst_rate']) ? (float) $prefill['gst_rate'] : null;
    $__pfRateKnown = false;
    foreach ($gstRates as $__o) {
        if ($__pfRate !== null && abs((float) $__o['option_value'] - $__pfRate) < 0.001) {
            $__pfRateKnown = true;
        }
    }
    $__pfAsked = isset($prefill['asked']) && (float) $prefill['asked'] > 0 ? round((float) $prefill['asked'], 2) : null;
    // UI-013 (13 Nov 2026): no default rate — the GST rate starts at "Choose…" unless the PO gives it.
    $__pfRateUsed = $__pfRateKnown ? $__pfRate : 0.0;
    $__pfGst = $__pfTaxable !== null ? round($__pfTaxable * (float) $__pfRateUsed / 100, 2) : 0.0;
    ?>
    <fieldset class="full radio-row">
      <legend>Bill type *</legend>
      <label><input type="radio" name="doc_kind" value="proforma" required<?= $defaultKind === 'proforma' ? ' checked' : '' ?>> <span><b>Proforma / advance request</b><br><small class="muted">Asks for money now. Not counted as a cost.</small></span></label>
      <label><input type="radio" name="doc_kind" value="invoice" required<?= $defaultKind === 'invoice' ? ' checked' : '' ?>> <span><b>Tax invoice / final bill</b><br><small class="muted">The real bill. Counted as the order's cost.</small></span></label>
    </fieldset>
    <label>Bill / invoice no. *<input type="text" name="bill_no" required maxlength="100" placeholder="e.g. INV-120"></label>
    <label>Bill date *<input type="date" name="bill_date" required max="<?= date('Y-m-d') ?>"></label>
    <label>Taxable value (&#8377;) * <small class="muted">(as printed on the bill)</small><input type="number" step="0.01" min="0.01" name="taxable_inr" required data-gst-base placeholder="e.g. 10000.00"<?= $__pfTaxable !== null ? ' value="' . number_format($__pfTaxable, 2, '.', '') . '"' : '' ?>><?php if (!empty($prefill['hint'])): ?><small class="muted bill-prefill-hint"><?= htmlspecialchars((string) $prefill['hint']) ?></small><?php endif; ?></label>
    <label>GST rate (%) *
      <select name="gst_rate_pct" required data-gst-rate data-zero-if="gst_charge=reverse" data-zero-if-message="Under reverse charge the transporter charges no GST — pick 0%. We pay the 5% to the government ourselves.">
        <option value="">Choose…</option>
        <?php foreach ($gstRates as $o): ?>
          <option value="<?= htmlspecialchars((string) $o['option_value']) ?>" <?= $__pfRateKnown && abs((float) $o['option_value'] - $__pfRate) < 0.001 ? 'selected' : '' ?>><?= htmlspecialchars((string) $o['option_value']) ?>%</option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>GST (&#8377;) <small class="muted">(auto: Taxable &times; GST rate)</small><input type="text" readonly tabindex="-1" data-gst-amount value="<?= number_format($__pfGst, 2, '.', '') ?>"></label>
    <label>Bill total (&#8377;) <small class="muted">(auto: Taxable + GST)</small><input type="text" readonly tabindex="-1" data-gst-total value="<?= number_format(($__pfTaxable ?? 0.0) + $__pfGst, 2, '.', '') ?>"></label>
    <label data-show-when="doc_kind=proforma">Amount asked now (&#8377;) <small class="muted">(leave blank when the proforma asks for the whole bill<?= $askedHint !== null ? ' — ' . htmlspecialchars($askedHint) : '' ?>)</small><input type="number" step="0.01" min="0.01" name="requested_amount_inr" data-not-more-than="[data-gst-total]" data-not-more-than-message="The amount asked now cannot be more than the bill total." placeholder="e.g. 25000.00"<?= $__pfAsked !== null ? ' value="' . number_format($__pfAsked, 2, '.', '') . '"' : '' ?>><?php if ($__pfAsked !== null && !empty($prefill['asked_hint'])): ?><small class="muted bill-prefill-hint"><?= htmlspecialchars((string) $prefill['asked_hint']) ?></small><?php endif; ?></label>
    <?php if ($replaceable !== []): ?>
    <label class="full" data-show-when="doc_kind=invoice">Advance already paid on a proforma from this vendor
      <select name="replaces_bill_id">
        <option value="">None — this invoice replaces no proforma</option>
        <?php foreach ($replaceable as $__pf): ?>
          <option value="<?= (int) $__pf['id'] ?>"<?= count($replaceable) === 1 ? ' selected' : '' ?>><?= htmlspecialchars(($__pf['partner_name'] ?? null) !== null ? $__pf['partner_name'] . ' — ' : '') ?><?= htmlspecialchars((string) $__pf['bill_no']) ?> — &#8377;<?= \App\Helpers\MoneyFormat::indian($__pf['own_paid'], 2) ?> paid</option>
        <?php endforeach; ?>
      </select>
      <small class="muted">What was paid on the proforma counts towards this invoice; the proforma stops counting as a cost.</small>
    </label>
    <?php endif; ?>
    <label>Attach bill *<input type="file" name="bill_file" required accept=".pdf,.jpg,.jpeg,.png"></label>
    <label>Note<input type="text" name="note" maxlength="500" placeholder="optional"></label>
    <?php
};
// Owner request (2026-10-26): the supplier's advance (Step 7e) and balance
// (Step 10a — due before packing) are their own sub-steps; owner decisions
// (2026-10-27): each is now the supplier's bill, then the payment against it.
$renderSupplierPayment = static function (string $leg) use ($supplierPo, $supplierBank, $canManageSuppliers, $order, $canManageSupplierPayments, $vendorBills, $renderVendorBills, $vendorBillFields, $vendorBillPayTo, $sees): void {
    if (!$supplierPo) {
        echo '<p class="muted">Save the Supplier PO terms first (Step 7a).</p>';
        return;
    }
    // Owner decision D-214, phase 2: without the buying side, only whether this supplier payment is done.
    if (!$sees['purchase']) {
        $paidOn = $supplierPo[$leg . '_paid_at'] ?? null;
        echo '<p class="muted small">' . ($leg === 'advance' ? 'Supplier advance' : 'Supplier balance') . ': '
            . ($paidOn ? 'paid on ' . htmlspecialchars(\App\Helpers\Dates::human((string) $paidOn)) : 'not paid yet') . '. Amounts and bills are with Procurement and Accounts.</p>';
        return;
    }
    $planned = $supplierPo[$leg . '_amount_inr'] ?? null;
    $paidAt = $supplierPo[$leg . '_paid_at'] ?? null;
    $label = $leg === 'advance' ? 'Advance' : 'Balance';
    $poBills = array_values(array_filter($vendorBills, static fn (array $b): bool => $b['vendor_kind'] === 'supplier' && (int) $b['supplier_po_id'] === (int) $supplierPo['id']));
    $legBills = array_values(array_filter($poBills, static fn (array $b): bool => $b['bill_for'] === $leg));
    // Owner decision (2026-10-28, Option B): a 7e tax invoice not yet fully
    // paid is shown in 10a as well, so its balance is paid from there.
    $carried = $leg === 'balance' ? array_values(array_filter($poBills, static fn (array $b): bool => $b['bill_for'] === 'advance' && $b['doc_kind'] === 'invoice' && !$b['settled'])) : [];
    $legBills = array_merge($carried, $legBills);
    $replaceable = array_values(array_filter($poBills, static fn (array $b): bool => $b['doc_kind'] === 'proforma' && $b['replaced_by'] === null));
    $inr = static fn ($v): string => is_numeric($v) ? '&#8377;' . \App\Helpers\MoneyFormat::indian((float) $v, 2) : '—';
    echo '<div class="plan-bar"><div>Supplier PO<b>' . htmlspecialchars((string) $supplierPo['supplier_po_reference']) . '</b></div>'
        . '<div>PO total<b>' . $inr($supplierPo['total_payable_inr'] ?? null) . '</b></div>'
        . '<div>' . $label . ' planned<b>' . $inr($planned) . '</b></div>'
        . ($paidAt ? '<div>' . $label . ' paid<b class="vendor-bill-paid">' . $inr($supplierPo[$leg . '_paid_amount_inr'] ?? $planned) . ' on ' . htmlspecialchars(\App\Helpers\Dates::human((string) $paidAt)) . '</b></div>' : '')
        . '</div>';
    // Owner request (2 Nov 2026): the illustrated bill + payment guide.
    echo '<p class="small pay-guide-link"><a href="/help/supplier-logistics-payments#guide-' . ($leg === 'advance' ? 'a' : 'b') . '" target="_blank" rel="noopener">How to fill this — step-by-step guide with screenshots</a></p>';
    if ($paidAt && $legBills === []) {
        // Recorded before bills were kept — the payment stands as it is.
        echo '<p class="muted small">Paid before supplier bills were recorded here.</p>';
        return;
    }
    $editUrl = '/suppliers/' . (int) ($supplierPo['supplier_id'] ?? 0) . '/edit';
    $canEditSupplier = $canManageSuppliers && !empty($supplierPo['supplier_id']);
    $payBlocked = null;
    // Owner report (2026-10-27): the balance waits for the advance whenever the terms plan one.
    if ($leg === 'balance' && (float) ($supplierPo['advance_amount_inr'] ?? 0) > 0 && empty($supplierPo['advance_paid_at'])) {
        $payBlocked = 'Pay the supplier advance first (Step 7e) — the Supplier PO terms plan an advance of ₹' . \App\Helpers\MoneyFormat::indian((float) $supplierPo['advance_amount_inr'], 2) . '.';
    }
    // Owner decision (2026-10-27): 0% advance — nothing to pay in 7e; the whole amount is the balance (10a).
    $noAdvance = $leg === 'advance' && !$paidAt && (float) ($planned ?? 0) <= 0;
    if ($noAdvance && $legBills === []) {
        echo '<p class="review-banner ok">&#10003; <span><strong>No advance on this order</strong> — the Supplier PO terms plan no advance, so there is nothing to pay here. The full amount is paid as the supplier balance in <a href="#step-10a-supplier-balance-paid">Step 10a</a>.</span></p>';
    } else {
        // Owner request (3 Nov 2026): the step's own read-only "To pay now", from the Supplier PO and what is already paid.
        $__legTpn = !$paidAt ? \App\Repositories\OrderVendorBillRepository::supplierLegToPayNow($vendorBills, $supplierPo, $leg) : null;
        if ($__legTpn !== null) {
            echo '<p class="to-pay-now"><strong>' . $label . ' to pay now: &#8377;' . \App\Helpers\MoneyFormat::indian($__legTpn['amount'], 2) . '</strong> <small class="muted">(' . htmlspecialchars($__legTpn['working']) . ')</small></p>';
        }
        $renderVendorBills($legBills, false, $canManageSupplierPayments, $payBlocked, static fn (array $b): string => $vendorBillPayTo($supplierBank, $editUrl, $canEditSupplier), $leg, array_map(static fn (array $b): int => (int) $b['id'], $carried));
    }
    if (!$canManageSupplierPayments) {
        echo '<p class="muted small">Bills and payments are recorded by Accounts (needs the "Manage supplier payments" permission).</p>';
        return;
    }
    ?>
    <details class="vendor-bill-add"<?= $legBills === [] && !$noAdvance ? ' open' : '' ?>>
      <summary class="small"><strong>+ Add the supplier's <?= strtolower($label) ?> bill<?= $noAdvance ? ' anyway' : '' ?></strong> <span class="muted">(<?= $leg === 'advance' ? 'proforma or tax invoice' : 'tax invoice' ?>)</span></summary>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/vendor-bills/supplier" enctype="multipart/form-data" class="field-grid">
        <?= \App\Helpers\Csrf::field() ?>
        <input type="hidden" name="bill_for" value="<?= htmlspecialchars($leg) ?>">
        <?php
        // Owner request (2 Nov 2026): pre-fill from the Supplier PO — its value before GST, its GST
        // rate and, on the advance, what is still to ask for (planned advance less what was already
        // paid on this PO's advance proformas).
        $__spoRef = (string) $supplierPo['supplier_po_reference'];
        $__advancePaidOnProformas = 0.0;
        foreach ($poBills as $__b) {
            if ($__b['bill_for'] === 'advance' && $__b['doc_kind'] === 'proforma') {
                $__advancePaidOnProformas += (float) ($__b['own_paid'] ?? 0);
            }
        }
        $__askLeft = $leg === 'advance' ? (float) ($planned ?? 0) - $__advancePaidOnProformas : 0.0;
        $__prefill = [
            'taxable' => $supplierPo['basic_value_inr'] ?? null,
            'gst_rate' => $supplierPo['gst_rate_pct'] ?? null,
            'hint' => is_numeric($supplierPo['basic_value_inr'] ?? null) && (float) $supplierPo['basic_value_inr'] > 0
                ? 'Pre-filled from Supplier PO ' . $__spoRef . ' — change it if the bill shows a different amount.'
                : 'The amount before GST printed on the supplier\'s bill.',
            'asked' => $__askLeft > 0.004 ? $__askLeft : null,
            'asked_hint' => 'Pre-filled with the advance still to ask for under Supplier PO ' . $__spoRef . ' — change it if the proforma asks for a different amount.',
        ];
        $vendorBillFields($leg === 'advance' ? 'proforma' : 'invoice', $replaceable, $leg === 'advance' && (float) ($planned ?? 0) > 0 ? 'the planned advance is ₹' . \App\Helpers\MoneyFormat::indian((float) $planned, 2) : null, $__prefill);
        ?>
        <div><button type="submit" class="btn-sm">Add Bill</button></div>
      </form>
    </details>
    <?php
};
// Owner request (2026-10-26): before generating a document that already
// exists, say so — so a new revision is a deliberate choice, not a mistake.
$latestDocByCode = [];
foreach ($documents as $__doc) {
    if ($__doc['status'] !== 'superseded' && !isset($latestDocByCode[$__doc['document_type_code']])) {
        $latestDocByCode[$__doc['document_type_code']] = $__doc;
    }
}
$__docAlreadyNote = static function (string $code) use ($latestDocByCode): string {
    $doc = $latestDocByCode[$code] ?? null;
    if ($doc === null) {
        return '';
    }
    return '<span class="doc-already-note">&#9888; Already generated: ' . htmlspecialchars((string) ($doc['document_reference'] ?? $code))
        . ' Rev.' . (int) $doc['revision_number'] . ' (' . htmlspecialchars($doc['status']) . ') — have a look in '
        . '<a href="#document-review-approval">Document Review &amp; Approval</a> before generating a new one.</span>';
};
// Owner request (2026-10-26): anything still waiting on someone in the
// document section is flagged on it, so nobody moves on and misses it.
$mailSendingOn = \App\Services\EmailDispatchService::mailSendingEnabled();
$docPendingActions = [];
foreach ($latestDocByCode as $__code => $__doc) {
    if (in_array((string) $__code, \App\Services\ReviewWorkflowService::NO_REVIEW_TYPES, true)) {
        continue; // D-449 (QA R11-N14): the CAFIN is internal and needs no review
    }
    $__label = htmlspecialchars($__code . ' ' . ($__doc['document_reference'] ?? ''));
    if ($__doc['status'] === 'draft') {
        $docPendingActions[] = $__label . ' — generated, no reviewer assigned yet';
    } elseif ($__doc['status'] === 'in_review') {
        $docPendingActions[] = $__label . ' — waiting for approval';
    } elseif ($__doc['status'] === 'approved' && $mailSendingOn && empty($__doc['document_type_never_shown_to_buyer'])) {
        $docPendingActions[] = $__label . ' — approved, not yet sent to the buyer';
    }
}
$subStepDone = [
    '4' => [
        '4a' => $docComplete('BUYERPO'),
        // Owner request (2026-10-26): the Buyer PO Action Link is optional —
        // done once sent, and never locks 4c (staff can always attach).
        '4b' => !empty($order['buyer_action_token_hash']) ? true : null,
        // When the wet-signature setting makes the copy optional, it never locks 4d.
        '4c' => $buyerPoCopyRequired ? !empty($buyerPoDocuments) : null,
        '4d' => $hasBuyerPo,
    ],
    '5' => [
        // Skipping the PI-stage form (client won't use it) completes both.
        '5a' => $piIntake !== null || $piFormSkipped,
        '5b' => ($piIntake !== null && $piIntake['status'] === 'applied') || $piFormSkipped,
        '5c' => $docComplete('PI'),
        '5d' => $isLcPayment
            ? ($orderLcDetails !== null && $orderLcDetails['lc_amount'] !== null)
            : ($payment !== null && $payment['advance_remittance_received_at'] !== null),
        '5e' => $isLcPayment ? $lcConfirmed : $advanceCleared,
    ],
    '6' => [
        '6a' => $docComplete('OC'),
        // Owner order (2026-10-26): send the Buyer Action Link first, then the
        // acknowledgement — done whether the buyer confirms (link/portal) or
        // staff record it.
        // Owner report (2026-10-27): the link is the one already made in 4b,
        // so it only counts for 6b once the OC itself is issued — otherwise
        // 6b (and, through it, 6a) went green right after the OC draft.
        // Owner request (3 Nov 2026): done only once the OC confirmation link was generated with the 6b button.
        '6b' => $docComplete('OC') && !empty($order['oc_link_generated_at']),
        '6c' => $buyerAcknowledged,
    ],
    '7' => [
        '7a' => $supplierPo !== null,
        '7b' => $docComplete('SUPPO'),
        // Owner request (2026-10-26, t4): done when the ack is on file, or staff recorded the supplier did not acknowledge.
        '7c' => $supplierPoCopyRequired ? (!empty($supplierPoDocuments) || !empty($supplierPo['ack_skipped_at'])) : null,
        '7d' => $supplierSigned,
        // Owner decision (2026-10-27): with no advance planned (0%), there is nothing to pay — 7e is done.
        '7e' => $supplierPo !== null && (!empty($supplierPo['advance_paid_at']) || (float) ($supplierPo['advance_amount_inr'] ?? 0) <= 0),
    ],
    '9' => [
        '9a' => $freight !== null,
        '9b' => $docComplete('FDN'),
        '9c' => $payment !== null && $payment['freight_remittance_received_at'] !== null,
        '9d' => $freightCleared,
    ],
    '10' => [
        '10a' => $supplierPo !== null && !empty($supplierPo['balance_paid_at']),
        '10b' => $packing !== null,
        '10c' => $docComplete('PL'),
        '10d' => $shipping !== null,
        '10e' => $docComplete('BLI'),
        '10f' => $blIssued,
    ],
    '11' => [
        '11a' => $docComplete('CI'),
        '11b' => $shipping !== null && !empty($shipping['scanned_bl_sent_to_buyer_at']),
        '11c' => $payment !== null && $payment['balance_remittance_received_at'] !== null,
        '11d' => $balanceCleared,
    ],
    '13' => [
        '13a' => $docComplete('COOPREP'),
        '13b' => $shipping !== null && !empty($shipping['bl_originals_received_at']),
        '13c' => $blEndorsement !== null,
        '13d' => $docComplete('BLE'),
        '13e' => $shipping !== null && !empty($shipping['bl_endorsed_at']),
        '13f' => $orderClosed || $order['status'] === 'shipped_docs_sent',
        // Owner decision (2026-10-27): government benefits at 13g — every
        // eligible scheme received or skipped — then 13h Mark Fully Settled.
        '13g' => $orderClosed || ($order['status'] === 'shipped_docs_sent' && $benefitSettlement['done']),
        '13h' => $orderClosed,
    ],
];
// Supplier payments (owner request 2026-10-26: their own sub-steps) are
// money that has or hasn't actually gone out — they always show their own
// real status, never take part in the "later done means earlier done"
// rule, and a finished step never paints them done.
$honestSubSteps = ['7e' => true, '10a' => true];
$currentSubStep = [];
foreach ($subStepDone as $__step => $__subs) {
    $__laterDone = false;
    foreach (array_reverse(array_keys($__subs)) as $__sub) {
        if (isset($honestSubSteps[$__sub])) {
            continue;
        }
        if ($__laterDone && $__subs[$__sub] !== null) {
            $__subs[$__sub] = true;
        } elseif ($__subs[$__sub] === true) {
            $__laterDone = true;
        }
    }
    $subStepDone[$__step] = $__subs;
    $currentSubStep[(string) $__step] = array_search(false, $__subs, true) ?: null;
}
// done/current/locked for one sub-step card: a done or locked step
// overrides every sub-step; inside the current step, done sub-steps show
// done, the first unfinished one is current, and the rest wait their turn.
$__balanceEarly = !empty($balanceOpenEarly);
// Owner 2 Nov 2026 (point 14): the COO Prep Sheet (13a) opens with Stage 8, before the balance.
$__cooPrepEarly = $stage8 !== null && $stage8['status'] !== 'locked';
// Owner decision D-226: Export Compliance answers the benefit eligibility (13g) as soon as the BL is issued.
$__benefitEligibilityEarly = !empty($canFileBenefitClaims) && empty($canManageOrderFinancials) && !empty($shipping['bl_number'])
    && array_filter($exportBenefitEligibility ?? [], static fn(array $sch): bool => $sch['status'] === 'pending') !== [];
$subStepStatus = static function (string $step, string $sub) use ($stepStates, $subStepDone, $currentSubStep, $honestSubSteps, $__balanceEarly, $__cooPrepEarly, $__benefitEligibilityEarly): string {
    $parent = $stepStates[$step];
    $done = $subStepDone[$step][$sub] ?? null;
    if ($__benefitEligibilityEarly && $step === '13' && $sub === '13g' && $parent !== 'done') {
        return 'current';
    }
    if ($__cooPrepEarly && $step === '13' && $sub === '13a' && $parent !== 'done') {
        return $done ? 'done' : 'current';
    }
    // Gap list G-1 (owner, 1 Nov 2026): a "before shipment" balance is recorded (11c) and cleared (11d) before Step 11 is reached.
    if ($__balanceEarly && $step === '11' && ($sub === '11c' || $sub === '11d') && $parent !== 'done') {
        if ($done) {
            return 'done';
        }
        return $sub === '11c' || !empty($subStepDone['11']['11c']) ? 'current' : 'locked';
    }
    if (isset($honestSubSteps[$sub]) && $parent === 'done' && $done !== null) {
        return $done ? 'done' : 'current';
    }
    if ($parent !== 'current' || $done === null) {
        return $parent;
    }
    if ($done) {
        return 'done';
    }
    return $sub === $currentSubStep[$step] ? 'current' : 'locked';
};
// Inside the current step only its first unfinished sub-step starts open
// (the page scrolls to it), instead of every sub-card at once — so after
// any action the page lands on the card that's next. A step with no
// unfinished sub-step left keeps the old behaviour (all its cards open).
//
// Owner rule (2026-10-26): a sub-step can't be opened or used until the one
// before it is complete — e.g. the Buyer PO copy can't be attached until the
// generated Buyer PO is approved. A waiting sub-step (or every sub-step of a
// step not reached yet) renders data-locked: greyed, can't be expanded.
// Optional sub-steps (no done signal of their own) never lock.
$subCardOpen = static function (string $step, string $sub) use ($currentUserStep, $currentSubStep, $stepCardOpen, $subStepStatus, $stepStates, $subStepDone): string {
    if (($subStepDone[$step][$sub] ?? null) !== null || $stepStates[$step] === 'locked') {
        if ($subStepStatus($step, $sub) === 'locked') {
            $waitingOn = $stepStates[$step] === 'locked' ? 'the previous step' : ('Step ' . $currentSubStep[$step]);
            return ' data-locked="Complete ' . htmlspecialchars($waitingOn) . ' first"';
        }
    }
    if ($step !== $currentUserStep) {
        return '';
    }
    if (($currentSubStep[$step] ?? null) === null) {
        return $stepCardOpen($step);
    }
    return $sub === $currentSubStep[$step] ? ' open' : '';
};
$stepStatusIcon = static function (string $status): string {
    return match ($status) {
        'done' => '<span class="step-card-icon done" aria-hidden="true">&#10003;</span>',
        'current' => '<span class="step-card-icon current" aria-hidden="true">&#9679;</span>',
        default => '<span class="step-card-icon locked" aria-hidden="true">&#9675;</span>',
    };
};
// Owner request (2026-10-26): the 19 steps are grouped into five major
// sections, collapsed by default — only the section holding the order's
// current step opens on load. Steps 14-18 (after-sales records) are open
// to use at any time, so their section has no progress of its own.
$phases = [
    'booking'    => ['A', 'Order Booking', 'Quotation → Buyer PO → PI & advance → Order Confirmation', ['1', '2', '3', '4', '5', '6']],
    'production' => ['B', 'Procurement & Production', 'Supplier PO → production & estimated shipment', ['7', '8']],
    'shipment'   => ['C', 'Shipment & Balance', 'Freight → packing & BL → commercial invoice & balance', ['9', '10', '11']],
    'closure'    => ['D', 'Closure & Settlement', 'Financials & benefits → documents despatched → fully settled', ['12', '13', '19']],
    'aftersales' => ['E', 'After-Sales & Records', 'Additional documents · feedback · complaints · disputes · amendments', []],
];
$phaseState = static function (string $key) use ($phases, $stepStates, $currentUserStep): string {
    $steps = $phases[$key][3];
    if ($steps === []) {
        return 'any';
    }
    if (in_array($currentUserStep, $steps, true) && $stepStates[$currentUserStep] !== 'done') {
        return 'current';
    }
    $done = count(array_filter($steps, static fn (string $st): bool => $stepStates[$st] === 'done'));
    return $done === count($steps) ? 'done' : 'locked';
};
$phaseOpen = static fn (string $key): string => in_array($currentUserStep, $phases[$key][3], true) ? ' open' : '';
$phaseSummary = static function (string $key, string $badges = '') use ($phases, $stepStates, $phaseState, $stepStatusIcon): string {
    [$letter, $title, $sub, $steps] = $phases[$key];
    $state = $phaseState($key);
    $icon = $state === 'any' ? '<span class="step-card-icon any" aria-hidden="true">&#8634;</span>' : $stepStatusIcon($state);
    if ($steps === []) {
        $progress = '<span class="phase-progress">available any time</span>';
    } else {
        $done = count(array_filter($steps, static fn (string $st): bool => $stepStates[$st] === 'done'));
        $progress = '<span class="phase-progress">' . $done . ' of ' . count($steps) . ' steps done'
            . '<span class="phase-bar"><i style="width:' . (int) round(100 * $done / count($steps)) . '%"></i></span></span>';
    }
    return '<summary>' . $icon . '<span class="phase-tag">' . $letter . '</span>'
        . '<span class="phase-heading"><h2>' . htmlspecialchars($title) . $badges . '</h2><span class="phase-sub">' . htmlspecialchars($sub) . '</span></span>'
        . $progress . '</summary>';
};
// Owner request (2026-10-26): the Compliance Checklist is split by when
// each task is done — "order" tasks (Due Diligence, ECGC Cover...) sit at the
// start of Step 7 alongside the Supplier PO; "shipment" tasks (Fumigation,
// Phytosanitary, Pre-Shipment Inspection...) at the start of Step 10. Both
// run alongside the other cards and never lock them. Each row saves on its
// own without reloading the page.
$renderComplianceCard = static function (string $phase, string $step) use ($complianceTasks, $order, $canManageComplianceChecklist, $canManageComplianceTaskTypes, $stepStates, $currentUserStep, $stepStatusIcon, $inspection): void {
    if (!$canManageComplianceChecklist) { // D-226: split out of close_orders
        return;
    }
    $tasks = array_values(array_filter($complianceTasks, static fn(array $ct): bool => ($ct['phase'] ?? 'shipment') === $phase));
    if ($tasks === []) {
        return;
    }
    $outstanding = count(array_filter($tasks, static fn(array $ct): bool => !in_array($ct['status'], ['approved', 'skipped'], true)));
    $status = $outstanding === 0 ? 'done' : ($stepStates[$step] === 'locked' ? 'locked' : 'current');
    $open = $outstanding > 0 && $step === $currentUserStep ? ' open' : '';
    $title = $phase === 'order' ? 'Compliance — with the Supplier PO' : 'Compliance — before shipment';
    ?>
  <details class="step-card step-card-parallel" id="<?= $phase === 'order' ? 'compliance-checklist' : 'compliance-checklist-shipment' ?>"<?= $open ?>>
    <summary><?= $stepStatusIcon($status) ?><h2><?= $title ?><?php if ($outstanding > 0): ?> <small class="muted">(<span data-compliance-outstanding><?= $outstanding ?></span> open)</small><?php endif; ?></h2></summary>
    <p class="muted small">Runs alongside the steps below — it never locks them. Every task must be resolved (approved or skipped with a reason) before the order can be marked fully settled. The task list is managed from <?= $canManageComplianceTaskTypes ? '<a href="/compliance-task-types">Compliance Task Types</a>' : 'Compliance Task Types' ?> (Admin-only).</p>
    <?php // Owner request (2026-10-26): one Save for the whole card — every row is posted together and each is stored on its own task. ?>
    <form method="post" action="/orders/<?= (int) $order['id'] ?>/compliance-tasks" class="compliance-card-form" data-no-draft>
      <?= \App\Helpers\Csrf::field() ?>
      <input type="hidden" name="phase" value="<?= htmlspecialchars($phase) ?>">
      <table class="list">
        <tr><th>Task</th><th>Status</th><th>Reason <small class="muted">(Not Applicable fills it in; Skipped needs one)</small></th></tr>
        <?php foreach ($tasks as $__i => $ct): ?>
        <tr data-compliance-row>
          <td><?= htmlspecialchars($ct['task_type_name']) ?>
            <input type="hidden" name="tasks[<?= (int) $__i ?>][task_type_id]" value="<?= (int) $ct['task_type_id'] ?>">
            <?php if (\App\Services\ShipmentGateService::isInspectionTask($ct) && $inspection): // Gap list G-3; D-262 fixed task key ?><br><span class="badge <?= $inspection['result'] === 'passed' ? 'badge-active' : 'badge-lost' ?>"><?= $inspection['result'] === 'passed' ? 'Passed' : 'Failed' ?></span> <small class="muted"><?= htmlspecialchars(\App\Helpers\Dates::short((string) $inspection['inspected_on'])) ?> · <?= htmlspecialchars((string) $inspection['agency_name']) ?></small><?php endif; ?>
            <?php if ($ct['resolved_at']): ?><br><span class="muted small"><?= htmlspecialchars($ct['resolved_at']) ?><?php if ($ct['resolved_by_name']): ?> by <?= htmlspecialchars($ct['resolved_by_name']) ?><?php endif; ?></span><?php endif; ?>
          </td>
          <td>
            <select name="tasks[<?= (int) $__i ?>][status]" data-compliance-status aria-label="<?= htmlspecialchars($ct['task_type_name']) ?> status" style="min-width:170px;">
              <?php
              // Owner request (2026-10-27): "Not Applicable" fills its reason in;
              // "Skipped" needs one typed. Both are saved as 'skipped'.
              $__naReason = \App\Repositories\OrderComplianceTaskRepository::NOT_APPLICABLE_REASON;
              $__isNa = $ct['status'] === 'skipped' && trim((string) ($ct['skip_reason'] ?? '')) === $__naReason;
              ?>
              <?php foreach (\App\Repositories\OrderComplianceTaskRepository::STATUSES as $key => $label): ?>
              <?php if ($key === 'skipped'): ?>
              <option value="skipped" data-auto-reason="<?= htmlspecialchars($__naReason) ?>" <?= $__isNa ? 'selected' : '' ?>>Not Applicable</option>
              <option value="skipped" <?= $ct['status'] === 'skipped' && !$__isNa ? 'selected' : '' ?>>Skipped (give a reason)</option>
              <?php else: ?>
              <option value="<?= htmlspecialchars($key) ?>" <?= $ct['status'] === $key ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
              <?php endif; ?>
              <?php endforeach; ?>
            </select>
          </td>
          <td><input type="text" name="tasks[<?= (int) $__i ?>][skip_reason]" class="compliance-skip-reason" data-compliance-reason value="<?= htmlspecialchars($ct['skip_reason'] ?? '') ?>" placeholder="Why is it not applicable?" aria-label="Why is it not applicable?"></td>
        </tr>
        <?php endforeach; ?>
      </table>
      <button type="submit" class="btn-sm">Save Checklist</button>
      <span class="muted small">Saves every row at once — only the rows you changed are updated.</span>
    </form>
    <?php if ($outstanding > 0): ?>
    <form method="post" action="/orders/<?= (int) $order['id'] ?>/compliance-tasks/mark-all-na" style="margin-top:10px;border-top:1px solid var(--line);padding-top:10px;" data-confirm="Mark every outstanding task in this checklist Not Applicable? Use this for a repeat order where these tasks genuinely do not apply.">
      <?= \App\Helpers\Csrf::field() ?>
      <input type="hidden" name="phase" value="<?= htmlspecialchars($phase) ?>">
      <label>Mark all remaining tasks here Not Applicable <small class="muted">(e.g. repeat order — reason required, applied to every outstanding task above)</small>
        <input type="text" name="skip_reason" placeholder="Reason (mandatory)" required style="min-width:260px;" value="<?= htmlspecialchars(\App\Repositories\OrderComplianceTaskRepository::NOT_APPLICABLE_REASON) ?>">
      </label>
      <button type="submit" class="btn-sm">Mark All N/A</button>
    </form>
    <?php endif; ?>
  </details>
    <?php
};
?>
<?php
// Owner decision D-310 (point 27, mockup approvals.png): a bar at the very top for whoever may approve
// something on this order, with a button straight to it; the person who asked sees that it is waiting.
$__apUser = (int) $currentUser['id'];
$__apRole = $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null;
$__apMine = array_values(array_filter(\App\Services\ApprovalsInbox::forOrder($__apUser, $__apRole, (int) $order['id']), static fn (array $i): bool => $i['bar'] !== ''));
$__apWaiting = \App\Services\ApprovalsInbox::waitingOnOthers($__apUser, $__apRole, (int) $order['id']);
?>
<?php if ($__apMine !== []): ?>
<div class="approval-bar" id="approval-bar" role="status">
  <?php foreach ($__apMine as $__ap): ?>
  <div class="approval-bar-row"><span><strong>Waiting for your approval:</strong> <?= htmlspecialchars($__ap['bar']) ?></span><a class="btn-sm" href="<?= htmlspecialchars($__ap['url']) ?>"><?= htmlspecialchars($__ap['bar_button']) ?></a></div>
  <?php endforeach; ?>
</div>
<?php endif; ?>
<?php if ($__apWaiting !== []): ?>
<div class="approval-bar waiting" id="approval-waiting" role="status">
  <?php foreach ($__apWaiting as $__apText): ?>
  <div class="approval-bar-row"><span><?= htmlspecialchars($__apText) ?></span></div>
  <?php endforeach; ?>
</div>
<?php endif; ?>
<?php
// Owner decision D-320 (point 26): a bar of real buttons at the top of the
// order page that stays visible while scrolling — each shown only to those
// allowed to use it (the same checks as before). "More" holds the rare ones.
$__barPendingCancellation = OrderCancellationRepository::findPendingForOrder((int) $order['id']);
$__barRequestCancel = $canCloseOrders && !in_array($order['status'], ['complete', 'lost', 'cancelled'], true)
    && $__barPendingCancellation === null;
$__barLoginAsClient = false;
if (PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'impersonate_client')) {
    $__barClient = \App\Repositories\ClientRepository::find((int) $order['client_id']);
    $__barLoginAsClient = $__barClient !== null && (int) ($__barClient['allow_staff_impersonation'] ?? 0) === 1 && (int) $__barClient['is_active'] === 1
        && \App\Repositories\CompanySettingsRepository::get('client_impersonation_enabled') === '1';
}
?>
<div class="order-action-bar" id="order-action-bar" data-testid="order-action-bar">
  <div class="order-action-bar-title"><strong><?= htmlspecialchars($order['order_reference']) ?></strong><?php if ($__barPendingCancellation !== null && $order['status'] !== 'cancelled'): // D-408 ?> <a class="badge badge-cancel-pending" href="#cancellation-request" data-testid="cancellation-pending-badge">Cancellation requested</a><?php endif; ?><?php if ($sees['client']): ?> &middot; <?= htmlspecialchars($order['company_legal_name']) ?><?php endif; ?></div>
  <div class="order-action-bar-buttons">
    <?php if ($canManageOrders): ?><a class="btn-sm" href="/orders/<?= (int) $order['id'] ?>/edit">Edit order</a><?php endif; ?>
    <a class="btn-sm btn-secondary" href="#document-review-approval">Documents</a>
    <?php if ($canViewReports): ?><a class="btn-sm btn-secondary" href="/reports/order/<?= (int) $order['id'] ?>">Full report</a><?php endif; ?>
    <?php // D-473 (owner 4 Dec 2026, mockup staff-1): Duplicate, Archive, Mark as lost and Request cancellation live in "More" (each still asks for its reason/confirmation).
      $__barArchive = $canManageOrders && (int) ($order['is_archived'] ?? 0) !== 1;
      $__barMarkLost = $order['status'] === 'active' && $canCloseOrders; ?>
    <?php if ($canManageOrders || $__barRequestCancel || $__barLoginAsClient || $canViewAuditLog): ?>
    <details class="order-action-more" data-order-more>
      <summary class="btn-sm btn-secondary">More &#9662;</summary>
      <div class="order-action-more-menu">
        <?php if ($canManageOrders): ?>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/duplicate" onsubmit="return confirm('Create a new order copying this one\'s client, commercial terms, and product lines? Nothing about this order changes.');">
          <?= Csrf::field() ?>
          <button type="submit" title="Repeat order — copies client, commercial terms, and product lines into a brand-new order">Duplicate order</button>
        </form>
        <?php endif; ?>
        <?php if ($__barArchive): ?><button type="submit" form="order-archive-form">Archive order</button><?php endif; ?>
        <?php if ($__barMarkLost): ?><button type="button" class="menu-danger" onclick="openMarkLost()">Mark as lost&hellip;</button><?php endif; ?>
        <?php if ($__barRequestCancel): ?><button type="button" class="menu-danger" onclick="promptRequestCancellation(document.getElementById('request-cancellation-btn'))">Request cancellation&hellip;</button><?php endif; ?>
        <?php if ($__barLoginAsClient): ?>
        <form method="post" action="/clients/<?= (int) $order['client_id'] ?>/impersonate" target="_blank" data-confirm="Log in as <?= htmlspecialchars((string) $order['company_legal_name']) ?>? This opens their client-portal view in a new tab, alongside your own session here. This is logged.">
          <?= Csrf::field() ?>
          <button type="submit">Log in as client &#8599;</button>
        </form>
        <?php endif; ?>
        <?php if ($canViewAuditLog): ?><a href="/orders/<?= (int) $order['id'] ?>/audit-log">Audit trail</a><?php endif; ?>
      </div>
    </details>
    <?php endif; ?>
  </div>
</div>
<div class="card page-wide">
  <?php if (($_GET['from'] ?? '') === 'kanban'): ?>
  <?php if ($canListOrders): ?><p class="muted small"><a href="/orders">&larr; Back to Board</a></p><?php endif; ?>
  <?php else: ?>
  <?php if ($canListOrders): ?><p class="muted small"><a href="/orders">&larr; Back to Orders</a></p><?php endif; ?>
  <?php endif; ?>
  <?php // D-473 (owner 4 Dec 2026, mockup staff-1): one header — status, client, terms, then assignees and department owners as one line of name tags. ?>
  <div class="order-title-row"><h1><?= htmlspecialchars($order['order_reference']) ?>
    <?php if ($order['status'] !== 'active'): ?><span class="badge badge-<?= htmlspecialchars($order['status']) ?>"><?= htmlspecialchars($order['status']) ?></span><?php endif; ?>
  </h1><?php if ($order['status'] === 'active'): ?><span class="chip chip-info" data-order-status>Active</span><?php endif; ?></div>
  <p class="muted order-head-line">
    <?php if ($sees['client']): // D-214: Procurement sees the order number only (QA R7-N02) ?><?php if ($canOpenClient): ?><a href="/clients/<?= (int) $order['client_id'] ?>"><strong><?= htmlspecialchars($order['company_legal_name']) ?></strong></a><?php else: ?><strong><?= htmlspecialchars($order['company_legal_name']) ?></strong><?php endif; ?> &nbsp;·&nbsp;<?php endif; ?>
    Buyer inquiry ref <?= htmlspecialchars($order['buyer_inquiry_ref']) ?> &nbsp;·&nbsp;
    <?= htmlspecialchars($order['incoterm_code']) ?> <?= htmlspecialchars($order['port_of_loading_city'] ?? $order['port_of_loading_name'] ?? '') ?>
  </p>
  <?php
    $__owners = \App\Repositories\DepartmentTaskRepository::ownersForOrder((int) $order['id']);
    $__assignedUserIds = array_column($assignees, 'user_id');
  ?>
  <?php if (!empty($seesAllOrders) || !empty($canAssignOwner) || $__owners !== []): ?>
  <div class="order-people" data-order-people>
    <?php if (!empty($seesAllOrders) || !empty($canAssignOwner)): ?>
    <span class="k">Assigned:</span>
    <?php foreach ($assignees as $__assignee): ?>
      <?php if (!empty($canAssignOwner)): ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/assignees/<?= (int) $__assignee['user_id'] ?>/remove" style="display:inline" onsubmit="return confirm('Remove <?= htmlspecialchars(addslashes($__assignee['name'])) ?> as an assignee on this order?');">
        <?= Csrf::field() ?>
        <span class="name-tag"><?= htmlspecialchars($__assignee['name']) ?> <button type="submit" class="name-tag-x" title="Remove <?= htmlspecialchars($__assignee['name']) ?>" aria-label="Remove <?= htmlspecialchars($__assignee['name']) ?>">&times;</button></span>
      </form>
      <?php else: ?><span class="name-tag"><?= htmlspecialchars($__assignee['name']) ?></span><?php endif; ?>
    <?php endforeach; ?>
    <?php if ($assignees === []): ?><span class="muted">Unassigned</span><?php endif; ?>
    <?php if (!empty($canAssignOwner)): ?>
    <details class="assignee-add">
      <summary class="name-tag name-tag-add">+ Add</summary>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/assignees" class="btn-row assignee-add-form">
        <?= Csrf::field() ?>
        <label class="muted small" style="margin:0;">Add assignee
          <select name="user_id" style="margin-left:4px;">
            <?php foreach ($activeUsers as $u): ?>
              <?php if (in_array((int) $u['id'], $__assignedUserIds, true)): continue; endif; ?>
              <option value="<?= (int) $u['id'] ?>"><?= htmlspecialchars(\App\Services\OrderTabsView::personLabel((string) $u['name'], $u['role_name'] ?? null)) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <button type="submit" class="btn-sm">Add</button>
      </form>
    </details>
    <?php endif; ?>
    <?php endif; ?>
    <?php if ($__owners !== []): ?>
    <span class="order-owners-line"><span class="k">Owners:</span>
      <?php foreach ($__owners as $__i => $__o): ?><?= $__i > 0 ? ' · ' : '' ?><?= htmlspecialchars((string) $__o['name']) ?> <?= $__o['owner_name'] !== null ? '<strong>' . htmlspecialchars((string) $__o['owner_name']) . '</strong>' : '<em class="muted">none yet</em>' ?><?php endforeach; ?>
      &nbsp;<a href="#department-owners" class="small">Set owners</a>
    </span>
    <?php endif; ?>
  </div>
  <?php endif; ?>
  <?php if ($duplicatedFromOrder): ?>
    <p class="notice notice-info">This order was created as a repeat order from <a href="/orders/<?= (int) $duplicatedFromOrder['id'] ?>"><?= htmlspecialchars($duplicatedFromOrder['order_reference']) ?></a>.<?php if ($supplierPo && $supplierPo['status'] === 'draft'): ?> Its Supplier PO terms were carried over below as a draft — review and confirm once Stage 5 is reached.<?php endif; ?></p>
  <?php endif; ?>
  <?php if (!empty($duplicatedIntoOrders)): ?>
    <p class="notice notice-info">Repeat order<?= count($duplicatedIntoOrders) === 1 ? '' : 's' ?> placed from this order:
      <?php foreach ($duplicatedIntoOrders as $i => $d): ?><?= $i > 0 ? ', ' : '' ?><a href="/orders/<?= (int) $d['id'] ?>"><?= htmlspecialchars($d['order_reference']) ?></a><?php endforeach; ?>.
    </p>
  <?php endif; ?>
  <?php if ($order['status'] === 'lost'): ?>
    <p class="muted small">Marked lost<?php if ($order['lost_at']): ?> on <?= htmlspecialchars($order['lost_at']) ?><?php endif; ?><?php if ($order['lost_reason']): ?> — reason: <?= htmlspecialchars($order['lost_reason']) ?><?php endif; ?></p>
    <?php if (($order['lost_category'] ?? null) === \App\Services\ProspectService::LOST_CATEGORY): // Owner decision D-394 ?>
    <p class="notice notice-info" data-testid="prospect-closed-note">Closed automatically on <?= htmlspecialchars(\App\Helpers\Dates::short((string) $order['lost_at'])) ?>: the quick-quote prospect did not reply. Nothing was deleted. To quote again, use Duplicate order for a fresh quotation (and reactivate the client if it is deactivated).</p>
    <?php endif; ?>
  <?php endif; ?>
  <?php if ((int) ($order['is_archived'] ?? 0) === 1): ?>
    <p class="muted small">Archived<?php if ($order['archived_at']): ?> on <?= htmlspecialchars($order['archived_at']) ?><?php endif; ?> — hidden from the main Orders list. Nothing was deleted.</p>
    <?php if ($canManageOrders): ?>
    <form method="post" action="/orders/<?= (int) $order['id'] ?>/unarchive" style="display:inline" onsubmit="return confirm('Restore <?= htmlspecialchars(addslashes($order['order_reference'])) ?> to the main Orders list?');">
      <?= Csrf::field() ?>
      <button type="submit" class="btn-sm btn-success">Restore from Archive</button>
    </form>
    <?php endif; ?>
  <?php elseif ($canManageOrders): ?>
    <form method="post" action="/orders/<?= (int) $order['id'] ?>/archive" id="order-archive-form" hidden onsubmit="return confirm('Archive <?= htmlspecialchars(addslashes($order['order_reference'])) ?>? It will no longer appear in the main Orders list, but nothing is deleted and it can be restored any time.');">
      <?= Csrf::field() ?>
      <button type="submit" class="btn-sm btn-secondary">Archive Order</button><?php // D-473: submitted from More ▾ ?>
    </form>
  <?php endif; ?>
  <?php if ($order['status'] === 'active' && $canCloseOrders): ?>
  <form method="post" action="/orders/<?= (int) $order['id'] ?>/mark-lost" class="mark-lost-form review-banner" id="order-mark-lost" hidden onsubmit="return confirmMarkLost(this);">
    <?= Csrf::field() ?>
    <strong>Mark this order as lost</strong><?php // D-473: opened from More ▾ ?>
    <input type="hidden" name="reason" class="mark-lost-reason">
    <?php // Owner decision D-378: an optional lost category (Sales Performance → "Top lost category"); the reason stays required. ?>
    <label class="mark-lost-category">Lost reason category (optional)
    <select name="lost_category">
      <option value="">Choose… (optional)</option>
      <?php foreach (\App\Services\SalesTargetService::LOST_CATEGORIES as $__lk => $__ll): ?><option value="<?= htmlspecialchars($__lk) ?>"><?= htmlspecialchars($__ll) ?></option><?php endforeach; ?>
    </select></label>
    <button type="button" class="btn-sm btn-danger" onclick="promptMarkLost(this)">Mark as Lost</button>
    <button type="button" class="btn-sm btn-secondary" onclick="this.closest('form').hidden = true">Cancel</button>
  </form>
  <script>
    function openMarkLost() {
      var f = document.getElementById('order-mark-lost');
      if (!f) { return; }
      var more = document.querySelector('[data-order-more]'); if (more) { more.open = false; }
      f.hidden = false;
      f.scrollIntoView({ block: 'center' });
      var sel = f.querySelector('select'); if (sel) { sel.focus(); }
    }
    function promptMarkLost(btn) {
      var form = btn.closest('form');
      var reason = promptForReason('Why is this order lost? (required — recorded in the audit log)');
      if (!reason) { return; }
      form.querySelector('.mark-lost-reason').value = reason.trim();
      form.requestSubmit ? form.requestSubmit() : form.submit();
    }
    function confirmMarkLost(form) {
      var reason = form.querySelector('.mark-lost-reason').value;
      if (!reason) { return false; }
      return confirm('Mark <?= htmlspecialchars(addslashes($order['order_reference'])) ?> as LOST? This locks the order (same as closing it) and cannot be undone from this screen.');
    }
  </script>
  <?php endif; ?>

  <?php
    // External QA report M-09: formal cancellation workflow, distinct
    // from Mark as Lost above (which only ever applies pre-money, while
    // this order is still 'active' with no BL on file). A request here
    // never changes the order's own status; only an approval does.
    $__pendingCancellation = OrderCancellationRepository::findPendingForOrder((int) $order['id']);
  ?>
  <?php if ($order['status'] === 'cancelled'): ?>
    <?php $__cancellationHistory = OrderCancellationRepository::forOrder((int) $order['id']); $__approvedCancellation = $__cancellationHistory[0] ?? null; foreach ($__cancellationHistory as $__c) { if ($__c['status'] === 'approved') { $__approvedCancellation = $__c; break; } } ?>
    <p class="muted small">
      Cancelled<?php if ($__approvedCancellation && $__approvedCancellation['decided_at']): ?> on <?= htmlspecialchars($__approvedCancellation['decided_at']) ?> by <?= htmlspecialchars($__approvedCancellation['decided_by_name'] ?? 'unknown') ?><?php endif; ?>
      <?php if ($__approvedCancellation): ?> — reason: <?= htmlspecialchars($__approvedCancellation['reason']) ?><?php endif; ?>
      <?php if ($__approvedCancellation && $__approvedCancellation['refund_status'] !== 'not_applicable'): ?>
        <br>Refund: <?= htmlspecialchars(str_replace('_', ' ', $__approvedCancellation['refund_status'])) ?><?php if ($__approvedCancellation['refund_amount'] !== null && $sees['buyer_payments']): ?> — <?= htmlspecialchars($order['currency_code'] ?? '') ?> <?= number_format((float) $__approvedCancellation['refund_amount'], 2) ?><?php endif; ?><?php if (!empty($__approvedCancellation['refund_reference']) && $sees['buyer_payments']): ?> · paid <?= htmlspecialchars(\App\Helpers\Dates::short((string) $__approvedCancellation['refund_paid_at'])) ?>, bank ref <?= htmlspecialchars((string) $__approvedCancellation['refund_reference']) ?><?php endif; ?>
        <?php if ($__approvedCancellation['refund_status'] === 'pending' && $canCloseOrders): ?>
          <form method="post" action="/orders/<?= (int) $order['id'] ?>/cancellation/<?= (int) $__approvedCancellation['id'] ?>/complete-refund" style="display:inline" onsubmit="return confirm('Mark this refund as completed? Record this only once the money has actually been sent back.');">
            <?= Csrf::field() ?>
            <label class="small">Refund paid on *<input type="date" name="refund_paid_at" required max="<?= date('Y-m-d') ?>"></label>
            <label class="small">Bank reference of the refund * <input type="text" name="refund_reference" required minlength="4" maxlength="100" pattern="[A-Za-z0-9][A-Za-z0-9 .\/_#:\(\)\-]*" placeholder="SWIFT / UTR" style="width:200px" title="Lets anyone match this refund to the bank statement later"></label>
            <input type="text" name="refund_notes" placeholder="Note (optional)" style="width:200px" aria-label="Note" maxlength="500">
            <button type="submit" class="btn-sm btn-secondary">Mark Refund Completed</button>
          </form>
        <?php endif; ?>
      <?php endif; ?>
    </p>
  <?php elseif ($__pendingCancellation): ?>
    <div class="review-banner cancel-request-box" id="cancellation-request" style="flex-direction:column;align-items:stretch;gap:6px">
      <?php // D-408 (owner 22 Nov 2026): say plainly that the request waits for approval and what happens next. ?>
      <div class="cancel-request-text" data-testid="cancellation-request-text">
        <div class="cancel-request-title">⏳ Cancellation requested — waiting for approval</div>
        <div>The request has been sent for approval. It is on the <a href="/approvals">Approvals</a> page of the people who can approve cancellations.</div>
        <div>Requested by <strong><?= htmlspecialchars($__pendingCancellation['requested_by_name'] ?? 'a deleted user') ?></strong> on <?= htmlspecialchars(date('j M Y, H:i', strtotime((string) $__pendingCancellation['requested_at']))) ?> · Reason: <?= htmlspecialchars($__pendingCancellation['reason']) ?></div>
        <div>The order stays <strong>Active</strong> until someone approves; it then becomes <strong>Cancelled</strong>. If the request is rejected, the order simply carries on.</div>
      </div>
      <?php if ($canEditLockedData): ?>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/cancellation/<?= (int) $__pendingCancellation['id'] ?>/approve" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap" onsubmit="return confirm('Approve this cancellation? The order will be locked as CANCELLED and this cannot be undone from this screen.');">
          <?= Csrf::field() ?>
          <select name="refund_status" aria-label="Refund status">
            <option value="not_applicable">No refund applicable</option>
            <option value="pending">Refund pending</option>
          </select>
          <input type="number" name="refund_amount" min="0.01" step="0.01" placeholder="Refund amount (optional), e.g. 2500.00" style="width:200px" aria-label="Refund amount">
          <input type="text" name="decision_notes" placeholder="Approval notes (optional)" style="width:220px" aria-label="Approval notes" maxlength="500">
          <button type="submit" class="btn-sm btn-success">Approve Cancellation</button>
        </form>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/cancellation/<?= (int) $__pendingCancellation['id'] ?>/reject" style="display:flex;gap:6px;align-items:center" onsubmit="return confirmRejectCancellation(this);">
          <?= Csrf::field() ?>
          <input type="hidden" name="decision_notes" class="reject-cancellation-notes">
          <button type="button" class="btn-sm btn-danger" onclick="promptRejectCancellation(this)">Reject Cancellation</button>
        </form>
        <script>
          function promptRejectCancellation(btn) {
            var form = btn.closest('form');
            var notes = promptForReason('Why is this cancellation request being rejected? (required — recorded in the audit log)');
            if (!notes) { return; }
            form.querySelector('.reject-cancellation-notes').value = notes.trim();
            form.requestSubmit ? form.requestSubmit() : form.submit();
          }
          function confirmRejectCancellation(form) {
            var notes = form.querySelector('.reject-cancellation-notes').value;
            if (!notes) { return false; }
            return confirm('Reject this cancellation request? The order is unaffected.');
          }
        </script>
      <?php endif; ?>
    </div>
  <?php elseif ($canCloseOrders && !in_array($order['status'], ['complete', 'lost'], true)): ?>
    <form method="post" action="/orders/<?= (int) $order['id'] ?>/cancellation/request" hidden onsubmit="return confirmRequestCancellation(this);"><?php // D-473: started from More ▾ ?>
      <?= Csrf::field() ?>
      <input type="hidden" name="reason" class="request-cancellation-reason">
      <button type="button" class="btn-sm btn-danger" id="request-cancellation-btn" onclick="promptRequestCancellation(this)">Request Cancellation</button>
    </form>
    <script>
      function promptRequestCancellation(btn) {
        var form = btn.closest('form');
        var reason = promptForReason('Why is cancellation being requested? (required — recorded in the audit log; a privileged second person still has to approve this)');
        if (!reason) { return; }
        form.querySelector('.request-cancellation-reason').value = reason.trim();
        form.requestSubmit ? form.requestSubmit() : form.submit();
      }
      function confirmRequestCancellation(form) {
        var reason = form.querySelector('.request-cancellation-reason').value;
        if (!reason) { return false; }
        return confirm('Request cancellation for <?= htmlspecialchars(addslashes($order['order_reference'])) ?>? This does not cancel the order by itself — a privileged second person still has to approve it.');
      }
    </script>
  <?php endif; ?>

  <?php if ($sees['client']) { require __DIR__ . '/_buyer_details_change.php'; } // D-337: buyer details vs the client ?>

  <?php
    // Point 2 (2026-10-01): a quick-glance horizontal line-with-dots
    // indicator of where this order stands in the 9-stage pipeline. This
    // used to sit above a second, more detailed "Stage N" chip grid that
    // repeated the exact same 9-stage status in box form — removed (QA
    // feedback: showing the same status three times, once here and again
    // via every step-card's own status icon, reads as duplication rather
    // than detail) so the dots are now the only stage-level indicator.
    // The connecting line segment left of a step is colored via CSS
    // purely off that step's own status class (in_progress/gate_passed/
    // skipped all mean "the process has reached this far"), so no extra
    // per-segment markup is needed.
  ?>
  <div class="process-stepper" role="list" aria-label="Order stage sequence">
    <?php foreach ($stages as $s): ?>
      <div class="process-step <?= htmlspecialchars($s['status']) ?>" role="button" tabindex="0" data-stage="<?= (int) $s['stage_number'] ?>" aria-label="Jump to Stage <?= (int) $s['stage_number'] ?> — <?= htmlspecialchars($s['stage_name']) ?>" <?= $s['status'] === 'in_progress' ? 'aria-current="step"' : '' ?>>
        <div class="process-step-dot"><?= (int) $s['stage_number'] ?></div>
        <div class="process-step-label"><?= htmlspecialchars($s['stage_name']) ?></div>
      </div>
    <?php endforeach; ?>
  </div>
  <!-- External QA report U-12: on a phone the 1-9 progress line only
       shows stages 1-4 with no hint that it scrolls sideways for the
       rest. CSS-only, shown just at the same <=900px width everything
       else on this page already switches to a mobile layout at. -->
  <p class="muted small stepper-scroll-hint">&larr;&rarr; Swipe to see all stages</p>
  <?php // D-473 (owner 4 Dec 2026, mockup staff-1): what the current step needs, with a link that opens it.
    $__next = \App\Services\OrderTopView::nextStep($currentUserStep, (string) $order['status'], $orderClosed, !empty($sees['selling']) ? count($linePricing['blocking'] ?? []) : 0); ?>
  <?php if ($__next !== null): ?>
  <div class="order-next" data-order-next>
    <?php // App audit (5 Dec 2026, a03): one numbering — the step named here is the step card's own number; the stage line above counts 9 stages, so say which stage it belongs to.
      $__curStage = null; foreach ($stages as $__st) { if ($__st['status'] === 'in_progress') { $__curStage = $__st; break; } } ?>
    <span><b>Next step — Step <?= htmlspecialchars($__next['step']) ?>: <?= htmlspecialchars($__next['title']) ?>.</b><?php if ($__curStage !== null): ?> <span class="muted small" data-next-stage>(stage <?= (int) $__curStage['stage_number'] ?> of <?= count($stages) ?> on the line above: <?= htmlspecialchars((string) $__curStage['stage_name']) ?>)</span><?php endif; ?><?php if ($__next['waiting'] !== null): ?> Waiting on: <?= htmlspecialchars($__next['waiting']) ?><?php endif; ?></span>
    <span class="btn-row"><?php if ($__next['waiting'] !== null): ?><a class="btn btn-sm btn-secondary" href="#step-products">Price check</a><?php endif; ?><a class="btn btn-sm" href="#<?= htmlspecialchars($__next['anchor']) ?>">Open step <?= htmlspecialchars($__next['step']) ?></a></span>
  </div>
  <?php endif; ?>

  <div class="order-layout" id="order-layout">
    <div class="step-sequence" id="order-panels">

  <?php // D-257 Phase 0B: the quality documents sit inside the Products card; it opens while one is still awaited. ?>
  <?php $__qualityDocs = \App\Repositories\OrderQualityDocumentRepository::forOrder((int) $order['id']); $__qualityOpen = array_filter($__qualityDocs, static fn ($qd) => $qd['status'] !== 'approved') !== []; ?>
  <?php // Owner decision D-342 (mockup screen 2): after an activated "Products & prices" amendment, what to re-issue. ?>
  <?php $__reissue = $canManageOrders ? \App\Services\ProductsAmendmentService::checklist($order) : null; ?>
  <?php if ($__reissue !== null): ?>
  <div class="card reissue-checklist" id="reissue-checklist">
    <h2><?= htmlspecialchars($__reissue['title']) ?></h2>
    <p class="muted"><?= htmlspecialchars($__reissue['intro']) ?></p>
    <table class="list">
      <tr><th>Document</th><th>Status</th><th>What to do</th></tr>
      <?php foreach ($__reissue['items'] as $__ri): ?>
      <tr>
        <td><?= htmlspecialchars($__ri['document']) ?></td>
        <td><?= $__ri['state'] === 'todo' ? '⚠ ' : '' ?><?= htmlspecialchars($__ri['status']) ?></td>
        <td>
          <?php if ($__ri['state'] === 'ok'): ?>
            <span class="ok">✓ <?= htmlspecialchars($__ri['todo']) ?></span>
          <?php else: ?>
            <span class="todo"><?= htmlspecialchars($__ri['todo']) ?></span>
            <?php $__codes = array_values(array_filter([$__ri['generate'] ?? null, !empty($__ri['generate_ci']) ? 'CI' : null, !empty($__ri['generate_pl']) ? 'PL' : null])); ?>
            <?php foreach ($__codes as $__code): ?>
              <?php if ($canGenerateDocuments): ?>
              <form method="post" action="/orders/<?= (int) $order['id'] ?>/documents/generate" class="inline-form">
                <?= Csrf::field() ?>
                <input type="hidden" name="document_type" value="<?= $__code ?>">
                <input type="hidden" name="generate_pdf" value="1">
                <button type="submit" class="btn-sm" data-loading-text="Generating…">Generate revised <?= ['PI' => 'Proforma Invoice', 'OC' => 'Order Confirmation', 'CI' => 'Commercial Invoice', 'PL' => 'Packing List'][$__code] ?> ›</button>
              </form>
              <?php endif; ?>
            <?php endforeach; ?>
            <?php if (isset($__ri['tick'])): ?>
              <form method="post" action="/orders/<?= (int) $order['id'] ?>/amendments/<?= (int) $__ri['tick'] ?>/buyer-po-amended" class="inline-form">
                <?= Csrf::field() ?>
                <button type="submit" class="btn-sm btn-secondary">✓ The signed amendment amends the Buyer PO</button>
              </form>
            <?php endif; ?>
            <?php if (isset($__ri['link'])): ?><a href="<?= htmlspecialchars($__ri['link']) ?>">Supplier PO ›</a><?php endif; ?>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>
    <p class="notice notice-info"><?= htmlspecialchars($__reissue['money']) ?><?= !empty($seesPriceBuildup) && $__reissue['rate'] !== null ? ' ' . htmlspecialchars($__reissue['rate']) : '' ?></p>
  </div>
  <?php endif; ?>

  <?php // App audit (owner "approve all", 5 Dec 2026, mockup a03): below At a glance the page sits in the sitewide tab bar
    // (D-472). Steps keeps every step card in its order (D-473: "with step, sequentially"); the other tabs hold the panels used
    // from any step. Same cards, forms and rules as before — only where they sit. Without JavaScript every panel shows stacked
    // in the old order; a link or #anchor to anything inside a panel opens its tab. ?>
  <?php $__orderTabs = \App\Services\OrderTabsView::tabs($canEditLockedData, !empty($sees['selling']) ? count($linePricing['blocking'] ?? []) : 0, count($docPendingActions ?? [])); ?>
  <div class="staff-tabs order-tabs" id="order-tabs" data-page-tabs data-order-tabs>
    <nav class="tabs-nav" role="tablist" aria-label="Parts of this order">
      <?php foreach ($__orderTabs as $__ti => $__t): ?><button type="button" class="tab-btn" role="tab" id="<?= $__t['id'] ?>-tab" data-tab-target="<?= $__t['id'] ?>" aria-controls="<?= $__t['id'] ?>" aria-selected="<?= $__ti === 0 ? 'true' : 'false' ?>"><?= htmlspecialchars($__t['label']) ?><?php if ($__t['count'] > 0): ?> <span class="nav-badge" data-tab-count><?= (int) $__t['count'] ?></span><?php endif; ?></button>
      <?php endforeach; ?>
    </nav>

  <div id="order-tab-products" data-page-tab-panel role="tabpanel"><div class="step-sequence">
  <details class="step-card" id="step-products"<?= (($sees['selling'] && $linePricing['blocking'] !== []) || $__qualityOpen) ? ' open' : '' ?>>
    <summary><h2>Products</h2></summary>
    <?php // D-441 point 4: each staff member sees what a lower price costs THEM (their own team-incentive share only).
      if (($__myLoss = \App\Services\IncentiveService::priceLossFor((int) $order['id'], (int) $currentUser['id'])) !== null): ?>
      <p class="notice notice-info" data-my-incentive-loss>Your team incentive share on this order: at the normal prices about <b>₹<?= \App\Helpers\MoneyFormat::indian($__myLoss['normal'], 0) ?></b> · at these prices <b>₹<?= \App\Helpers\MoneyFormat::indian($__myLoss['now'], 0) ?></b> (−₹<?= \App\Helpers\MoneyFormat::indian($__myLoss['normal'] - $__myLoss['now'], 0) ?>). Selling at the normal price earns everyone more.</p>
    <?php endif; ?>
    <?php if (!empty($sees['selling']) && !empty($linePricing['ctx']['value_held'])): // D-443 ?>
      <p class="notice notice-warning" data-value-hold><?= htmlspecialchars((string) $linePricing['ctx']['value_hold']) ?><?php if ($canManageOrders): // QA R11-N08 (D-022) ?> <a href="/orders/<?= (int) $order['id'] ?>/amendments">Open Amendments</a><?php endif; ?></p>
    <?php endif; ?>
    <?php // Owner decision D-273 (point 17): one compact products table, summary bar, totals and side-panel editing. ?>
    <?php include __DIR__ . '/_products_table.php'; ?>
    <?php // Owner decision D-215 (5a-2): service lines are invoiced on their own Export Service Invoice. ?>
    <?php $__serviceLines = array_filter($products, static fn (array $p): bool => ($p['line_type'] ?? 'goods') === 'service'); ?>
    <?php if ($__serviceLines && $canGenerateDocuments && $sees['selling']): ?>
      <div class="esi-generate">
        <p class="muted small">This order has <?= count($__serviceLines) ?> service line<?= count($__serviceLines) === 1 ? '' : 's' ?>. Services are invoiced on their own Export Service Invoice (under LUT, SAC codes) and paid against it — the Commercial Invoice stays goods-only.</p>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/documents/generate" style="display:inline" onsubmit="return confirmDocumentRegeneration(this);">
          <?= Csrf::field() ?>
          <input type="hidden" name="document_type" value="ESI">
          <label class="checkbox-row" style="display:inline-block; margin:0 6pt 0 0; font-weight:normal;"><input type="checkbox" name="generate_pdf" value="1" checked disabled> PDF</label><input type="hidden" name="generate_pdf" value="1">
          <label class="checkbox-row" style="display:inline-block; margin:0 6pt 0 0; font-weight:normal;"><input type="checkbox" name="generate_docx" value="1"> DOCX</label>
          <button type="submit" class="btn-sm <?= isset($latestDocByCode['ESI']) ? 'btn-doc-regenerate' : 'btn-doc-new' ?>" data-loading-text="Generating…">Generate Export Service Invoice</button><?= $__docAlreadyNote('ESI') ?>
        </form>
      </div>
    <?php endif; ?>

  <?php // Owner decision D-340 (12 Nov 2026): the rate this order's prices were worked out at — price build-up viewers (MD, ED) only; never on documents (D-304). ?>
  <?php $__fxOrderLine = $sees['selling'] && !empty($seesPriceBuildup) ? \App\Services\FxRateService::orderLine($order, $linePricing['lines']) : null; ?>
  <?php if ($__fxOrderLine !== null): ?><p class="price-rate-line small muted" id="price-rate">ⓘ <?= htmlspecialchars($__fxOrderLine) ?></p><?php endif; ?>
  <?php // Owner decision D-245 P2: Price check — lines below the floor of whoever sells the order (inside the Products card). ?>
  <?php $__pcLines = array_values(array_filter($linePricing['lines'], static fn (array $c): bool => in_array($c['status'], [\App\Services\OrderLinePricing::BELOW, \App\Services\OrderLinePricing::BELOW_MINIMUM, \App\Services\OrderLinePricing::NO_PRICE, \App\Services\OrderLinePricing::NEEDS_SIZE, \App\Services\OrderLinePricing::CBM_CALCULATED, \App\Services\OrderLinePricing::APPROVED], true))); ?>
  <?php if ($sees['selling'] && $__pcLines !== []): ?>
  <div class="price-check" id="price-check">
    <?php // D-305 (point 19): staff see "for this order" figures on an associate's client order; only price build-up viewers see who sells it and at what level. ?>
    <?php $__forOrder = !empty($linePricing['ctx']['associate']); $__seesBuild = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'view_price_buildup'); ?>
    <h3>Price check <small class="muted"><?= $__seesBuild ? '(sold by ' . htmlspecialchars((string) $linePricing['ctx']['label']) . ')' : ($__forOrder ? '— quote and lowest for this order' : '') ?></small></h3>
    <?php if ($__forOrder): ?><p class="muted small">ⓘ This client came through an associate, so this order's prices are higher.</p><?php endif; ?>
    <table class="list">
      <tr><th>Line</th><th>Description and size</th><th>Your price (USD)</th><th><?= $__forOrder ? 'Quote · lowest for this order' : 'Quote · your lowest' ?></th><th>Check</th><th></th></tr>
      <?php foreach ($__pcLines as $__pc): $__pl = $__pc['line']; $__pf = $__pc['figures']; $__pconv = $__pc['conversion'] ?? null; $__pconverted = $__pconv !== null && $__pconv['factor'] !== null && abs((float) $__pconv['factor'] - 1.0) > 1e-9; ?>
        <tr>
          <td><?= (int) $__pl['line_no'] ?></td>
          <td><?= htmlspecialchars((string) $__pl['description']) ?><?php if (($__pl['dimensions'] ?? '') !== ''): ?><br><span class="muted small"><?= htmlspecialchars((string) $__pl['dimensions']) ?><?= $__pconverted ? ' → ' . rtrim(rtrim(number_format((float) $__pconv['factor'], 4, '.', ''), '0'), '.') . ' ' . htmlspecialchars(\App\Services\LineUnits::label((string) $__pconv['ref_unit'])) . ' per ' . htmlspecialchars(\App\Services\LineUnits::label((string) $__pconv['line_unit'])) : '' ?></span><?php endif; ?></td>
          <td><?= number_format((float) $__pl['unit_price'], 2) ?><?= ($__pl['unit'] ?? '') !== '' ? ' / ' . htmlspecialchars((string) $__pl['unit']) : '' ?>
            <?php if ($__pconverted && isset($__pconv['price_ref'])): ?><br><span class="muted small">= USD <?= number_format((float) $__pconv['price_ref'], 2) ?> / <?= htmlspecialchars(\App\Services\LineUnits::label((string) $__pconv['ref_unit'])) ?></span><?php endif; ?></td>
          <td><?= $__pf !== null ? number_format((float) $__pf['quote'], 2) . ' · ' . number_format((float) $__pf['floor'], 2) . ($__pconverted ? ' <span class="muted small">per ' . htmlspecialchars(\App\Services\LineUnits::label((string) $__pconv['line_unit'])) . '</span>' : '') : '—' ?></td>
          <td>
            <?php if ($__pc['status'] === \App\Services\OrderLinePricing::NEEDS_SIZE): ?>
              <span class="price-badge price-badge-size">Size needed</span>
              <div class="muted small"><?= htmlspecialchars((string) $__pc['note']) ?></div>
            <?php elseif ($__pc['status'] === \App\Services\OrderLinePricing::APPROVED): ?>
              <span class="price-badge price-badge-approved">Approved by <?= htmlspecialchars((string) (\App\Repositories\UserRepository::findById((int) $__pc['approval']['by'])['name'] ?? '—')) ?></span>
              <div class="muted small"><?= htmlspecialchars((string) $__pc['approval']['at']) ?> — <?= htmlspecialchars((string) $__pc['approval']['reason']) ?></div>
            <?php elseif ($__pc['status'] === \App\Services\OrderLinePricing::BELOW_MINIMUM): ?>
              <span class="price-badge price-badge-bad">✗ Below what NexaCrest can accept — raise it</span>
            <?php elseif ($__pc['status'] === \App\Services\OrderLinePricing::NO_PRICE): ?>
              <span class="price-badge price-badge-bad">No price set — needs MD approval</span>
            <?php elseif ($__pc['status'] === \App\Services\OrderLinePricing::CBM_CALCULATED): ?>
              <?php // Owner decision D-338 (2b): the CBM price was only worked out from the supplier's thinner base. ?>
              <span class="price-badge price-badge-bad">CBM price worked out — needs MD approval</span>
              <div class="muted small"><?= htmlspecialchars((string) $__pc['cbm_reason']) ?></div>
            <?php else: ?>
              <span class="price-badge price-badge-bad">✗ <?= $__forOrder ? 'Below the lowest for this order' : 'Below your lowest price' ?></span>
            <?php endif; ?>
            <?php if ($__pc['requested'] && $__pc['status'] !== \App\Services\OrderLinePricing::APPROVED): ?><div class="muted small">Sent to the MD for approval.</div><?php endif; ?>
          </td>
          <td>
            <?php if (in_array($__pc['status'], \App\Services\OrderLinePricing::APPROVABLE, true)): ?>
              <?php if ($canManagePricing): ?>
                <a class="btn-sm" href="/orders/<?= (int) $order['id'] ?>/products/<?= (int) $__pl['id'] ?>/price-approval">Review and approve line <?= (int) $__pl['line_no'] ?></a>
              <?php elseif ($canEditProducts && !$__pc['requested']): ?>
                <form method="post" action="/orders/<?= (int) $order['id'] ?>/products/<?= (int) $__pl['id'] ?>/price-approval-request" style="display:inline">
                  <?= Csrf::field() ?>
                  <button type="submit" class="btn-sm">Ask MD to approve line <?= (int) $__pl['line_no'] ?></button>
                </form>
              <?php endif; ?>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </table>
    <?php if ($linePricing['blocking'] !== []): ?>
      <p class="notice notice-error">⛔ The Proforma Invoice cannot be issued until every line is at or above its lowest price, or the MD has approved it. Raise the price, or ask the MD to approve it. Below the minimum price nobody can approve it. A line that needs its piece size is checked once the size is entered.</p>
    <?php endif; ?>
  </div>
  <?php endif; ?>
  <?php // Owner decision D-257 Phase 0B (5 Nov 2026): the quality documents the lines' categories ask for. Natural Stone asks for none, so a stone order shows nothing here. ?>
  <?php if ($__qualityDocs !== []): $__canQuality = $canManageOrders || PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'manage_purchasing'); ?>
  <div class="quality-documents" id="quality-documents">
    <h3>Quality documents <small class="muted">(asked for by the product category)</small></h3>
    <p class="muted small">Each document the category of a line on this order asks for — collect it from the supplier, attach it, and mark it received, then approved once checked. Internal only: never shown to the client.</p>
    <table class="list">
      <tr><th>Category</th><th>Document</th><th>Status</th><th>File</th><th>Last change</th><?php if ($__canQuality): ?><th>Update</th><?php endif; ?></tr>
      <?php foreach ($__qualityDocs as $__qd): ?>
      <tr>
        <td><?= htmlspecialchars($__qd['category_name']) ?></td>
        <td><?= htmlspecialchars($__qd['document_name']) ?><?= $__qd['note'] ? '<br><small class="muted">' . htmlspecialchars((string) $__qd['note']) . '</small>' : '' ?></td>
        <td><span class="badge badge-<?= $__qd['status'] === 'approved' ? 'success' : ($__qd['status'] === 'received' ? 'purple' : 'warning') ?>"><?= htmlspecialchars(\App\Repositories\OrderQualityDocumentRepository::STATUSES[$__qd['status']]) ?></span></td>
        <td><?= $__qd['file_store_id'] !== null ? '<a href="/file-store/' . (int) $__qd['file_store_id'] . '/download">' . htmlspecialchars((string) $__qd['original_filename']) . '</a>' : '<span class="muted">—</span>' ?></td>
        <td><?= $__qd['updated_at'] ? htmlspecialchars((string) $__qd['updated_by_name']) . '<br><small class="muted">' . htmlspecialchars((string) $__qd['updated_at']) . '</small>' : '<span class="muted">—</span>' ?></td>
        <?php if ($__canQuality): ?>
        <td>
          <form method="post" action="/orders/<?= (int) $order['id'] ?>/quality-documents" enctype="multipart/form-data" class="inline-form">
            <?= Csrf::field() ?>
            <input type="hidden" name="category_id" value="<?= (int) $__qd['category_id'] ?>">
            <input type="hidden" name="document_name" value="<?= htmlspecialchars($__qd['document_name']) ?>">
            <label>Status *
              <select name="status" required>
                <?php foreach (\App\Repositories\OrderQualityDocumentRepository::STATUSES as $__k => $__l): ?><option value="<?= $__k ?>" <?= $__k === $__qd['status'] ? 'selected' : '' ?>><?= $__l ?></option><?php endforeach; ?>
              </select>
            </label>
            <label>File<input type="file" name="file" accept=".pdf,.jpg,.jpeg,.png,.docx,.xlsx"<?= $__qd['file_store_id'] === null ? ' data-required-if="status=received" data-required-if-message="Attach the document before marking it received."' : '' ?>></label>
            <label>Note<input type="text" name="note" maxlength="255" value="<?= htmlspecialchars((string) ($__qd['note'] ?? '')) ?>" placeholder="e.g. Heat no. H2311, checked by QA"></label>
            <button type="submit" class="btn-sm btn-success">Save</button>
          </form>
        </td>
        <?php endif; ?>
      </tr>
      <?php endforeach; ?>
    </table>
  </div>
  <?php endif; ?>
  </details>
  <?php include __DIR__ . '/_product_picker_js.php'; ?>

  </div></div><!-- /tab panel -->

  <div id="order-tab-payments" data-page-tab-panel role="tabpanel"><div class="step-sequence">
  <details class="step-card step-card-reference" id="payment-overview">
    <summary><h2>Payment Overview <small class="muted">(reference — every leg, always current)</small></h2></summary>
    <p class="muted small">Every payment leg of this order in one place, whichever step you are on.</p>

    <div class="tabs" data-tabs>
      <div class="tabs-nav" role="tablist">
        <button type="button" class="tab-btn" data-subtab-target="payment-overview-snapshot" aria-selected="true">Snapshot</button>
        <button type="button" class="tab-btn" data-subtab-target="payment-overview-ledger" aria-selected="false">Ledger</button>
        <button type="button" class="tab-btn" data-subtab-target="payment-overview-full-status" aria-selected="false">Full Status</button>
      </div>

      <div class="tab-panel" id="payment-overview-snapshot" data-tab-panel>
        <h3>Snapshot</h3>
      <div class="kv-grid">
        <?php foreach ($paymentLegs as $leg): ?>
        <div>
          <span class="k"><?= htmlspecialchars($leg['label']) ?></span>
          <span class="v">
            <?php if ($leg['amount'] === null && $leg['received_at'] === null): ?>
              Not applicable / not yet recorded
            <?php elseif ($canViewPaymentAmounts): ?>
              <?= $leg['amount'] !== null ? number_format((float) $leg['amount'], 2) . ' ' . htmlspecialchars($order['currency_code'] ?? '') : '—' ?>
              — <?= $leg['cleared_at'] !== null ? 'Cleared' : ($leg['received_at'] !== null ? 'Received, pending clearance' : 'Not yet received') ?>
            <?php else: ?>
              <?= $leg['cleared_at'] !== null ? 'Cleared' : ($leg['received_at'] !== null ? 'Received, pending clearance' : 'Not yet received') ?>
            <?php endif; ?>
          </span>
        </div>
        <?php endforeach; ?>
      </div>
      <?php if (!$canViewPaymentAmounts): ?>
      <p class="muted small">Amounts are only shown to Accounts/Logistics/Export staff who can manage or close this order.</p>
      <?php endif; ?>
      </div>

      <div class="tab-panel" id="payment-overview-ledger" data-tab-panel>
        <h3>Ledger</h3>
      <p class="muted">A single, read-only history of every money event recorded against this order<?= $ledgerTotals !== null ? ' — received from the buyer, paid to the supplier, every expense and any export benefit' : '' ?>. Nothing here can be edited; use the forms in each step to record new events.</p>
      <?php if (empty($ledgerEvents)): ?>
      <p class="muted small">No payment events recorded yet.</p>
      <?php else: ?>
      <?php $__showAmounts = $canViewPaymentAmounts || $ledgerTotals !== null; ?>
      <div class="table-scroll" style="overflow-x:auto;">
      <table class="list ledger-table">
        <tr><th>Date</th><th>Event</th><?php if ($__showAmounts): ?><th>Amount</th><?php endif; ?><?php if ($ledgerTotals !== null): ?><th>In (&#8377;)</th><th>Out (&#8377;)</th><?php endif; ?><th>Source</th></tr>
        <?php foreach ($ledgerEvents as $ev): ?>
        <tr class="ledger-<?= htmlspecialchars($ev['direction']) ?>">
          <td><?= htmlspecialchars(substr((string) $ev['date'], 0, 10)) ?></td>
          <td><?= htmlspecialchars($ev['event']) ?><?php if ($ledgerTotals !== null && $ev['rate'] !== null): ?><br><span class="muted small">at &#8377;<?= \App\Helpers\MoneyFormat::indian((float) $ev['rate'], 4) ?> per <?= htmlspecialchars($ev['currency']) ?><?= $ev['inr_basis'] === 'actual' ? ' — INR actual recorded' : '' ?></span><?php endif; ?></td>
          <?php if ($__showAmounts): ?>
          <td><?= $ev['amount'] !== null ? number_format((float) $ev['amount'], 2) . ' ' . htmlspecialchars($ev['currency']) : '—' ?></td>
          <?php endif; ?>
          <?php if ($ledgerTotals !== null): ?>
          <td><?= $ev['direction'] === 'in' && $ev['inr'] !== null ? \App\Helpers\MoneyFormat::indian((float) $ev['inr'], 2) : ($ev['direction'] === 'in' ? '<span class="muted small">no rate</span>' : '') ?></td>
          <td><?= $ev['direction'] === 'out' ? \App\Helpers\MoneyFormat::indian((float) $ev['inr'], 2) : '' ?></td>
          <?php endif; ?>
          <td><?= htmlspecialchars($ev['source']) ?></td>
        </tr>
        <?php endforeach; ?>
      </table>
      </div>
      <?php endif; ?>
      <?php if ($ledgerTotals !== null): ?>
      <div class="kv-grid ledger-totals">
        <div><span class="k">Received from buyer</span><span class="v"><?= number_format($ledgerTotals['buyer_foreign'], 2) ?> <?= htmlspecialchars($order['currency_code'] ?? '') ?> = &#8377;<?= \App\Helpers\MoneyFormat::indian($ledgerTotals['buyer_inr'], 2) ?></span></div>
        <div><span class="k">Export benefits received</span><span class="v">&#8377;<?= \App\Helpers\MoneyFormat::indian($ledgerTotals['benefits_inr'], 2) ?></span></div>
        <div><span class="k">Paid to supplier</span><span class="v">&#8377;<?= \App\Helpers\MoneyFormat::indian($ledgerTotals['supplier_inr'], 2) ?></span></div>
        <div><span class="k">Paid to logistics partners</span><span class="v">&#8377;<?= \App\Helpers\MoneyFormat::indian($ledgerTotals['logistics_inr'], 2) ?></span></div>
        <div><span class="k">Expenses</span><span class="v">&#8377;<?= \App\Helpers\MoneyFormat::indian($ledgerTotals['expenses_inr'], 2) ?></span></div>
        <div class="full"><span class="k">Net so far</span><span class="v"><strong>&#8377;<?= \App\Helpers\MoneyFormat::indian($ledgerTotals['net_inr'], 2) ?></strong></span></div>
      </div>
      <p class="muted small">INR uses each remittance's INR actual when recorded, otherwise the exchange rate recorded with it<?= $ledgerTotals['buyer_without_rate'] > 0 ? ' — ' . (int) $ledgerTotals['buyer_without_rate'] . ' remittance(s) have no rate yet and are left out of the INR totals' : '' ?>. Shown only to staff with the Order Financials permission.</p>
      <?php endif; ?>
      </div>

      <div class="tab-panel" id="payment-overview-full-status" data-tab-panel>
        <h3>Full Status</h3>
      <?php if ($payment): ?>
      <div class="kv-grid">
        <div><span class="k">Advance Amount</span><span class="v"><?php if (!$canViewPaymentAmounts): ?>Only shown to Accounts/Logistics/Export staff<?php else: ?><?= $payment['advance_amount'] !== null ? number_format((float) $payment['advance_amount'], 2) . ' ' . htmlspecialchars($order['currency_code'] ?? '') : '—' ?><?php endif; ?></span></div>
        <div><span class="k">Advance T/T Received</span><span class="v"><?= htmlspecialchars($payment['advance_remittance_received_at'] ?? '—') ?></span></div>
        <div><span class="k">Advance Cleared</span><span class="v"><?= htmlspecialchars($payment['advance_cleared_at'] ?? '—') ?></span></div>
        <div><span class="k">Balance Amount</span><span class="v"><?php if (!$canViewPaymentAmounts): ?>Only shown to Accounts/Logistics/Export staff<?php else: ?><?= $payment['balance_amount'] !== null ? number_format((float) $payment['balance_amount'], 2) . ' ' . htmlspecialchars($order['currency_code'] ?? '') : '—' ?><?php endif; ?></span></div>
        <div><span class="k">Balance Due</span><span class="v"><?= htmlspecialchars($payment['balance_due_date'] ?? (\App\Services\BalanceDueService::dueAfterBl($order) ? 'set when the scanned BL is sent to the buyer (Step 11b)' : 'event-triggered')) ?></span></div>
        <div><span class="k">Balance T/T Received</span><span class="v"><?= htmlspecialchars($payment['balance_remittance_received_at'] ?? '—') ?></span></div>
        <div><span class="k">Balance Cleared</span><span class="v"><?= htmlspecialchars($payment['balance_cleared_at'] ?? '—') ?></span></div>
        <?php if ($payment['freight_amount'] !== null || $payment['freight_remittance_received_at'] !== null): ?>
        <div><span class="k">Freight Amount</span><span class="v"><?php if (!$canViewPaymentAmounts): ?>Only shown to Accounts/Logistics/Export staff<?php else: ?><?= $payment['freight_amount'] !== null ? number_format((float) $payment['freight_amount'], 2) . ' ' . htmlspecialchars($order['currency_code'] ?? '') : '—' ?><?php endif; ?></span></div>
        <div><span class="k">Freight Cleared</span><span class="v"><?= htmlspecialchars($payment['freight_cleared_at'] ?? '—') ?></span></div>
        <?php endif; ?>
        <?php if ($canViewPaymentAmounts || $ledgerTotals !== null): ?>
        <?php foreach (['advance' => 'Advance', 'freight' => 'Freight', 'balance' => 'Balance'] as $__leg => $__label): ?>
        <?php if ($payment[$__leg . '_exchange_rate'] !== null): ?>
        <div><span class="k"><?= $__label ?> Exchange Rate</span><span class="v">&#8377;<?= \App\Helpers\MoneyFormat::indian((float) $payment[$__leg . '_exchange_rate'], 4) ?> per <?= htmlspecialchars($order['currency_code'] ?? '') ?></span></div>
        <?php endif; ?>
        <?php endforeach; ?>
        <?php endif; ?>
        <?php if ($ledgerTotals !== null): ?>
        <div><span class="k">Supplier Advance Paid</span><span class="v"><?= !empty($supplierPo['advance_paid_at']) ? '&#8377;' . \App\Helpers\MoneyFormat::indian((float) ($supplierPo['advance_paid_amount_inr'] ?? $supplierPo['advance_amount_inr'] ?? 0), 2) . ' on ' . htmlspecialchars((string) $supplierPo['advance_paid_at']) : '—' ?></span></div>
        <div><span class="k">Supplier Balance Paid</span><span class="v"><?= !empty($supplierPo['balance_paid_at']) ? '&#8377;' . \App\Helpers\MoneyFormat::indian((float) ($supplierPo['balance_paid_amount_inr'] ?? $supplierPo['balance_amount_inr'] ?? 0), 2) . ' on ' . htmlspecialchars((string) $supplierPo['balance_paid_at']) : '—' ?></span></div>
        <div><span class="k">Expenses Recorded</span><span class="v">&#8377;<?= \App\Helpers\MoneyFormat::indian($ledgerTotals['expenses_inr'], 2) ?></span></div>
        <div><span class="k">Net So Far</span><span class="v">&#8377;<?= \App\Helpers\MoneyFormat::indian($ledgerTotals['net_inr'], 2) ?></span></div>
        <?php endif; ?>
      </div>
      <?php endif; ?>
      <p class="muted small">Advance (or LC) is recorded from Step 5 above; Freight and Balance are recorded from their own steps below.</p>

      <?php if (!empty($clientPaymentReports)): ?>
        <h3 style="margin-top:16px">Client-Reported Payments</h3>
        <p class="muted small">Purely informational — the client submitted these themselves. Always verify against the actual bank statement before recording a payment above.</p>
        <table class="list">
          <tr><th>Payment</th><th>Transaction ID / UTR</th><th>Amount</th><th>Date</th><th>Bank / Payer Details</th><th>Attachment</th><th>Reported</th><th>Status</th><th></th></tr>
          <?php foreach ($clientPaymentReports as $r): ?>
          <tr>
            <td><?= htmlspecialchars(ucfirst($r['payment_type'])) ?></td>
            <td><?= htmlspecialchars($r['transaction_ref']) ?></td>
            <td><?= $canViewPaymentAmounts ? ($r['amount'] !== null ? number_format((float) $r['amount'], 2) . ' ' . htmlspecialchars($order['currency_code'] ?? '') : '—') : '—' ?></td>
            <td><?= htmlspecialchars($r['payment_date'] ?? '—') ?></td>
            <td><?= htmlspecialchars($r['payer_bank_details'] ?? '—') ?></td>
            <td>
              <?php if (!empty($r['screenshot_file_id']) && !\App\Services\MoneyVisibility::canSeeFile((int) $r['screenshot_file_id'])): // QA R7-N06: no link that would answer 403 ?>
                <span class="muted small">Screenshot received</span>
              <?php elseif (!empty($r['screenshot_file_id'])): ?>
                <?php $screenshotUrl = '/file-store/' . (int) $r['screenshot_file_id'] . '/download'; ?>
                <?php if (str_starts_with((string) $r['screenshot_mime_type'], 'image/')): ?>
                  <a href="<?= $screenshotUrl ?>" target="_blank"><img src="<?= $screenshotUrl ?>" alt="Payment screenshot" class="asset-preview" style="max-height:60px;"></a>
                <?php else: ?>
                  <a href="<?= $screenshotUrl ?>" target="_blank">View attachment</a>
                <?php endif; ?>
              <?php else: ?>
                <span class="muted small">—</span>
              <?php endif; ?>
            </td>
            <td><?= htmlspecialchars(Dates::human($r['reported_at'])) ?></td>
            <td><?= $r['status'] === 'reviewed' ? 'Reviewed by ' . htmlspecialchars($r['reviewed_by_name'] ?? '—') : 'New' ?></td>
            <td>
              <?php if ($r['status'] !== 'reviewed'): ?>
              <form method="post" action="/orders/<?= (int) $order['id'] ?>/payment-reports/<?= (int) $r['id'] ?>/reviewed">
                <?= Csrf::field() ?>
                <button type="submit" class="btn-sm">Mark Reviewed</button>
              </form>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
        </table>
      <?php endif; ?>
      </div>
    </div>

    <?php // Owner decision D-215 (5a): the order's own payment schedule — advance, the milestones in between (each its own payment: remittance with bank ref, cleared, Zoho), balance. ?>
    <?php if ($sees['selling']): ?>
    <?php
      $__ms = \App\Repositories\PaymentMilestoneRepository::forOrder((int) $order['id']);
      $__msFob = \App\Repositories\OrderProductRepository::totalFobValue((int) $order['id']);
      $__msAdvPct = (float) $order['advance_pct'];
      $__msTotalPct = array_sum(array_map(static fn (array $m): float => (float) $m['pct'], $__ms));
      $__msFixed = !empty($payment['advance_cleared_at']) || !empty($lcConfirmed) || \App\Repositories\PaymentMilestoneRepository::anyMoneyRecorded((int) $order['id']); // QA batch 2 (ORD-06): an LC order fixes its schedule when the LC is confirmed
      $__msPct = static fn (float $v): string => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
      $__msLegStatus = static fn (string $leg): string => !empty($payment[$leg . '_cleared_at']) ? 'Cleared' : (!empty($payment[$leg . '_remittance_received_at']) ? 'Received — not yet cleared' : 'Due');
      $__msAdvAmount = round($__msFob * $__msAdvPct / 100, 2);
      $__msMidAmount = array_sum(array_map(static fn (array $m): float => round($__msFob * (float) $m['pct'] / 100, 2), $__ms));
    ?>
    <div class="payment-schedule" id="payment-schedule">
      <h3>Payment schedule</h3>
      <p class="muted small">The advance is the first step and the balance the last. Steps in between (milestones) are paid and tracked on their own: record the remittance with its bank reference, clear it once the bank confirms, and the revenue sync sends it to Zoho Books.</p>
      <table class="data-table">
        <tr><th>Step</th><th>Share of FOB</th><th>When</th><th>Amount (<?= htmlspecialchars((string) $order['currency_code']) ?>)</th><th>Status</th></tr>
        <tr><td>1 · Advance</td><td><?= $__msPct($__msAdvPct) ?>%</td><td><?= htmlspecialchars((string) ($order['advance_trigger_text'] ?? '')) ?></td><td><?= number_format($__msAdvAmount, 2) ?></td><td><?= $__msLegStatus('advance') ?></td></tr>
        <?php foreach ($__ms as $__m): ?>
        <tr class="milestone-row">
          <td><?= (int) $__m['seq'] ?> · Milestone</td>
          <td><?= $__msPct((float) $__m['pct']) ?>%</td>
          <td><?= htmlspecialchars((string) $__m['due_text']) ?></td>
          <td><?= number_format(round($__msFob * (float) $__m['pct'] / 100, 2), 2) ?></td>
          <td>
            <?php if ($__m['received_amount'] === null): ?>Due
            <?php else: ?>Received <?= number_format((float) $__m['received_amount'], 2) ?> on <?= htmlspecialchars(Dates::human((string) $__m['received_on'])) ?> · bank ref <?= htmlspecialchars((string) $__m['bank_reference']) ?><?= $__m['cleared_on'] !== null ? ' · Cleared ' . htmlspecialchars(Dates::human((string) $__m['cleared_on'])) : ' — not yet cleared' ?><?= $__m['zoho_reference'] !== null ? ' · In Zoho Books' : '' ?>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
        <tr><td><?= count($__ms) + 2 ?> · Balance</td><td><?= $__msPct(100 - $__msAdvPct - $__msTotalPct) ?>%</td><td><?= htmlspecialchars(\App\Services\DocumentDataAssembler::balanceTriggerSentence($order['balance_trigger_option'] ?? null, isset($order['balance_days']) ? (int) $order['balance_days'] : null, $order['balance_trigger_wording'] ?? null)) ?></td><td><?= number_format(round($__msFob - $__msAdvAmount - $__msMidAmount, 2), 2) ?></td><td><?= $__msLegStatus('balance') ?></td></tr>
      </table>

      <?php foreach ($__ms as $__m): ?>
        <?php $renderReceipts('milestone', $__m); ?>
        <?php if ($__m['received_amount'] === null && $canManagePayments): ?>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/payment/milestones/<?= (int) $__m['id'] ?>" class="inline-form milestone-record">
          <?= Csrf::field() ?>
          <strong>Milestone <?= (int) $__m['seq'] ?> received</strong>
          <label>Amount received (<?= htmlspecialchars((string) $order['currency_code']) ?>) *<input type="number" name="amount" data-remit-amount step="0.01" min="0.01" max="<?= $__msFob > 0 ? number_format($__msFob, 2, '.', '') : '999999999999.99' ?>" required value="<?= number_format(round($__msFob * (float) $__m['pct'] / 100, 2), 2, '.', '') ?>" placeholder="e.g. 1500.00"></label>
          <?php $ri = ['prefix' => '', 'currency' => (string) ($order['currency_code'] ?? '')]; require __DIR__ . '/_remittance_inr.php'; ?>
          <label>Bank reference (UTR / SWIFT) *<input type="text" name="bank_reference" minlength="4" maxlength="100" required placeholder="e.g. HDFCN26304123456"></label>
          <label>Received on *<input type="date" name="received_on" required value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>"></label>
          <label>Note <small class="muted">(added to the description)</small><input type="text" name="staff_note" maxlength="255" placeholder="Optional note"></label>
          <?php $rd = ['label' => 'Milestone ' . (int) $__m['seq'], 'due' => round($__msFob * (float) $__m['pct'] / 100, 2), 'so_far' => 0.0, 'currency' => (string) ($order['currency_code'] ?? ''), 'max_pct' => \App\Services\RemittanceDifference::maxBankChargesPct()]; require __DIR__ . '/_remittance_difference.php'; ?>
          <button type="submit" class="btn-sm">Record Milestone <?= (int) $__m['seq'] ?> Remittance</button>
        </form>
        <?php elseif ($__m['received_amount'] !== null && $__m['cleared_on'] === null && $canClearPayments): ?>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/payment/milestones/<?= (int) $__m['id'] ?>/clear" class="inline-form milestone-clear">
          <?= Csrf::field() ?>
          <label>Milestone <?= (int) $__m['seq'] ?> cleared on *<input type="date" name="cleared_on" required value="<?= date('Y-m-d') ?>" min="<?= htmlspecialchars((string) $__m['received_on']) ?>" max="<?= date('Y-m-d') ?>"></label>
          <?= $shortReasonField('milestone', $__m) ?>
          <button type="submit" class="btn-sm">Mark Milestone <?= (int) $__m['seq'] ?> Cleared</button>
        </form>
        <?php endif; ?>
      <?php endforeach; ?>

      <?php if ($canManageOrders && !$__msFixed && !$isLockedOrder): ?>
      <details class="milestone-edit">
        <summary>Change the schedule (milestones between the advance and the balance)</summary>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/payment-schedule">
          <?= Csrf::field() ?>
          <details class="how-it-works" data-step-note><summary>How it works</summary><p class="muted small">Up to <?= \App\Repositories\PaymentMilestoneRepository::MAX_STEPS ?> milestones. Each is a share of the FOB value and says when it is due, e.g. "on shipment — within 3 Calendar Days of receiving the scanned Bill of Lading". The balance is what is left after the advance (<?= $__msPct($__msAdvPct) ?>%) and the milestones. Leave every row empty for plain advance and balance.</p></details>
          <?php for ($__i = 0; $__i < \App\Repositories\PaymentMilestoneRepository::MAX_STEPS; $__i++): $__row = $__ms[$__i] ?? null; ?>
          <div class="milestone-edit-row">
            <label>Milestone <?= $__i + 2 ?> %<input type="number" name="milestone_pct[]" step="0.01" min="0.01" max="99" value="<?= $__row !== null ? $__msPct((float) $__row['pct']) : '' ?>" placeholder="e.g. 20"></label>
            <label>When it is due<input type="text" name="milestone_due[]" minlength="5" maxlength="200" value="<?= htmlspecialchars((string) ($__row['due_text'] ?? '')) ?>" placeholder="e.g. on inspection"></label>
          </div>
          <?php endfor; ?>
          <button type="submit" class="btn-sm">Save Payment Schedule</button>
        </form>
      </details>
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </details>

  </div></div><!-- /tab panel -->

  <div id="order-tab-documents" data-page-tab-panel role="tabpanel"><div class="step-sequence">
  <?php // Owner decision (2026-10-26): opens by itself only when a document is waiting on someone; otherwise a slim bar with the count. ?>
  <?php $__docStatusBadge = static fn (string $st): string => \App\Services\OrderTabsView::statusBadge($st); ?>
  <details class="step-card step-card-reference" id="document-review-approval"<?= $docPendingActions ? ' open' : '' ?>>
    <summary><h2>Document Review &amp; Approval <small class="muted">(reference &mdash; every document, every step)</small><?php if ($docPendingActions): ?> <span class="nav-badge doc-pending-badge"><?= count($docPendingActions) ?> need<?= count($docPendingActions) === 1 ? 's' : '' ?> action</span><?php elseif ($visibleDocuments ?? $documents): ?> <span class="phase-pill"><?= count($visibleDocuments ?? $documents) ?> document<?= count($visibleDocuments ?? $documents) === 1 ? '' : 's' ?></span><?php endif; ?></h2></summary>
    <?php if ($docPendingActions): ?>
    <div class="review-banner warn doc-pending-actions">
      <div><strong>Waiting on someone — don't move on without these:</strong>
        <ul style="margin:4px 0 0 18px;padding:0;">
          <?php foreach ($docPendingActions as $__item): ?><li><?= $__item ?></li><?php endforeach; ?>
        </ul>
      </div>
    </div>
    <?php endif; ?>
    <h3 style="font-size:0.95em;">All Documents</h3>
    <table class="list">
      <tr><th>Type</th><th>Reference</th><th>Rev. (internal / client-facing)</th><th>Generated</th><th>Status</th><th>Download</th><th></th></tr>
      <?php foreach ($visibleDocuments as $d): ?>
      <tr>
        <td><?= htmlspecialchars($d['document_type_code']) ?></td>
        <td><?= htmlspecialchars($d['document_reference'] ?? '—') ?></td>
        <td><?= (int) $d['revision_number'] ?><?php if ($d['client_revision_number'] !== null): ?> <span class="muted small">(client: <?= (int) $d['client_revision_number'] ?>)</span><?php endif; ?></td>
        <td><?= htmlspecialchars($d['generated_at']) ?></td>
        <td>
          <?php if ($d['status'] === 'superseded'): ?>
          <span class="badge badge-danger" title="A newer revision of this document was approved — this copy is no longer valid and is watermarked INVALID DOCUMENT.">INVALID — SUPERSEDED</span>
          <?php else: ?>
          <?= $__docStatusBadge((string) $d['status']) ?>
          <?php endif; ?>
          <?php if (!empty($d['drift_flagged_at'])): ?>
            <br><span class="badge badge-sensitive" title="<?= htmlspecialchars($d['drift_flagged_reason'] ?? '') ?>">&#9888; DATA MAY BE STALE</span>
          <?php endif; ?>
        </td>
        <td>
          <?php if ($d['pdf_file_id'] && $canDownloadPdf && \App\Services\MoneyVisibility::canSeeDocument((string) $d['document_type_code'])): ?><a href="/documents/<?= (int) $d['id'] ?>/download?format=pdf">PDF</a><?php endif; ?>
          <?php if ($d['docx_file_id'] && $canDownloadPdf && \App\Services\MoneyVisibility::canSeeDocument((string) $d['document_type_code'])): ?> · <a href="/documents/<?= (int) $d['id'] ?>/download?format=docx">DOCX (internal)</a><?php endif; ?>
        </td>
        <td>
          <?php if ($d['status'] === 'draft'): ?>
          <?php if ($canGenerateDocuments): // QA Round 5, R5-20 ?>
          <form method="post" action="/orders/<?= (int) $order['id'] ?>/documents/<?= (int) $d['id'] ?>/delete" onsubmit="return confirmDeleteDraft(this);">
            <?= Csrf::field() ?>
            <input type="hidden" name="reason" class="delete-draft-reason">
            <button type="button" class="btn-sm btn-danger" onclick="promptDeleteDraft(this)">Delete Draft</button>
          </form>
          <?php endif; ?>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (empty($visibleDocuments)): ?>
      <tr><td colspan="7" class="muted">No documents generated yet.</td></tr>
      <?php endif; ?>
    </table>
    <p class="muted small" style="margin-top:12px;" data-additional-docs-note>Free-form additional files (not one of the fixed document types above) are attached in the Steps tab, at <a href="#step-additional-documents">Step 14 &middot; Additional Documents</a>.</p>
    <script>
      function promptDeleteDraft(btn) {
        var form = btn.closest('form');
        var reason = promptForReason('Why is this draft document being deleted? (required, at least 10 characters — recorded in the audit log)');
        if (!reason) { return; }
        form.querySelector('.delete-draft-reason').value = reason.trim();
        form.requestSubmit ? form.requestSubmit() : form.submit();
      }
      function confirmDeleteDraft(form) {
        var reason = form.querySelector('.delete-draft-reason').value;
        if (!reason) { return false; }
        return confirm('Delete this draft document? This cannot be undone.');
      }
      // External QA report L-18: removing an additional document took no
      // reason at all — same prompt()-for-reason pattern as
      // promptDeleteDraft() above.
      function promptRemoveAdditionalDocument(btn) {
        var form = btn.closest('form');
        var reason = promptForReason('Why is this document being removed? (required, at least 10 characters — recorded in the audit log)');
        if (!reason) { return; }
        form.querySelector('.remove-additional-document-reason').value = reason.trim();
        form.requestSubmit ? form.requestSubmit() : form.submit();
      }
      function confirmRemoveAdditionalDocument(form) {
        var reason = form.querySelector('.remove-additional-document-reason').value;
        if (!reason) { return false; }
        return confirm('Remove this document? The file itself is never deleted from disk.');
      }
    </script>

    <h3 style="font-size:0.95em; margin-top:18px;">Review &amp; Approval</h3>
    <details class="how-it-works" data-step-note><summary>How it works</summary><p class="muted">A document generated above starts life <strong>draft</strong> with the DRAFT watermark. Assign at least one reviewer to move it to review; once every assigned reviewer approves (minimum required per document type), it's re-watermarked as final and can be sent to the buyer. The buyer only ever receives that final watermarked PDF — never the internal DOCX, never an unwatermarked copy.</p></details>
    <?php foreach ($documents as $d):
      $reviews = $reviewsByDocument[(int) $d['id']] ?? [];
      $crossVerifications = $crossVerificationsByDocument[(int) $d['id']] ?? [];
      $myPendingReview = null;
      $anyRejected = false;
      foreach ($reviews as $r) {
          if ((int) $r['reviewer_id'] === (int) $currentUser['id'] && $r['status'] === 'pending') {
              $myPendingReview = $r;
          }
          if ($r['status'] === 'rejected') {
              $anyRejected = true;
          }
      }
      // Drives Step 2's banner/number styling — the whole point being that
      // a generating team member can never lose track of an unreviewed
      // document: it stays visibly flagged until a reviewer is assigned,
      // then shows exactly who has it and what they decided.
      if ($d['status'] === 'superseded') {
          // Point 1 (2026-10-01): a newer revision of this (order, type)
          // was approved after this one — this copy is now invalid
          // regardless of what its old reviews say, and must never be
          // offered a "Send to Buyer" action below.
          $reviewState = 'superseded';
      } elseif (empty($reviews) && in_array((string) $d['document_type_code'], \App\Services\ReviewWorkflowService::NO_REVIEW_TYPES, true)) {
          $reviewState = 'internal'; // D-449: the CAFIN needs no review (test run 3 Dec 2026: no "Not sent for review" warning)
      } elseif ($d['status'] === 'approved' || $d['status'] === 'sent') {
          // App audit 5 Dec 2026 (mockup a03): an approved (or sent) document is shown as approved even when no
          // reviewer row exists (e.g. approved before reviews were recorded), never also "Not sent for review".
          // Display only: who may approve, and when, is unchanged.
          $reviewState = 'approved';
      } elseif (empty($reviews)) {
          $reviewState = 'not_sent';
      } elseif ($anyRejected && $d['status'] === 'draft') {
          $reviewState = 'rejected';
      } elseif ($d['status'] === 'approved' || $d['status'] === 'sent') {
          $reviewState = 'approved';
      } else {
          $reviewState = 'under_review';
      }
      // 90-item backlog #12: "Send to Buyer" must apply to every document
      // type, generically — driven by document_types.category rather than
      // a hardcoded per-type list, so a type added later (or any existing
      // internal/procurement type not yet on a hand-maintained exclusion
      // list) is correctly included/excluded without a code change here.
      $sendApplies = ($d['document_type_category'] ?? null) === 'customer_facing';
      $emailLogs = $emailLogByDocument[(int) $d['id']] ?? [];
      $hasPendingSend = false;
      foreach ($emailLogs as $log) {
          if ($log['status'] === 'pending_approval' || $log['status'] === 'approved') {
              $hasPendingSend = true;
          }
      }
    ?>
      <details>
        <summary>
          <?= htmlspecialchars($d['document_type_code']) ?> <?= htmlspecialchars($d['document_reference'] ?? '—') ?> Rev.<?= (int) $d['revision_number'] ?>
          <?php if ($reviewState === 'superseded'): ?><span class="review-pill bad">⚠ INVALID — superseded by a newer revision</span>
          <?php elseif ($reviewState === 'not_sent'): ?><span class="review-pill warn">⚠ Not sent for review</span>
          <?php elseif ($reviewState === 'internal'): ?><span class="review-pill info">Internal — no review needed</span>
          <?php elseif ($reviewState === 'under_review'): ?><span class="review-pill info">Under review</span>
          <?php elseif ($reviewState === 'rejected'): ?><span class="review-pill bad">Rejected — back to draft</span>
          <?php elseif ($reviewState === 'approved'): ?><span class="review-pill good">✓ Approved</span>
          <?php endif; ?>
        </summary>

        <div class="review-steps">
          <!-- Step 1: Assign Reviewers -->
          <div class="review-step">
            <div class="review-step-num <?= empty($reviews) && !in_array($reviewState, ['internal', 'approved'], true) ? 'is-warn' : 'is-done' ?>">1</div>
            <div class="review-step-body">
              <h3>Assign Reviewers<?php if (!empty($reviews)): ?><span class="review-pill info">Assigned</span><?php endif; ?></h3>
              <?php if (empty($reviews)): ?>
                <?php if (in_array($d['document_type_code'], \App\Services\ReviewWorkflowService::NO_REVIEW_TYPES, true)): // D-449 ?><p class="muted small" data-no-review>Internal document — it never goes to the client and needs no review.</p><?php elseif ($canApproveDocuments): // QA Round 5, R5-20 ?>
                <form method="post" action="/documents/<?= (int) $d['id'] ?>/reviewers">
                  <?= Csrf::field() ?>
                  <label>Assign reviewer(s) * (minimum required: <?= (int) ($d['min_reviewers_default'] ?? 1) ?>)
                    <select name="reviewer_ids[]" multiple size="4" required style="min-width:220px">
                      <?php foreach ($activeUsers as $u): ?>
                        <?php // QA Round 8, R8-N06: the generator only when the self-approval rules allow them. ?>
                        <?php $__isGen = ($d['generated_by'] ?? null) !== null && (int) $d['generated_by'] === (int) $u['id']; if ($__isGen && empty($d['generator_may_self_review'])) { continue; } ?>
                        <option value="<?= (int) $u['id'] ?>"><?= htmlspecialchars(\App\Services\OrderTabsView::personLabel((string) $u['name'], $u['role_name'] ?? null)) ?><?= $__isGen ? ' (generated it — self-review)' : '' ?></option>
                      <?php endforeach; ?>
                    </select>
                  </label>
                  <button type="submit" class="btn-sm">Assign Reviewers</button>
                </form>
                <?php endif; ?>
              <?php else: ?>
                <table class="list">
                  <tr><th>Reviewer</th><th>Status</th><th>Comments</th><th>Reviewed</th></tr>
                  <?php foreach ($reviews as $r): ?>
                    <tr>
                      <td><?= htmlspecialchars($r['reviewer_name']) ?><?php if (($d['generated_by'] ?? null) !== null && (int) $d['generated_by'] === (int) $r['reviewer_id']): ?> <span class="badge badge-pending" title="Allowed by Admin → Self-approval rules">self-review</span><?php endif; ?></td>
                      <td><?= $__docStatusBadge((string) $r['status']) ?></td>
                      <td><?= htmlspecialchars($r['comments'] ?? '') ?></td>
                      <td><?= htmlspecialchars($r['reviewed_at'] ?? '—') ?></td>
                    </tr>
                  <?php endforeach; ?>
                </table>
              <?php endif; ?>
            </div>
          </div>

          <!-- Step 2: Approval Status -->
          <div class="review-step">
            <div class="review-step-num <?= $reviewState === 'approved' ? 'is-done' : ($reviewState === 'rejected' ? 'is-bad' : ($reviewState === 'not_sent' ? 'is-warn' : '')) ?>">2</div>
            <div class="review-step-body">
              <h3>Approval Status</h3>
              <?php if ($reviewState === 'superseded'): ?>
                <div class="review-banner bad">✕ <span><strong>INVALID — superseded.</strong> A newer revision of this document was approved after this one, so this copy no longer counts as valid and has been re-watermarked INVALID DOCUMENT — SUPERSEDED. It can no longer be sent to the buyer; use the latest revision instead.</span></div>
              <?php elseif ($reviewState === 'internal'): ?>
                <div class="review-banner info">ℹ <span><strong>No review needed.</strong> The CAFIN is an internal document — it never goes to the client.</span></div>
              <?php elseif ($reviewState === 'not_sent'): ?>
                <div class="review-banner warn">⚠ <span><strong>Not yet sent for review.</strong> This document cannot be finalized or sent to the buyer until at least one reviewer is assigned above. Assign one now, before moving on to your next task.</span></div>
              <?php elseif ($reviewState === 'under_review'): ?>
                <div class="review-banner info">◔ <span><strong>Under review<?php $pendingNames = array_map(fn($r) => $r['reviewer_name'], array_filter($reviews, fn($r) => $r['status'] === 'pending')); if ($pendingNames): ?> — with <?= htmlspecialchars(implode(', ', $pendingNames)) ?><?php endif; ?>.</strong> If this sits too long, follow up with them directly.</span></div>
              <?php elseif ($reviewState === 'rejected'): ?>
                <div class="review-banner bad">✕ <span><strong>Rejected — back to draft.</strong> Fix the issue raised and regenerate this document.</span></div>
              <?php elseif ($reviewState === 'approved'): ?>
                <div class="review-banner good">✓ <span><strong>Approved.</strong> The FINAL watermarked PDF has been generated — clear to proceed to Send to Buyer below.</span></div>
              <?php endif; ?>

              <?php if ($myPendingReview): ?>
                <form method="post" action="/reviews/<?= (int) $myPendingReview['id'] ?>/approve" style="display:inline">
                  <?= Csrf::field() ?>
                  <input type="text" name="comments" placeholder="Comments (optional)" aria-label="Comments">
                  <button type="submit" class="btn-sm btn-success">Approve</button>
                </form>
                <form method="post" action="/reviews/<?= (int) $myPendingReview['id'] ?>/reject" style="display:inline" onsubmit="return confirm('Reject this document? It goes back for rework.');">
                  <?= Csrf::field() ?>
                  <input type="text" name="comments" placeholder="Reason (mandatory)" required aria-label="Reason">
                  <button type="submit" class="btn-sm btn-danger">Reject</button>
                </form>
              <?php endif; ?>

              <?php if ($canCrossVerifyDocuments): // QA Round 5, R5-20 ?>
              <form method="post" action="/documents/<?= (int) $d['id'] ?>/cross-verify" style="margin-top:6px">
                <?= Csrf::field() ?>
                <select name="result" required aria-label="Result">
                  <option value="">Choose…</option>
                  <option value="pass">Cross-verify: Pass</option>
                  <option value="fail">Cross-verify: Fail</option>
                </select>
                <input type="text" name="comments" placeholder="Comments (optional)" aria-label="Comments">
                <button type="submit" class="btn-sm">Record Cross-Verification</button>
              </form>
              <?php endif; ?>
              <?php if (!empty($crossVerifications)): ?>
                <p class="muted small">
                  <?php foreach ($crossVerifications as $cv): ?>
                    <?= htmlspecialchars($cv['verified_by_name']) ?>: <?= htmlspecialchars($cv['result']) ?> (<?= htmlspecialchars($cv['verified_at']) ?>)<br>
                  <?php endforeach; ?>
                </p>
              <?php endif; ?>
            </div>
          </div>

          <!-- Step 3: Send to Buyer -->
          <?php if ($sendApplies): ?>
          <div class="review-step">
            <div class="review-step-num <?= $d['status'] === 'sent' ? 'is-done' : '' ?>">3</div>
            <div class="review-step-body">
              <h3>Send to Buyer</h3>
              <?php if (!empty($emailLogs)): ?>
                <table class="list" style="margin-top:6px">
                  <tr><th>Sent To</th><th>Status</th><th>Requested</th><th>Detail</th></tr>
                  <?php foreach ($emailLogs as $log): ?>
                    <tr>
                      <td><?= htmlspecialchars($log['recipient_email']) ?></td>
                      <td><?= htmlspecialchars(\App\Services\OrderTabsView::statusWord((string) $log['status'])) ?></td>
                      <td><?= htmlspecialchars($log['created_at']) ?></td>
                      <td>
                        <?php
                          $canCancelThis = $currentUser && (PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'approve_email_send') || (int) $log['requested_by'] === (int) $currentUser['id']);
                        ?>
                        <?php if ($log['status'] === 'sent'): ?>
                          Sent <?= htmlspecialchars($log['sent_at'] ?? '') ?>
                        <?php elseif ($log['status'] === 'rejected'): ?>
                          Rejected: <?= htmlspecialchars($log['rejection_reason'] ?? '') ?>
                        <?php elseif ($log['status'] === 'failed'): ?>
                          Dispatch failed — check mail server configuration and retry.
                        <?php elseif ($log['status'] === 'cancelled'): ?>
                          Cancelled: <?= htmlspecialchars($log['cancellation_reason'] ?? '') ?>
                        <?php elseif ($log['status'] === 'approved'): ?>
                          Approved — will send once its scheduled time arrives.
                          <?php if ($canCancelThis): ?>
                          <form method="post" action="/email-log/<?= (int) $log['id'] ?>/cancel" style="margin-top:4px" onsubmit="return confirm('Cancel this send? It will never go out.');">
                            <?= Csrf::field() ?>
                            <input type="hidden" name="order_id" value="<?= (int) $order['id'] ?>">
                            <input type="text" name="reason" placeholder="Cancel reason (mandatory)" required style="width:200px" aria-label="Cancel reason">
                            <button type="submit" class="btn-sm btn-warning">Cancel Send</button>
                          </form>
                          <?php endif; ?>
                        <?php else: ?>
                          Awaiting Level-2 approval.
                          <?php if ($canCancelThis): ?>
                          <form method="post" action="/email-log/<?= (int) $log['id'] ?>/cancel" style="margin-top:4px" onsubmit="return confirm('Cancel this send? It will never go out.');">
                            <?= Csrf::field() ?>
                            <input type="hidden" name="order_id" value="<?= (int) $order['id'] ?>">
                            <input type="text" name="reason" placeholder="Cancel reason (mandatory)" required style="width:200px" aria-label="Cancel reason">
                            <button type="submit" class="btn-sm btn-warning">Cancel Send</button>
                          </form>
                          <?php endif; ?>
                        <?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </table>
              <?php endif; ?>

              <?php if ($d['status'] === 'approved' && !$mailSendingEnabled): ?>
                <p class="muted">Document e-mails to the buyer are held (testing mode, or switched off in Admin › E-mail settings), so there is no Send to Buyer — documents approved from now on count as sent automatically. Send this PDF to the buyer yourself.</p>
              <?php elseif ($d['status'] === 'approved'): ?>
                <?php if ($hasPendingSend): ?>
                  <p class="muted">A send to the buyer is already in progress for this document (see above) — no new send can be submitted until it's sent, rejected, or fails.</p>
                <?php else: ?>
                  <p><a href="/orders/<?= (int) $order['id'] ?>/documents/<?= (int) $d['id'] ?>/send" class="btn-sm btn-accent">Send to Buyer (deferred, 2-level approval)</a></p>
                <?php endif; ?>
              <?php elseif ($d['status'] === 'sent'): ?>
                <p class="muted"><?= $mailSendingEnabled || !empty($emailLogs) ? 'Already sent to buyer.' : 'Counted as sent on approval (document e-mails to the buyer are held) — send the PDF to the buyer yourself.' ?></p>
              <?php elseif ($d['status'] === 'superseded'): ?>
                <p class="muted small">This revision is INVALID — superseded. It can no longer be sent; see the latest revision instead.</p>
              <?php else: ?>
                <p class="muted small">Waiting on approval above before this document can be sent.</p>
              <?php endif; ?>
            </div>
          </div>
          <?php endif; ?>
        </div>
      </details>
    <?php endforeach; ?>
  </details>

  </div></div><!-- /tab panel -->

  <div id="order-tab-communication" data-page-tab-panel role="tabpanel"><div class="step-sequence">
  <?php // Owner decision (2026-10-26, t4): pinned open above the five sections — the client conversation is needed at every step. ?>
  <details class="step-card step-card-reference" id="order-updates" open>
    <summary><h2>Order Communication <small class="muted">(with the client — any time)</small><?php if ($comments): ?> <span class="phase-pill"><?= count($comments) ?> message<?= count($comments) === 1 ? '' : 's' ?></span><?php endif; ?></h2></summary>
    <p class="muted">A running conversation with the client for this order.<?php if (!$messageMailOn): ?> <strong>Order messages to the buyer are not e-mailed now</strong> — the client sees them in the portal only.<?php endif; ?><?php if ($canGenerateDocuments): ?> <a href="/orders/<?= (int) $order['id'] ?>/email/compose">Compose an email from a template</a><?php endif; ?></p>
    <details class="how-it-works" data-communication-how><summary>How it works</summary>
      <ul>
        <?php if ($messageMailOn): ?><li>Anything you post here is emailed to the client immediately, with any attached images or videos (a large file becomes a secure download link instead of an attachment).</li>
        <?php else: ?><li>Order messages are not e-mailed now (testing mode, or switched off in Admin › E-mail settings): anything you post appears in the client's portal only; the client is NOT emailed.</li><?php endif; ?>
        <li>Anything the client posts appears here too and notifies staff. Nothing from either side is ever deleted.</li>
        <?php if ($canGenerateDocuments): ?><li>For something more formal, such as a payment reminder or a one-off notice, compose an email from a template.</li><?php endif; ?>
      </ul>
    </details>
    <div class="chat-thread">
      <?php if (empty($comments)): ?>
        <p class="chat-empty">No updates posted yet.</p>
      <?php endif; ?>
      <?php foreach ($comments as $c): ?>
        <?php $isStaff = $c['author_type'] === 'staff'; ?>
        <div class="chat-bubble-row <?= $isStaff ? 'staff' : 'client' ?>">
          <div class="chat-bubble <?= $isStaff ? 'staff' : 'client' ?>">
            <div class="chat-bubble-meta">
              <span class="who"><?= $isStaff ? 'Staff' : 'Client' ?> — <?= htmlspecialchars($isStaff ? ($c['staff_name'] ?? 'Unknown') : ($c['client_name'] ?? 'Unknown')) ?></span>
              <span><?= htmlspecialchars(Dates::human($c['created_at'])) ?><?php $emailNote = \App\Repositories\OrderCommentRepository::emailNote($c); ?><?php if ($emailNote !== ''): ?> · <span class="chat-email-note"><?= htmlspecialchars($emailNote) ?></span><?php endif; ?></span>
            </div>
            <?php if ($c['body']): ?><div class="chat-bubble-body"><?= htmlspecialchars($c['body']) ?></div><?php endif; ?>
            <?php if (!empty($c['attachments'])): ?>
              <div class="chat-attachments">
                <?php foreach ($c['attachments'] as $att): ?>
                  <?php
                    $mime = (string) ($att['mime_type'] ?? '');
                    $url = "/orders/{$order['id']}/comment-attachments/{$att['file_id']}/download";
                  ?>
                  <?php if (str_starts_with($mime, 'image/')): ?>
                    <a href="<?= $url ?>" target="_blank"><img class="chat-attachment-image" src="<?= $url ?>" alt="<?= htmlspecialchars($att['original_filename']) ?>"></a>
                  <?php elseif (str_starts_with($mime, 'video/')): ?>
                    <video class="chat-attachment-video" controls src="<?= $url ?>"></video>
                  <?php else: ?>
                    <a class="chat-attachment-file" href="<?= $url ?>"><?= htmlspecialchars($att['original_filename']) ?></a>
                  <?php endif; ?>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <?php if ($canManageOrders): // QA Round 5, R5-20 ?>
    <form class="chat-post-form" method="post" action="/orders/<?= (int) $order['id'] ?>/comments#order-updates" enctype="multipart/form-data">
      <?= Csrf::field() ?>
      <textarea name="body" data-required-unless="attachments[]" data-required-unless-message="Write a message or attach a file before posting." placeholder="Write an update for the client…" aria-label="Write an update for the client"></textarea>
      <div class="chat-post-form-row">
        <input type="file" name="attachments[]" multiple accept="image/*,video/*,.pdf" aria-label="Attachments">
        <button type="submit" class="btn-sm" data-loading-text="Posting…"><?= $messageMailOn ? 'Post &amp; email client' : 'Post to client portal' ?></button>
      </div>
    </form>
    <?php endif; ?>
  </details>

  </div></div><!-- /tab panel -->

  <div id="order-tab-steps" data-page-tab-panel role="tabpanel"><div class="step-sequence">
  <details class="phase-group" id="phase-booking"<?= $phaseOpen('booking') ?>>
    <?= $phaseSummary('booking') ?>

  <details class="step-card" id="step-1-quotation-prepare"<?= $stepCardOpen('1') ?>>
    <summary><?= $stepStatusIcon($stepStates['1']) ?><span class="step-group-num">STEP 1</span><h2>Prepare Quotation</h2></summary>
    <?php
      // D-262: since the PI was approved the order keeps its own copy of the T&C, tolerance and company details.
      $__frozen = !empty($order['frozen_at']) ? (json_decode((string) ($order['frozen_snapshot_json'] ?? ''), true) ?: []) : null;
    ?>
    <?php if ($__frozen !== null): ?>
      <div id="company-details-snapshot" class="notice">
        <p class="small"><strong>Kept with this order since the PI was approved (<?= htmlspecialchars(\App\Helpers\Dates::short((string) $order['frozen_at'])) ?>):</strong>
          the T&amp;C, tolerance <?= htmlspecialchars(rtrim(rtrim((string) ($order['quantity_tolerance_pct'] ?? ''), '0'), '.')) ?>% and validity days, the payment terms approval rule and the company details —
          bank <?= htmlspecialchars((string) ($__frozen['company']['bank_name'] ?? '')) ?> a/c <?= htmlspecialchars((string) ($__frozen['company']['bank_account_no'] ?? '')) ?>,
          LUT <?= htmlspecialchars((string) ($__frozen['company']['lut_number'] ?? '')) ?>.
          Later changes in Settings do not change this order's documents.<?= !empty($__frozen['company_refreshed_at']) ? ' Company details refreshed ' . htmlspecialchars(\App\Helpers\Dates::short((string) $__frozen['company_refreshed_at'])) . '.' : '' ?></p>
        <?php if (\App\Services\IncentiveService::isMd(\App\Services\AuthService::currentUser())): ?>
          <form method="post" action="/orders/<?= (int) $order['id'] ?>/company-details/refresh" class="inline-form">
            <?= Csrf::field() ?>
            <label>Reason for using today's company details *
              <input type="text" name="reason" required minlength="10" maxlength="500" placeholder="e.g. Bank account changed to the new SBI current account"></label>
            <button type="submit" class="btn-sm" data-confirm="Use today's company details (bank, LUT, IEC, address) on this order's next documents?">Refresh company details on this order</button>
          </form>
        <?php endif; ?>
      </div>
    <?php endif; ?>
    <?php // Owner decision D-245 P2: a line below its floor (or without a price) needs the MD's approval before the Quotation. ?>
    <?php if ($linePricing['blocking'] !== []): ?>
      <p class="notice notice-error">The Quotation cannot be generated yet: <?= htmlspecialchars((string) \App\Services\OrderLinePricing::documentBlockReason((int) $order['id'], 'QT')) ?> (<a href="#price-check" data-focus-link>Price check</a>)</p>
    <?php endif; ?>
    <?php
      // Batch 3 #5 — differentiate 'not yet generated' vs 'already generated, this regenerates
      // it' document buttons visually, instead of every visible button looking identical.
      $__genTypes = array_column($documents, 'document_type_code');
      $__docBtnClass = static fn (string $code): string => 'btn-sm ' . (in_array($code, $__genTypes, true) ? 'btn-doc-regenerate' : 'btn-doc-new');
    ?>
    <?php
      // QA Round 5, R5-03 (owner decision 2026-10-28, Option A): terms on a
      // "Requires MD approval" preset are approved before the Quotation.
      $__termsPending = $paymentTermsApproval['required'] && !$paymentTermsApproval['approved'];
      $__pct = static fn ($v): string => rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
    ?>
    <?php if ($paymentTermsApproval['required']): ?>
      <div id="payment-terms-approval">
      <?php if ($__termsPending): ?>
        <p class="review-banner warn">&#9888; <span><strong>Payment terms need approval first</strong> — this order uses &ldquo;<?= htmlspecialchars((string) $paymentTermsApproval['preset_name']) ?>&rdquo; (advance <?= $__pct($order['advance_pct']) ?>% &middot; balance <?= $__pct($order['balance_pct']) ?>%). The Quotation can't be generated or sent until they are approved.<?= $canApprovePaymentTerms ? '' : ' Waiting for approval by ' . htmlspecialchars((string) $paymentTermsApprovers) . '.' ?></span></p>
        <?php if ($canApprovePaymentTerms): ?>
          <form method="post" action="/orders/<?= (int) $order['id'] ?>/payment-terms/approve" style="margin-bottom:10px;">
            <?= Csrf::field() ?>
            <button type="submit" class="btn-sm btn-success">Approve payment terms</button>
          </form>
        <?php endif; ?>
      <?php else: ?>
        <p class="review-banner ok">&#10003; <span><strong>Payment terms approved</strong> (&ldquo;<?= htmlspecialchars((string) $paymentTermsApproval['preset_name']) ?>&rdquo;)<?= $paymentTermsApproval['approved_by_name'] ? ' by ' . htmlspecialchars($paymentTermsApproval['approved_by_name']) . ' on ' . htmlspecialchars(date('d M Y', strtotime((string) $paymentTermsApproval['approved_at']))) : ' — quoted before approval was required' ?>.</span></p>
      <?php endif; ?>
      </div>
    <?php endif; ?>
    <div class="btn-row">
      <?php if ($stage1 && $stage1['status'] !== 'locked' && !$__termsPending): ?>
        <?php if ($canGenerateDocuments): // QA Round 5, R5-20 ?>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/documents/generate" style="display:inline" onsubmit="return confirmDocumentRegeneration(this);">
          <?= Csrf::field() ?>
          <input type="hidden" name="document_type" value="QT">
          <label class="checkbox-row" style="display:inline-block; margin:0 6pt 0 0; font-weight:normal;"><input type="checkbox" name="generate_pdf" value="1" checked disabled> PDF</label><input type="hidden" name="generate_pdf" value="1">
          <label class="checkbox-row" style="display:inline-block; margin:0 6pt 0 0; font-weight:normal;"><input type="checkbox" name="generate_docx" value="1"> DOCX</label>
          <?= $stepBadge('1a') ?><button type="submit" class="<?= $__docBtnClass('QT') ?>" data-loading-text="Generating…"><?= $hasQt ? 'Regenerate Quotation (new revision)' : 'Generate Quotation' ?></button><?= $__docAlreadyNote('QT') ?>
        </form>
        <?php endif; ?>
      <?php endif; ?>

      <?php if ($order['include_annexure_a']): ?>
        <?php if ($canGenerateDocuments): // QA Round 5, R5-20 ?>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/documents/generate" style="display:inline" onsubmit="return confirmDocumentRegeneration(this);">
          <?= Csrf::field() ?>
          <input type="hidden" name="document_type" value="ANNEXA">
          <label class="checkbox-row" style="display:inline-block; margin:0 6pt 0 0; font-weight:normal;"><input type="checkbox" name="generate_pdf" value="1" checked disabled> PDF</label><input type="hidden" name="generate_pdf" value="1">
          <label class="checkbox-row" style="display:inline-block; margin:0 6pt 0 0; font-weight:normal;"><input type="checkbox" name="generate_docx" value="1"> DOCX</label>
          <?php // D-341: like the Quotation — a new revision once an Annexure A document exists. ?>
          <button type="submit" class="<?= $__docBtnClass('ANNEXA') ?>" data-loading-text="Generating…"><?= isset($latestDocByCode['ANNEXA']) ? 'Regenerate Annexure A (new revision)' : 'Generate Annexure A' ?></button><?= $__docAlreadyNote('ANNEXA') ?>
        </form>
        <?php endif; ?>
      <?php endif; ?>
      <?php if ($canManageOrders): // D-341: a clear button instead of the small grey link ?>
        <a class="btn-sm btn-secondary annexure-edit-btn" href="/orders/<?= (int) $order['id'] ?>/annexure">Edit Annexure A &rsaquo;</a>
      <?php endif; ?>
    </div>
    <p class="muted small">Review, approval, and sending to the buyer happen in <a href="#document-review-approval">Document Review &amp; Approval</a> (Documents tab), once generated.</p>
  </details>

  <details class="step-card step-card-reference" id="step-2-quotation-send"<?= $stepCardOpen('2') ?>>
    <summary><?= $stepStatusIcon($stepStates['2']) ?><span class="step-group-num">STEP 2</span><h2>Send Quotation to Client</h2></summary>
    <p class="small" data-step2-line>Once the Quotation is approved, send it from <a href="#document-review-approval">Document Review &amp; Approval</a> in the Documents tab.</p>
    <details class="how-it-works" data-step-note><summary>How it works</summary><p class="muted small">Sending happens through the shared <a href="#document-review-approval">Document Review &amp; Approval</a> workflow in the Documents tab &mdash; every generated document (not just the Quotation) is assigned a reviewer, approved, and dispatched from that one place, regardless of which step generated it. <?= $mailSendingEnabled ? 'Once the Quotation is approved there, use its own "Send to Buyer" action.' : 'Email sending is turned off, so the Quotation counts as sent as soon as it is approved there &mdash; send the PDF to the client yourself.' ?></p></details>
  </details>

  <details class="step-card step-card-reference" id="step-3-quotation-accept"<?= $stepCardOpen('3') ?>>
    <summary><?= $stepStatusIcon($stepStates['3']) ?><span class="step-group-num">STEP 3</span><h2>Client Accepts Quotation</h2></summary>
    <p class="muted small">There's no separate "accepted" button to click &mdash; the buyer's acceptance happens outside the system (a reply email, a call, a signed copy). Once your team is satisfied the client has accepted, move on to <a href="#step-4a-buyer-po-generate">Step 4a &middot; Buyer's PO</a>.</p>
  </details>


<?php
// Owner request (2026-10-26): the Buyer Action Link is sent at Step 4b (the
// buyer downloads the Buyer PO, uploads it signed with their PO number and
// Step 4 completes) and again at 6b for the OC acknowledgement — one link,
// rendered by this one widget in both places.
$renderBuyerActionLink = function (string $badge, string $anchor, bool $ocMode = false) use ($order, $canManageOrders, $stepBadge): void {
    // QA-5 L-24: buyer_action_token_plain is encrypted at rest
    // (EncryptionService) — decrypt it here, the one place it's ever
    // rendered back to staff.
    $buyerActionTokenPlain = \App\Services\EncryptionService::decrypt($order['buyer_action_token_plain'] ?? null);
    $buyerActionLinkValid = !empty($buyerActionTokenPlain) && !empty($order['buyer_action_token_expires_at']) && strtotime((string) $order['buyer_action_token_expires_at']) > time();
    // Owner request (3 Nov 2026): in Step 6b the link shows only after the OC confirmation link was generated there.
    $ocLinkMade = !empty($order['oc_link_generated_at']);
    if ($ocMode && !$ocLinkMade) {
        $buyerActionLinkValid = false;
    }
    ?>
    <?php if ($buyerActionLinkValid): ?>
      <?php $buyerActionFullLink = rtrim(Env::get('APP_URL', ''), '/') . '/buyer-action/' . $buyerActionTokenPlain; ?>
      <div class="review-banner info" style="flex-direction:column;align-items:stretch;gap:6px">
        <span>Current link (valid until <?= htmlspecialchars(Dates::human($order['buyer_action_token_expires_at'])) ?>) — copy and send however you like, no need to regenerate:</span>
        <div style="display:flex;gap:6px;align-items:center">
          <input type="text" readonly value="<?= htmlspecialchars($buyerActionFullLink) ?>" onclick="this.select()" data-focus-link style="flex:1;font-family:monospace;font-size:12px" aria-label="Buyer Action Link">
          <button type="button" class="btn-sm" onclick="navigator.clipboard.writeText('<?= htmlspecialchars($buyerActionFullLink, ENT_QUOTES) ?>'); this.textContent='Copied!'; setTimeout(() => this.textContent='Copy Link', 1500);">Copy Link</button>
        </div>
      </div>
    <?php else: ?>
      <p class="muted small"><?= $ocMode ? 'No OC confirmation link yet — generate it below, then copy it and send it to the buyer.' : 'No active link — generate one below.' ?></p>
    <?php endif; ?>
    <?php if ($canManageOrders): ?>
    <form method="post" action="/orders/<?= (int) $order['id'] ?>/buyer-action-link" style="display:inline">
      <?= Csrf::field() ?>
      <input type="hidden" name="return_to" value="<?= htmlspecialchars($anchor) ?>">
      <?= $stepBadge($badge) ?><button type="submit" class="btn-sm"><?= $ocMode ? ($buyerActionLinkValid ? 'Regenerate OC Confirmation Link' : 'Generate OC Confirmation Link') : ($buyerActionLinkValid ? 'Regenerate Buyer Action Link' : 'Generate Buyer Action Link') ?></button>
    </form>
    <?php endif; ?>
    <?php
};
// Owner request (2026-10-27): the Payment Action Link — optional, never
// locks a step. The client sends payment details there (screenshot,
// transaction ID, amount, date); staff still verify and record below.
$renderPaymentActionLink = function (string $leg, string $anchor) use ($order, $canManageOrders): void {
    $paymentTokenPlain = \App\Services\EncryptionService::decrypt($order['payment_action_token_plain'] ?? null);
    $paymentLinkValid = !empty($paymentTokenPlain) && !empty($order['payment_action_token_expires_at']) && strtotime((string) $order['payment_action_token_expires_at']) > time();
    $document = ['advance' => 'Proforma Invoice', 'freight' => 'Debit Note', 'balance' => 'Commercial Invoice'][$leg]; // staff names (the buyer's page says "freight bill (debit note)", D-330)
    ?>
    <div class="pay-link-box">
      <p class="small"><strong>Payment Action Link</strong> <span class="muted">(optional)</span> — the client uploads the payment screenshot and transaction details there, no login needed. It also goes out automatically inside the <?= htmlspecialchars($document) ?> email.</p>
      <?php if ($paymentLinkValid): ?>
        <?php $paymentFullLink = rtrim(Env::get('APP_URL', ''), '/') . '/payment-action/' . $paymentTokenPlain; ?>
        <div style="display:flex;gap:6px;align-items:center">
          <input type="text" readonly value="<?= htmlspecialchars($paymentFullLink) ?>" onclick="this.select()" data-focus-link style="flex:1;font-family:monospace;font-size:12px" aria-label="Payment Action Link">
          <button type="button" class="btn-sm btn-secondary" onclick="navigator.clipboard.writeText('<?= htmlspecialchars($paymentFullLink, ENT_QUOTES) ?>'); this.textContent='Copied!'; setTimeout(() => this.textContent='Copy Link', 1500);">Copy Link</button>
        </div>
      <?php endif; ?>
      <?php if ($canManageOrders): ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/payment-action-link" style="display:inline">
        <?= Csrf::field() ?>
        <input type="hidden" name="return_to" value="<?= htmlspecialchars($anchor) ?>">
        <button type="submit" class="btn-sm btn-secondary"><?= $paymentLinkValid ? 'Regenerate &amp; Email Payment Link' : 'Generate &amp; Email Payment Link' ?></button>
      </form>
      <?php endif; ?>
    </div>
    <?php
};
?>
  <details class="step-group" id="step-group-stage-2"<?= $stepCardOpen('4') ?>>
    <summary><?= $stepStatusIcon($stepStates['4']) ?><span class="step-group-num">STEP 4</span><h3>Buyer's PO</h3></summary>

    <details class="step-card" id="step-4a-buyer-po-generate"<?= $subCardOpen('4', '4a') ?>>
      <summary><?= $stepStatusIcon($subStepStatus('4', '4a')) ?><h2>Step 4a &middot; Generate Buyer's PO</h2></summary>
      <?php if ($stage2 && $stage2['status'] !== 'locked'): ?>
        <?php if ($canGenerateDocuments): // QA Round 5, R5-20 ?>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/documents/generate" style="display:inline" onsubmit="return confirmDocumentRegeneration(this);">
          <?= Csrf::field() ?>
          <input type="hidden" name="document_type" value="BUYERPO">
          <label class="checkbox-row" style="display:inline-block; margin:0 6pt 0 0; font-weight:normal;"><input type="checkbox" name="generate_pdf" value="1" checked disabled> PDF</label><input type="hidden" name="generate_pdf" value="1">
          <label class="checkbox-row" style="display:inline-block; margin:0 6pt 0 0; font-weight:normal;"><input type="checkbox" name="generate_docx" value="1"> DOCX</label>
          <?= $stepBadge('4a') ?><button type="submit" class="<?= $__docBtnClass('BUYERPO') ?>" data-loading-text="Generating…">Generate Buyer PO</button><?= $__docAlreadyNote('BUYERPO') ?>
        </form>
        <?php endif; ?>
      <?php else: ?>
        <p class="muted">Generate the Quotation first to unlock this gate.</p>
      <?php endif; ?>
    </details>

    <div class="step-group-connector">send the buyer their PO to sign</div>

    <details class="step-card" id="step-4b-buyer-po-link"<?= $subCardOpen('4', '4b') ?>>
      <summary><?= $stepStatusIcon($subStepStatus('4', '4b')) ?><h2>Step 4b &middot; Send Buyer PO Action Link <small class="muted">(optional)</small></h2></summary>
      <?php if ($stage2 && $stage2['status'] !== 'locked'): ?>
        <details class="how-it-works" data-step-note><summary>How it works</summary><p class="muted small">A no-login link for the buyer: they <strong>download the Buyer PO</strong> generated in 4a, sign it, and <strong>upload the signed copy with their PO number</strong> — Step 4 then completes by itself and you're notified. Emailed to the client when they have an email on file. If the buyer can't, attach and confirm it yourself in 4c/4d as before.</p></details>
        <?php if (!$docComplete('BUYERPO')): ?>
          <p class="review-banner warn">&#9888; The Buyer PO (4a) isn't approved<?= $mailSendingOn ? '/sent' : '' ?> yet — the buyer can't download it until it is.</p>
        <?php endif; ?>
        <?php $renderBuyerActionLink('4b', 'step-4b-buyer-po-link'); ?>
      <?php else: ?>
        <p class="muted">Generate the Quotation first to unlock this gate.</p>
      <?php endif; ?>
    </details>

    <div class="step-group-connector">once the buyer sends their signed PO back</div>

    <?php
      // Owner decision (2026-10-25): attach the buyer's signed PO copy
      // BEFORE confirming receipt — the confirm gate already refuses
      // without one (WetSignatureGuardService::buyerPoBlocked(), on by
      // default), so the old order (confirm first, attach after) walked
      // staff straight into that error.
    ?>
    <details class="step-card" id="step-4c-buyer-po-attach"<?= $subCardOpen('4', '4c') ?>>
      <summary><?= $stepStatusIcon($subStepStatus('4', '4c')) ?><h2>Step 4c &middot; Attach Buyer's PO Copy<?= $buyerPoCopyRequired ? '' : ' <small class="muted">(optional)</small>' ?></h2></summary>
      <?php if ($stage2 && $stage2['status'] !== 'locked'): ?>
        <p class="muted small">Upload the copy the buyer emailed you — or the buyer can upload it themselves through the <a href="#step-4b-buyer-po-link">Buyer Action Link (4b)</a> or their client portal; it then appears here.</p>
        <?php if (!empty($buyerPoDocuments)): ?>
          <table class="list" style="margin-top:8px">
            <tr><th>File</th><th>Uploaded</th><th>By</th><th></th></tr>
            <?php foreach ($buyerPoDocuments as $bd): ?>
              <tr>
                <td><?= htmlspecialchars($bd['original_filename']) ?></td>
                <td><?= htmlspecialchars($bd['uploaded_at']) ?></td>
                <td><?= $bd['uploaded_by'] === null ? 'The buyer (self-uploaded)' : 'Staff' ?></td>
                <td><?php if (\App\Services\MoneyVisibility::canSeeFile((int) $bd['file_id'])): // QA R7-N06: no link that would answer 403 ?><a href="/file-store/<?= (int) $bd['file_id'] ?>/download">Download</a><?php else: ?>Download<?php endif; ?></td>
              </tr>
            <?php endforeach; ?>
          </table>
        <?php endif; ?>
        <?php if ($canManageOrders): // QA Round 5, R5-20 ?>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/buyer-po/documents" enctype="multipart/form-data" style="margin-top:6px">
          <?= Csrf::field() ?>
          <input type="file" name="document" required aria-label="Document">
          <?= $stepBadge('4c') ?><button type="submit" class="btn-sm"><?= empty($buyerPoDocuments) ? 'Attach Buyer PO Copy' : 'Attach Another Copy' ?></button>
        </form>
        <?php endif; ?>
      <?php else: ?>
        <p class="muted">Generate the Quotation first to unlock this gate.</p>
      <?php endif; ?>
    </details>

    <div class="step-group-connector">then confirm it to complete Step 4</div>

    <details class="step-card" id="step-4d-buyer-po-confirm"<?= $subCardOpen('4', '4d') ?>>
      <summary><?= $stepStatusIcon($subStepStatus('4', '4d')) ?><h2>Step 4d &middot; Confirm Buyer's PO Received</h2></summary>
      <?php if ($hasBuyerPo): ?>
        <p>Buyer PO recorded: <strong><?= htmlspecialchars($order['buyers_po_ref']) ?></strong><?php if (!empty($order['buyer_po_received_on'])): ?> &middot; received on <?= htmlspecialchars(\App\Helpers\Dates::short((string) $order['buyer_po_received_on'])) ?><?php endif; ?></p>
        <?php if ($canManageOrders && $order['buyers_po_ref'] !== 'NIL'): ?>
          <details class="rate-correction" id="buyer-po-date-correct" style="margin-top:6px;">
            <summary class="muted small"><?= empty($order['buyer_po_received_on']) ? 'Record the date the PO was received' : 'Correct the date received' ?></summary>
            <form method="post" action="/orders/<?= (int) $order['id'] ?>/buyer-po/received-date" class="field-grid">
              <?= Csrf::field() ?>
              <label>Date the buyer's PO was received *<input type="date" name="buyer_po_received_on" required min="<?= htmlspecialchars(substr((string) $order['created_at'], 0, 10)) ?>" max="<?= date('Y-m-d') ?>" value="<?= htmlspecialchars((string) ($order['buyer_po_received_on'] ?? '')) ?>"></label>
              <label>Reason for the change *<input type="text" name="reason" required minlength="10" maxlength="500" placeholder="At least 10 characters — say why"></label>
              <button type="submit" class="btn-sm">Save date</button>
            </form>
          </details>
        <?php endif; ?>
      <?php elseif (!$stage2 || $stage2['status'] === 'locked'): ?>
        <p class="muted">Generate the Quotation first to unlock this gate.</p>
      <?php elseif ($buyerPoCopyRequired && empty($buyerPoDocuments)): ?>
        <p class="muted">Attach the buyer's signed PO copy in Step 4c first &mdash; this step completes Step 4 and needs it on file.</p>
      <?php else: ?>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/buyer-po">
          <?= Csrf::field() ?>
          <label>Buyer's PO / Reference Number *<input type="text" name="buyers_po_ref" required placeholder="e.g. PO-2026-0412" maxlength="100"></label>
          <label>Date the buyer's PO was received *<input type="date" name="buyer_po_received_on" required min="<?= htmlspecialchars(substr((string) $order['created_at'], 0, 10)) ?>" max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>"></label>
          <p class="muted small">The day it arrived by email or post, not the date printed on it. For an associate's client, this is Day 1 of the agreement's 10 days.</p>
          <?= $stageGateNotice(2, "confirm the buyer's PO received") ?>
          <?= $stepBadge('4d') ?><button type="submit"<?= $stageGateDisabled(2) ?> class="btn-sm">Confirm Buyer PO Received</button>
        </form>
      <?php endif; ?>
    </details>
  </details>

  <details class="step-group" id="step-group-stage-3"<?= $stepCardOpen('5') ?>>
    <summary><?= $stepStatusIcon($stepStates['5']) ?><span class="step-group-num">STEP 5</span><h3>Proforma Invoice &amp; Payment</h3></summary>

    <details class="step-card" id="step-5a-pi-form-link"<?= $subCardOpen('5', '5a') ?>>
      <summary><?= $stepStatusIcon($subStepStatus('5', '5a')) ?><h2>Step 5a &middot; Generate PI Form Link</h2></summary>
      <p class="muted small">A separate form from the Quotation-stage request — sent to the client to confirm consignee/notify-party/payment-terms details before the PI is issued.</p>
      <?php if ($piIntake): ?>
        <p>
          Status: <strong><?= htmlspecialchars(ucfirst(str_replace('_', ' ', $piIntake['status']))) ?></strong>
          <?php if ($piIntake['status'] === 'pending_review'): ?>
            <?php if ($canManageOrders): ?>&nbsp;·&nbsp; <a href="/pi-intake-review">Review in PI Intake Review</a><?php endif; ?>
          <?php elseif ($piIntake['status'] === 'applied'): ?>
            &nbsp;·&nbsp; Applied by <?= htmlspecialchars($piIntake['reviewed_by_name'] ?? '—') ?> on <?= htmlspecialchars((string) $piIntake['reviewed_at']) ?>
          <?php endif; ?>
        </p>
        <?php if (in_array($piIntake['status'], ['awaiting_client', 'rejected'], true) && strtotime((string) $piIntake['access_token_expires_at']) > time()): ?>
          <?php $piFormFullLink = rtrim(Env::get('APP_URL', ''), '/') . '/pi-details/' . $piIntake['access_token_plain']; ?>
          <div class="review-banner info" style="flex-direction:column;align-items:stretch;gap:6px">
            <span>Current link (valid until <?= htmlspecialchars(Dates::human($piIntake['access_token_expires_at'])) ?>) — copy and send however you like, no need to regenerate:</span>
            <div style="display:flex;gap:6px;align-items:center">
              <input type="text" readonly aria-label="Form link" value="<?= htmlspecialchars($piFormFullLink) ?>" onclick="this.select()" data-focus-link style="flex:1;font-family:monospace;font-size:12px">
              <button type="button" class="btn-sm" onclick="navigator.clipboard.writeText('<?= htmlspecialchars($piFormFullLink, ENT_QUOTES) ?>'); this.textContent='Copied!'; setTimeout(() => this.textContent='Copy Link', 1500);">Copy Link</button>
            </div>
          </div>
        <?php elseif ($piIntake['status'] === 'awaiting_client'): ?>
          <p class="muted small">This link has expired — use Regenerate below to issue a fresh one.</p>
        <?php endif; ?>
        <?php if ($piIntake['status'] === 'applied'): ?>
          <div class="kv-grid">
            <div><span class="k">Confirmed Incoterm</span><span class="v"><?= htmlspecialchars($piIntake['incoterm_confirmed'] ?? '—') ?></span></div>
            <div><span class="k">Confirmed Port of Discharge</span><span class="v"><?= htmlspecialchars($piIntake['port_of_discharge_text'] ?? '—') ?></span></div>
            <div><span class="k">Confirmed COO Type</span><span class="v"><?= htmlspecialchars($piIntake['coo_type'] ?? '—') ?></span></div>
            <div><span class="k">Payment Terms Confirmation</span><span class="v"><?= htmlspecialchars($piIntake['payment_terms_confirmation'] ?? '—') ?></span></div>
            <div><span class="k">Quotation Acceptance Reference</span><span class="v"><?= htmlspecialchars($piIntake['quotation_acceptance_reference'] ?? '—') ?></span></div>
            <?php if ($piIntake['changes_from_quotation']): ?><div><span class="k">Changes from Quotation</span><span class="v"><?= htmlspecialchars($piIntake['changes_from_quotation']) ?></span></div><?php endif; ?>
            <?php if ($piIntake['special_document_requirements']): ?><div><span class="k">Special Document Requirements</span><span class="v"><?= htmlspecialchars($piIntake['special_document_requirements']) ?></span></div><?php endif; ?>
          </div>
        <?php endif; ?>
      <?php else: ?>
        <p class="muted">No PI-stage form has been sent to this client yet.</p>
      <?php endif; ?>
      <?php if ($canManageOrders): ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/pi-form-link" style="display:inline">
        <?= Csrf::field() ?>
        <?= $stepBadge('5a') ?><button type="submit" class="btn-sm"><?= $piIntake ? 'Regenerate PI Form Link' : 'Generate PI Form Link' ?></button>
      </form>
      <?php endif; ?>
      <?php $renderPiFormSkip(); ?>
    </details>

    <div class="step-group-connector">client replies</div>

    <details class="step-card step-card-reference" id="step-5b-pi-intake-apply"<?= $subCardOpen('5', '5b') ?>>
      <summary><?= $stepStatusIcon($subStepStatus('5', '5b')) ?><h2>Step 5b &middot; Apply the Client's PI-Stage Confirmation</h2></summary>
      <p class="muted small">Once the client submits the PI-stage form, review and apply it at <?= $canManageOrders ? '<a href="/pi-intake-review">PI Intake Review</a>' : 'PI Intake Review' ?> — applying it overwrites the live client record with exactly what the buyer confirmed.</p>
      <?php $renderPiFormSkip(); ?>
    </details>

    <div class="step-group-connector">now the real PI can be issued</div>

    <details class="step-card" id="step-5c-pi-generate"<?= $subCardOpen('5', '5c') ?>>
      <summary><?= $stepStatusIcon($subStepStatus('5', '5c')) ?><h2>Step 5c &middot; Generate Proforma Invoice</h2></summary>
      <?php // Owner decision D-245 P2: a line below its floor (or without a price) needs the MD's approval before the PI. ?>
      <?php if ($linePricing['blocking'] !== []): ?>
        <p class="notice notice-error">The Proforma Invoice cannot be generated yet: <?= htmlspecialchars((string) \App\Services\OrderLinePricing::piBlockReason((int) $order['id'])) ?> (<a href="#price-check" data-focus-link>Price check</a>)</p>
      <?php endif; ?>
      <?php if ($stage3 && $stage3['status'] !== 'locked'): ?>
        <?php if ($canGenerateDocuments): // QA Round 5, R5-20 ?>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/documents/generate" style="display:inline" onsubmit="return confirmDocumentRegeneration(this);">
          <?= Csrf::field() ?>
          <input type="hidden" name="document_type" value="PI">
          <label class="checkbox-row" style="display:inline-block; margin:0 6pt 0 0; font-weight:normal;"><input type="checkbox" name="generate_pdf" value="1" checked disabled> PDF</label><input type="hidden" name="generate_pdf" value="1">
          <label class="checkbox-row" style="display:inline-block; margin:0 6pt 0 0; font-weight:normal;"><input type="checkbox" name="generate_docx" value="1"> DOCX</label>
          <?= $stepBadge('5c') ?><button type="submit" class="<?= $__docBtnClass('PI') ?>" data-loading-text="Generating…">Generate Proforma Invoice</button><?= $__docAlreadyNote('PI') ?>
        </form>
        <?php endif; ?>
      <?php else: ?>
        <p class="muted">Record the Buyer PO first to unlock this gate.</p>
      <?php endif; ?>
    </details>

    <div class="step-group-connector">payment method for this order: <strong><?= $isLcPayment ? 'Letter of Credit' : 'Cash Advance' ?></strong></div>

    <?php if ($isLcPayment): ?>
    <details class="step-card" id="step-5d-payment-record"<?= $subCardOpen('5', '5d') ?>>
      <summary><?= $stepStatusIcon($subStepStatus('5', '5d')) ?><h2>Step 5d &middot; Record LC Details</h2></summary>
      <?php if ($stage3 && $stage3['status'] !== 'locked' && !$lcConfirmed && ($orderLcDetails === null || $orderLcDetails['lc_amount'] === null)): ?>
        <?php if (!$canManagePayments): ?>
          <p class="muted">Only Accounts/Export can record this payment.</p>
        <?php else: ?>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/payment/lc" enctype="multipart/form-data">
          <?= Csrf::field() ?>
          <label>Issuing Bank<input type="text" name="lc_bank_name" placeholder="e.g. ABN AMRO Bank" maxlength="150"></label>
          <label>LC Number<input type="text" name="lc_number" placeholder="e.g. LC/ABN/2026/0451" maxlength="100"></label>
          <label>LC Amount * <small class="muted">(in <?= htmlspecialchars($order['currency_code'] ?? '') ?>)</small><input type="text" name="lc_amount" required placeholder="e.g. 45000.00"></label>
          <label>LC Charges <small class="muted">(billed to the client, in <?= htmlspecialchars($order['currency_code'] ?? '') ?>)</small><input type="text" name="lc_charges_amount" placeholder="e.g. 2500.00"></label>
          <label>LC Document (optional)<input type="file" name="lc_file"></label>
          <?= $stepBadge('5d') ?><button type="submit" class="btn-sm">Record LC Details</button>
        </form>
        <?php endif; ?>
      <?php elseif (!$stage3 || $stage3['status'] === 'locked'): ?>
        <p class="muted">Record the Buyer PO first to unlock this gate.</p>
      <?php elseif ($orderLcDetails && $orderLcDetails['lc_amount'] !== null): ?>
        <p class="muted">Already recorded — see Step 5e to confirm it usable.</p>
      <?php endif; ?>
    </details>

    <div class="step-group-connector">once the advising bank confirms</div>

    <details class="step-card" id="step-5e-payment-confirm"<?= $subCardOpen('5', '5e') ?>>
      <summary><?= $stepStatusIcon($subStepStatus('5', '5e')) ?><h2>Step 5e &middot; Confirm LC Usable</h2></summary>
      <?php if ($stage3 && $stage3['status'] !== 'locked' && !$lcConfirmed && $orderLcDetails && $orderLcDetails['lc_amount'] !== null): ?>
        <?php if (!$canClearPayments): ?>
          <p class="muted">LC details recorded — awaiting Accounts to confirm it usable.</p>
        <?php else: ?>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/payment/lc/confirm-usable" onsubmit="return confirm('Confirm this LC usable? This unlocks Stage 4 and auto-provisions the client portal login — confirm the advising bank has actually confirmed first.');">
          <?= Csrf::field() ?>
          <?= $stageGateNotice(3, "confirm the LC usable") ?>
          <?= $stepBadge('5e') ?><button type="submit"<?= $stageGateDisabled(3) ?> class="btn-sm btn-success">Confirm LC Usable (unlocks Stage 4)</button>
        </form>
        <?php endif; ?>
      <?php elseif (!$stage3 || $stage3['status'] === 'locked'): ?>
        <p class="muted">Record the Buyer PO first to unlock this gate.</p>
      <?php elseif ($lcConfirmed): ?>
        <p class="muted">LC already confirmed usable.</p>
      <?php else: ?>
        <p class="muted">Record the LC details first (Step 5d).</p>
      <?php endif; ?>
    </details>
    <?php else: ?>
    <details class="step-card" id="step-5d-payment-record"<?= $subCardOpen('5', '5d') ?>>
      <summary><?= $stepStatusIcon($subStepStatus('5', '5d')) ?><h2>Step 5d &middot; Record Advance Remittance</h2></summary>
      <?php if (!$advanceCleared) { $renderPaymentActionLink('advance', 'step-5d-payment-record'); } ?>
      <?php $renderReceipts('advance'); ?>
      <?php if ($stage3 && $stage3['status'] !== 'locked' && !$advanceCleared): ?>
        <?php if ($payment && $payment['advance_remittance_received_at'] !== null): ?><?= $remittanceRecordedNote('advance', 'Next: Step 5e — mark it cleared once the bank confirms, or record another receipt below if the buyer paid in parts.') ?><?php endif; ?>
        <?php if (!$canManagePayments): ?>
          <p class="muted">Only Accounts/Export can record this payment.</p>
        <?php else: ?>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/payment/advance">
          <?= Csrf::field() ?>
          <?php $advanceDue = round((float) $fobTotal * (float) ($order['advance_pct'] ?? 0) / 100, 2); ?>
          <p class="advance-due-note">Advance due on this order: <strong><?= htmlspecialchars($order['currency_code'] ?? '') ?> <?= number_format($advanceDue, 2) ?></strong> (<?= htmlspecialchars(rtrim(rtrim(number_format((float) ($order['advance_pct'] ?? 0), 2), '0'), '.')) ?>% of the order value <?= htmlspecialchars($order['currency_code'] ?? '') ?> <?= number_format((float) $fobTotal, 2) ?>). Enter what the bank actually received.</p>
          <label>Advance Amount Received * <small class="muted">(in <?= htmlspecialchars($order['currency_code'] ?? '') ?>)</small><input type="text" name="advance_amount" required data-remit-amount value="<?= $advanceDue > 0 ? number_format($advanceDue, 2, '.', '') : '' ?>" placeholder="e.g. 1800.00"></label>
          <?php $rd = ['label' => 'Advance', 'due' => $advanceDue, 'so_far' => \App\Services\PartPaymentService::receivedTotal((int) $order['id'], 'advance'), 'currency' => (string) ($order['currency_code'] ?? ''), 'max_pct' => \App\Services\RemittanceDifference::maxBankChargesPct()]; require __DIR__ . '/_remittance_difference.php'; ?>
          <label>Received On<input type="date" name="advance_received_at" value="<?= date('Y-m-d') ?>"></label>
          <?php $ri = ['prefix' => 'advance_', 'currency' => (string) ($order['currency_code'] ?? '')]; require __DIR__ . '/_remittance_inr.php'; ?>
          <label>Bank reference * <small class="muted">(SWIFT / UTR / reference on the bank's credit advice)</small><input type="text" name="advance_bank_reference" required minlength="4" maxlength="100" pattern="[A-Za-z0-9][A-Za-z0-9 .\/_#:\(\)\-]*" placeholder="e.g. HDFCN26304123456"><small class="muted">Lets anyone match this payment to the bank statement later. It goes into the payment's description here and in Zoho Books.</small></label>
          <p class="muted small remit-statement" data-remit-statement data-currency="<?= htmlspecialchars($order['currency_code'] ?? '') ?>"></p>
          <?= $stepBadge('5d') ?><button type="submit" class="btn-sm"><?= $payment && $payment['advance_remittance_received_at'] !== null ? 'Record Another Advance Receipt' : 'Record Advance Remittance' ?></button>
        </form>
        <?php endif; ?>
      <?php elseif (!$stage3 || $stage3['status'] === 'locked'): ?>
        <p class="muted">Record the Buyer PO first to unlock this gate.</p>
      <?php elseif ($payment && $payment['advance_remittance_received_at'] !== null): ?>
        <?= $remittanceRecordedNote('advance', 'Next: Step 5e — mark it cleared once the bank confirms.') ?>
      <?php endif; ?>

      <?php $renderInrActualWidget('advance', 'Advance Payment'); ?>
      <?php $renderExchangeRateWidget('advance', 'Advance Payment'); ?>
    </details>

    <div class="step-group-connector">once the bank confirms the funds landed</div>

    <details class="step-card" id="step-5e-payment-confirm"<?= $subCardOpen('5', '5e') ?>>
      <summary><?= $stepStatusIcon($subStepStatus('5', '5e')) ?><h2>Step 5e &middot; Mark Advance Cleared</h2></summary>
      <?php if ($stage3 && $stage3['status'] !== 'locked' && !$advanceCleared && $payment && $payment['advance_remittance_received_at'] !== null): ?>
        <?php if (!$canClearPayments): ?>
          <p class="muted">Advance remittance recorded — awaiting Accounts to confirm it cleared.</p>
        <?php else: ?>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/payment/advance/clear" onsubmit="return confirm('Mark the advance payment cleared? This unlocks Stage 4 and auto-provisions the client portal login — confirm the funds have actually landed first.');">
          <?= Csrf::field() ?>
          <label>Cleared On<input type="date" name="advance_cleared_at" value="<?= date('Y-m-d') ?>"></label>
          <?= $shortReasonField('advance') ?>
          <?= $stageGateNotice(3, "mark the advance cleared") ?>
          <?= $stepBadge('5e') ?><button type="submit"<?= $stageGateDisabled(3) ?> class="btn-sm btn-success">Mark Advance Cleared (unlocks Stage 4)</button>
        </form>
        <?php endif; ?>
      <?php elseif (!$stage3 || $stage3['status'] === 'locked'): ?>
        <p class="muted">Record the Buyer PO first to unlock this gate.</p>
      <?php elseif ($advanceCleared): ?>
        <p class="muted">Advance already cleared.</p>
      <?php else: ?>
        <p class="muted">Record the advance remittance first (Step 5d).</p>
      <?php endif; ?>
    </details>
    <?php endif; ?>
  </details>

  <?php if ($isLcPayment): ?>
  <?php $__lcWarnings = \App\Repositories\OrderLcDetailRepository::dateWarnings($orderLcDetails); ?>
  <details class="step-card step-card-reference" id="step-5-lc-bank-loan"<?= $__lcWarnings !== [] ? ' open' : '' ?>>
    <summary><h2>Letter of Credit &amp; Bank Loan <small class="muted">(steps 5-1a/5-2a/5-3a &mdash; financing cost, not the LC leg above)</small><?php if ($__lcWarnings !== []): ?> <span class="badge badge-lost">LC date <?= min(array_column($__lcWarnings, 'days')) < 0 ? 'passed' : 'within 7 days' ?></span><?php endif; ?></h2></summary>
    <?php // Gap list G-4 (owner, 1 Nov 2026): the LC's dates (reminded 7 days before) and its amendments. ?>
    <?php $__lc = $orderLcDetails ?? []; $__d = static fn ($v): string => $v ? \App\Helpers\Dates::short((string) $v) : '—'; ?>
    <div class="lc-dates" id="lc-dates">
      <?php foreach ($__lcWarnings as $__w): ?>
        <div class="alert alert-warning"><?= htmlspecialchars($__w['label']) ?>: <?= htmlspecialchars($__d($__w['date'])) ?> — <?= $__w['days'] < 0 ? 'passed ' . abs($__w['days']) . ' day(s) ago' : ($__w['days'] === 0 ? 'today' : 'in ' . $__w['days'] . ' day(s)') ?></div>
      <?php endforeach; ?>
      <div class="kv-grid">
        <div><span class="k">LC issued on</span><span class="v"><?= htmlspecialchars($__d($__lc['lc_issue_date'] ?? null)) ?></span></div>
        <div><span class="k">Last shipment date</span><span class="v"><?= htmlspecialchars($__d($__lc['lc_last_shipment_date'] ?? null)) ?></span></div>
        <div><span class="k">Deadline to present documents</span><span class="v"><?= htmlspecialchars($__d($__lc['lc_presentation_deadline'] ?? null)) ?></span></div>
        <div><span class="k">LC expiry</span><span class="v"><?= htmlspecialchars($__d($__lc['lc_expiry_date'] ?? null)) ?></span></div>
      </div>
      <?php if ($canManagePayments): ?>
      <details>
        <summary>Record or change the LC dates</summary>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/lc-dates">
          <?= Csrf::field() ?>
          <label>LC issued on<input type="date" name="lc_issue_date" max="<?= date('Y-m-d') ?>" value="<?= htmlspecialchars((string) ($__lc['lc_issue_date'] ?? '')) ?>"></label>
          <label>Last shipment date<input type="date" name="lc_last_shipment_date" value="<?= htmlspecialchars((string) ($__lc['lc_last_shipment_date'] ?? '')) ?>"></label>
          <label>Deadline to present documents<input type="date" name="lc_presentation_deadline" value="<?= htmlspecialchars((string) ($__lc['lc_presentation_deadline'] ?? '')) ?>"></label>
          <label>LC expiry<input type="date" name="lc_expiry_date" value="<?= htmlspecialchars((string) ($__lc['lc_expiry_date'] ?? '')) ?>"></label>
          <button type="submit" class="btn-sm">Save LC dates</button>
        </form>
      </details>
      <?php endif; ?>
      <h3 style="font-size:0.95em;">LC amendments</h3>
      <table class="list">
        <tr><th>Date</th><th>Amendment</th><th>What changed</th><th>Copy</th><th>Recorded by</th></tr>
        <?php foreach ($orderLcAmendments ?? [] as $__am): ?>
          <tr><td><?= htmlspecialchars($__d($__am['amended_on'])) ?></td><td><?= htmlspecialchars((string) $__am['reference']) ?></td><td><?= htmlspecialchars((string) $__am['change_text']) ?></td>
            <td><?php if (!empty($__am['file_id'])): ?><?php if (\App\Services\MoneyVisibility::canSeeFile((int) $__am['file_id'])): ?><a href="/file-store/<?= (int) $__am['file_id'] ?>/download" target="_blank">View</a><?php else: ?>View<?php endif; ?><?php else: ?>—<?php endif; ?></td>
            <td><?= htmlspecialchars((string) ($__am['recorded_by_name'] ?? '')) ?></td></tr>
        <?php endforeach; ?>
        <?php if (empty($orderLcAmendments)): ?><tr><td colspan="5" class="muted">No amendments recorded.</td></tr><?php endif; ?>
      </table>
      <?php if ($canManagePayments): ?>
      <details>
        <summary>Record an LC amendment</summary>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/lc-amendments" enctype="multipart/form-data">
          <?= Csrf::field() ?>
          <label>Amendment date *<input type="date" name="amended_on" required max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>"></label>
          <label>Amendment number / reference *<input type="text" name="reference" required maxlength="100" placeholder="e.g. REF-2026-001"></label>
          <label>What changed *<input type="text" name="change_text" required minlength="5" maxlength="500" placeholder="e.g. Last shipment date extended to 30 Nov"></label>
          <label>Copy of the amendment (optional)<input type="file" name="amendment_file" accept=".pdf,.jpg,.jpeg,.png"></label>
          <button type="submit" class="btn-sm">Record amendment</button>
        </form>
      </details>
      <?php endif; ?>
    </div>
    <p class="muted small">If the client financed their LC (Step 5d/5e above) with a bank loan, record that loan's amount/interest here — separate from the LC leg itself, since this is about the cost of financing it, not confirming it usable.</p>
    <?php if ($canManageOrderFinancials): ?>
    <p class="muted small">Recorded in full under <a href="#order-financials">Order Financials</a> (Step 12) alongside this order's other costs — the Bank Loan Interest you record there is automatically kept in sync as an order expense.</p>
    <?php else: ?>
    <p class="muted small">Recorded by Accounts/Export staff alongside this order's other costs.</p>
    <?php endif; ?>
  </details>
  <?php endif; ?>

  <details class="step-group" id="step-group-stage-4"<?= $stepCardOpen('6') ?>>
    <summary><?= $stepStatusIcon($stepStates['6']) ?><span class="step-group-num">STEP 6</span><h3>Order Confirmation</h3></summary>

  <details class="step-card" id="step-6a-oc-generate"<?= $subCardOpen('6', '6a') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('6', '6a')) ?><h2>Step 6a &middot; Generate Order Confirmation</h2></summary>
    <?php if ($canManageComplianceChecklist): ?>
    <p class="muted small">ECGC Cover is tracked on the <a href="#compliance-checklist">Compliance Checklist</a>.<?php if ($canManageOrderFinancials): ?> The premium paid is recorded under <a href="#order-financials">Order Financials</a> (Step 12) as an "ECGC insurance" cost entry — filed here, once the order is confirmed, so the fee is never paid before the order is certain to proceed.<?php endif; ?></p>
    <?php elseif ($canManageOrderFinancials): ?>
    <p class="muted small">The ECGC insurance premium paid is recorded under <a href="#order-financials">Order Financials</a> (Step 12) once the order is confirmed.</p>
    <?php endif; ?>
    <?php if ($stage4 && $stage4['status'] !== 'locked'): ?>
      <?php if ($canGenerateDocuments): // QA Round 5, R5-20 ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/documents/generate" style="display:inline" onsubmit="return confirmDocumentRegeneration(this);">
        <?= Csrf::field() ?>
        <input type="hidden" name="document_type" value="OC">
        <label class="checkbox-row" style="display:inline-block; margin:0 6pt 0 0; font-weight:normal;"><input type="checkbox" name="generate_pdf" value="1" checked disabled> PDF</label><input type="hidden" name="generate_pdf" value="1">
        <label class="checkbox-row" style="display:inline-block; margin:0 6pt 0 0; font-weight:normal;"><input type="checkbox" name="generate_docx" value="1"> DOCX</label>
        <?= $stepBadge('6a') ?><button type="submit" class="<?= $__docBtnClass('OC') ?>" data-loading-text="Generating…">Generate Order Confirmation</button><?= $__docAlreadyNote('OC') ?>
      </form>
      <?php endif; ?>
    <?php else: ?>
      <p class="muted">Clear the advance payment first to unlock this gate.</p>
    <?php endif; ?>
  </details>

  <div class="step-group-connector">send the buyer their action link</div>

  <details class="step-card" id="step-6b-buyer-action-link"<?= $subCardOpen('6', '6b') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('6', '6b')) ?><h2>Step 6b &middot; Generate &amp; Send the OC Confirmation Link</h2></summary>
    <details class="how-it-works" data-step-note><summary>How it works</summary><p class="muted small">Once the Order Confirmation is approved, press <strong>Generate OC Confirmation Link</strong>, then copy the link and send it to the buyer — they acknowledge the Order Confirmation there (it is the same Buyer Action Link they used for their PO). This step turns green, and Step 6c opens, only after the link is generated here.</p></details>
    <?php $renderBuyerActionLink('6b', 'step-6b-buyer-action-link', true); ?>
  </details>

  <div class="step-group-connector">the buyer acknowledges (link or portal) — or staff record it</div>

  <details class="step-card" id="step-6c-oc-acknowledge"<?= $subCardOpen('6', '6c') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('6', '6c')) ?><h2>Step 6c &middot; Record Buyer's Acknowledgement</h2></summary>
    <?php if ($buyerAcknowledged): ?>
      <?php if ($ocAcknowledgment && $ocAcknowledgment['acknowledged_via'] === 'client_portal'): ?>
        <p>Buyer acknowledged the Order Confirmation themselves in the client portal on <?= htmlspecialchars(Dates::human($ocAcknowledgment['acknowledged_at'])) ?>.</p>
      <?php elseif ($ocAcknowledgment && $ocAcknowledgment['acknowledged_via'] === 'staff_recorded_email'): ?>
        <p>Acknowledgement recorded from the buyer's email reply on <?= htmlspecialchars(Dates::human($ocAcknowledgment['acknowledged_at'])) ?>.</p>
        <p class="muted small">Evidence/note: <?= nl2br(htmlspecialchars($ocAcknowledgment['acknowledged_note'] ?? '')) ?></p>
      <?php elseif ($ocAcknowledgment && $ocAcknowledgment['acknowledged_via'] === 'auto_48h'): ?>
        <p>No response from the buyer within 48 hours of the Order Confirmation being emailed — auto-confirmed on <?= htmlspecialchars(Dates::human($ocAcknowledgment['acknowledged_at'])) ?>.</p>
      <?php else: ?>
        <p>Buyer has acknowledged the Order Confirmation.</p>
      <?php endif; ?>
    <?php elseif ($stage4 && $stage4['status'] !== 'locked'): ?>
      <?php if ($ocAcknowledgment && $ocAcknowledgment['acknowledged_at'] === null): ?>
        <div class="review-banner info">
          ℹ <span>Order Confirmation <?= $mailSendingEnabled ? 'emailed' : 'sent' ?> to the buyer on <?= htmlspecialchars(Dates::human($ocAcknowledgment['sent_at'])) ?>. Awaiting their acknowledgement — the client can confirm it directly in their portal, or reply to the email (record that below). If there's no response by <?= htmlspecialchars(Dates::human($ocAcknowledgment['due_at'])) ?>, it auto-confirms and Step 7 (Supplier PO) unlocks on its own.</span>
        </div>
        <?php if ($canManageOrders): // QA Round 5, R5-20 ?>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/oc-acknowledgment">
          <?= Csrf::field() ?>
          <label>Buyer replied by email? Record the evidence here (quote the reply) *<textarea name="acknowledged_note" rows="3" required placeholder="e.g. Acknowledged by phone with the buyer" maxlength="500"></textarea></label>
          <?= $stageGateNotice(4, "record the buyer's acknowledgement") ?>
          <?= $stepBadge('6c') ?><button type="submit"<?= $stageGateDisabled(4) ?> class="btn-sm btn-success">Record Buyer's Email Acknowledgement (unlocks Step 7)</button>
        </form>
        <?php endif; ?>
      <?php elseif ($ocDocGenerated): ?>
        <?php if (!$mailSendingEnabled && $canManageOrders): // Gap list G-6 (owner, 1 Nov 2026): the 48 hours start when staff send the OC themselves ?>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/oc-sent-to-buyer" style="margin-bottom:10px;">
          <?= Csrf::field() ?>
          <p class="muted small">E-mail sending is off: send the approved Order Confirmation to the buyer yourself, then mark it sent here. The buyer's 48 hours start now — if they do not respond, it auto-confirms and Step 7 unlocks.</p>
          <?= $stageGateNotice(4, "mark the Order Confirmation sent") ?>
          <button type="submit"<?= $stageGateDisabled(4) ?> class="btn-sm">Mark Order Confirmation Sent to Buyer</button>
        </form>
        <?php endif; ?>
        <div class="review-banner info">
          ℹ <span>Order Confirmation has been generated but hasn't gone out by email yet (still awaiting send/approval, or mail sending isn't configured). If the buyer has confirmed by phone, in person, or any channel other than the portal/email, record it below once the Order Confirmation is approved (and sent to the buyer, when email is on); Step 7 (Supplier PO) then unlocks.</span>
        </div>
        <?php if ($canManageOrders): // QA Round 5, R5-20 ?>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/oc-acknowledgment">
          <?= Csrf::field() ?>
          <label>Describe how the buyer confirmed (quote their reply, or note the call/meeting) *<textarea name="acknowledged_note" rows="3" required placeholder="e.g. Acknowledged by phone with the buyer" maxlength="500"></textarea></label>
          <?= $stageGateNotice(4, "record the buyer's acknowledgement") ?>
          <?= $stepBadge('6c') ?><button type="submit"<?= $stageGateDisabled(4) ?> class="btn-sm btn-success">Record Buyer's Acknowledgement (unlocks Step 7)</button>
        </form>
        <?php endif; ?>
      <?php else: ?>
        <p class="muted">Generate the Order Confirmation above and send it to the buyer — once sent, they can acknowledge it from their portal (or reply by email, which you can record here), and it auto-confirms after 48 hours with no response.</p>
      <?php endif; ?>
    <?php else: ?>
      <p class="muted">Clear the advance payment first to unlock this gate.</p>
    <?php endif; ?>
  </details>

  <?php $supplierPoLocked = !$stage5 || $stage5['status'] === 'locked'; ?>

  </details>

  </details>

  <details class="phase-group" id="phase-production"<?= $phaseOpen('production') ?>>
    <?= $phaseSummary('production') ?>

  <details class="step-group" id="step-group-stage-5"<?= $stepCardOpen('7') ?>>
    <summary><?= $stepStatusIcon($stepStates['7']) ?><span class="step-group-num">STEP 7</span><h3>Supplier PO</h3></summary>

  <?php $renderComplianceCard('order', '7'); ?>

  <?php
  // Owner decision D-214, phase 3: what the order needs from Procurement — raised by Sales, no prices.
  $__purchaseReqs = \App\Repositories\PurchasingRepository::forOrder((int) $order['id']);
  $__canRaisePr = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'raise_purchase_requirements');
  $__canOpenPr = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'manage_purchasing')
      || PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'approve_purchases');
  ?>
  <?php if ($__purchaseReqs !== [] || $__canRaisePr): ?>
  <details class="step-card step-card-parallel" id="purchase-requirements"<?= $__purchaseReqs === [] ? '' : ' open' ?>>
    <summary><h2>Purchase Requirements — for Procurement<?php if ($__purchaseReqs !== []): ?> <small class="muted">(<?= count($__purchaseReqs) ?>)</small><?php endif; ?></h2></summary>
    <?php if ($__purchaseReqs !== []): ?>
    <table class="list">
      <tr><th>PR</th><th>What</th><th>Quantity</th><th>Needed by</th><th>Status</th><th>Supplier</th><th></th></tr>
      <?php foreach ($__purchaseReqs as $__pr): ?>
      <tr>
        <td>PR-<?= (int) $__pr['id'] ?></td>
        <td><?= htmlspecialchars((string) $__pr['description']) ?></td>
        <td><?= htmlspecialchars(rtrim(rtrim((string) $__pr['quantity'], '0'), '.')) ?> <?= htmlspecialchars((string) ($__pr['unit'] ?? '')) ?></td>
        <td><?= htmlspecialchars((string) $__pr['needed_by']) ?></td>
        <td><?= htmlspecialchars(\App\Repositories\PurchasingRepository::STATUSES[$__pr['status']] ?? $__pr['status']) ?></td>
        <td><?= htmlspecialchars((string) ($__pr['awarded_supplier_name'] ?? '—')) ?></td>
        <td><?php if ($__canOpenPr): ?><a class="btn-sm" href="/procurement/<?= (int) $__pr['id'] ?>">Open</a><?php endif; ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
    <p class="muted small">Award = supplier chosen. The Supplier PO is then generated in Step 7b, and the supplier acknowledges it in Step 7c.</p>
    <?php endif; ?>
    <?php if ($__canRaisePr && !$isLockedOrder): ?>
    <h3>Ask Procurement for what this order needs</h3>
    <form method="post" action="/orders/<?= (int) $order['id'] ?>/purchase-requirements" class="field-grid">
      <?= Csrf::field() ?>
      <label>Product line
        <select name="order_product_id">
          <option value="">— describe it below —</option>
          <?php foreach ($products as $__p): ?><option value="<?= (int) $__p['id'] ?>"><?= htmlspecialchars((string) $__p['description']) ?> (<?= $__p['quantity_is_tbc'] ? 'qty TBC' : htmlspecialchars((string) $__p['quantity']) . ' ' . htmlspecialchars((string) ($__p['unit'] ?? '')) ?>)</option><?php endforeach; ?>
        </select>
      </label>
      <label>What is needed <small class="muted">(if not a product line)</small><input type="text" name="description" maxlength="500" placeholder="e.g. Granite slabs, polished"></label>
      <label>Quantity <small class="muted">(defaults to the product line's)</small><input type="number" name="quantity" step="0.001" min="0.001" placeholder="e.g. 100"></label>
      <label>Unit <small class="muted">(defaults to the product line's)</small>
        <select name="unit">
          <option value="">—</option>
          <?php foreach ($units as $o): ?><option value="<?= htmlspecialchars($o['option_value']) ?>"><?= htmlspecialchars($o['option_value']) ?></option><?php endforeach; ?>
        </select>
      </label>
      <label>Needed by *<input type="date" name="needed_by" required min="<?= date('Y-m-d') ?>"></label>
      <label>Specification<input type="text" name="specification" maxlength="1000" placeholder="e.g. 2 cm, polished"></label>
      <label>Note for Procurement<input type="text" name="note" maxlength="500" placeholder="Optional note"></label>
      <div class="btn-row"><button type="submit" class="btn-sm btn-accent">+ Raise purchase requirement</button></div>
    </form>
    <?php endif; ?>
  </details>
  <?php endif; ?>

  <details class="step-card" id="step-7a-supplier-po-terms"<?= $subCardOpen('7', '7a') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('7', '7a')) ?><h2>Step 7a &middot; Save Supplier PO Terms</h2></summary>
    <?php if ($supplierPoLocked): ?>
      <p class="muted">Confirm buyer acknowledgement first to unlock this gate.</p>
    <?php elseif ($supplierPo): ?>
      <div class="kv-grid">
        <div><span class="k">Supplier</span><span class="v"><?= htmlspecialchars($supplierPo['supplier_legal_name']) ?></span></div>
        <div><span class="k">Supplier Type</span><span class="v"><?= htmlspecialchars($supplierPo['supplier_type'] ?? '—') ?></span></div>
        <div><span class="k">Supplier PO Ref</span><span class="v"><?= htmlspecialchars($supplierPo['supplier_po_reference']) ?></span></div>
        <div><span class="k">Material</span><span class="v"><?= htmlspecialchars($supplierPo['material_stone_type'] ?? '—') ?></span></div>
        <?php if (!empty($supplierPo['product_form'])): ?><div><span class="k">Product Form</span><span class="v"><?= htmlspecialchars((string) $supplierPo['product_form']) ?></span></div><?php endif; ?>
        <?php if ($sees['purchase']): ?><div><span class="k">Total Payable (INR)</span><span class="v"><?= htmlspecialchars($supplierPo['total_payable_inr'] ?? '—') ?></span></div><?php endif; ?>
        <div><span class="k">Status</span><span class="v"><?= htmlspecialchars($supplierPo['status']) ?></span></div>
      </div>
      <p class="muted small">Terms already saved — see Step 7b to generate the document.</p>
    <?php else: ?>
      <p class="muted small">
        Suppliers come from the Suppliers directory<?php if ($canManageSuppliers): ?> — <a href="/suppliers" target="_blank" rel="noopener">add or manage suppliers</a> (opens in a new tab; reload this page afterwards)<?php else: ?> — ask an Admin/MD/ED to add a new supplier there<?php endif; ?>.
        The supplier's details (and factory addresses) are copied onto this order when you save the terms, so later edits in the directory never change this order. Factory addresses are added or removed only on the supplier's own page in the directory.
      </p>
      <?php if (empty($suppliers)): ?>
        <p class="small" style="color:var(--danger);font-weight:600;">No active suppliers yet. <?= $canManageSuppliers ? '<a href="/suppliers/create" target="_blank" rel="noopener">Add the first supplier</a>, then reload this page.' : 'Ask an Admin/MD/ED to add one in the Suppliers directory.' ?></p>
      <?php endif; ?>

      <?php if ($canManageSupplierPo): // QA Round 5, R5-20 ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/supplier-po" id="supplier-po-form">
        <?= Csrf::field() ?>
        <?php // D-361 (decision 2, mockups p8 / decision_d2): choose the supplier from their quoted prices — the price fills in. ?>
        <input type="hidden" name="supplier_offer_id" value="">
        <input type="hidden" name="quoted_unit_price_inr" value="">
        <?php foreach ($spoOffers ?? [] as $__spl): ?>
          <table class="list spo-offers" data-testid="spo-offers">
            <tr><th>Line <?= (int) $__spl['line_no'] ?>: <?= htmlspecialchars($__spl['product']) ?><?= $__spl['quantity'] !== null ? ', ' . htmlspecialchars(rtrim(rtrim(number_format($__spl['quantity'], 3, '.', ''), '0'), '.') . ' ' . $__spl['unit']) : '' ?><?= $__spl['thickness'] !== null ? ' (' . htmlspecialchars($__spl['thickness']) . ')' : '' ?></th>
              <th>Quoted ₹ per unit</th><th>Valid until</th><th>PO value ₹ (this line)</th><th>Choose</th></tr>
            <?php foreach ($__spl['offers'] as $__so): ?>
              <tr class="<?= $__so['offered'] ? '' : 'not-offered' ?>">
                <td><?= htmlspecialchars($__so['supplier']) ?><?= $__so['offered'] ? '' : ' (' . htmlspecialchars((string) $__so['why_not']) . ')' ?></td>
                <?php if ($__so['offered']): ?>
                  <td class="<?= $__so['lowest'] ? 'lowest' : '' ?>">₹<?= \App\Helpers\MoneyFormat::indian((float) $__so['price'], 2) ?> <?= htmlspecialchars($__so['label']) ?><?= $__so['lowest'] ? ' (lowest)' : '' ?></td>
                  <td><?= htmlspecialchars((string) ($__so['valid_until'] ?? '—')) ?><?= $__so['expired'] ? ' <span class="spo-expired">expired — confirm price</span>' : '' ?></td>
                  <td><?= $__so['po_value'] !== null ? '₹' . \App\Helpers\MoneyFormat::indian((float) $__so['po_value'], 2) : '<span class="muted small">units differ</span>' ?></td>
                  <td><input type="radio" name="spo_offer_pick" value="<?= (int) $__so['offer_id'] ?>" data-spo-offer data-supplier-id="<?= (int) $__so['supplier_id'] ?>" data-supplier-name="<?= htmlspecialchars($__so['supplier']) ?>"
                      data-price="<?= htmlspecialchars(number_format((float) $__so['price'], 2, '.', '')) ?>" data-quantity="<?= $__spl['quantity'] !== null ? htmlspecialchars(rtrim(rtrim(number_format($__spl['quantity'], 3, '.', ''), '0'), '.')) : '' ?>"
                      data-unit="<?= htmlspecialchars($__spl['unit']) ?>" data-product="<?= htmlspecialchars($__spl['product']) ?>" aria-label="Choose <?= htmlspecialchars($__so['supplier']) ?>"></td>
                <?php else: ?>
                  <td class="muted">not offered</td><td></td><td></td><td></td>
                <?php endif; ?>
              </tr>
            <?php endforeach; ?>
            <?php if ($__spl['offers'] === []): ?><tr><td colspan="5" class="muted">No supplier has given a price for this product yet — choose the supplier below and type the price.</td></tr><?php endif; ?>
          </table>
        <?php endforeach; ?>
        <?php if (!empty($spoOffers)): ?><p class="muted small">Choosing a supplier fills in the supplier and the unit price (lowest first). You can still change the price — then give the reason; it is kept with the PO. The Supplier PO document is unchanged.</p><?php endif; ?>
        <div class="field-grid">
        <label>Supplier *
          <select name="supplier_id" id="spo-supplier-select" required>
            <option value="">Choose a supplier…</option>
            <?php foreach ($suppliers as $sup): ?>
              <?php $supAddressesForOption = $supplierFactoryAddressesBySupplier[(int) $sup['id']] ?? []; ?>
              <option value="<?= (int) $sup['id'] ?>" data-addresses="<?= htmlspecialchars(json_encode(array_map(static fn(array $a): string => $a['address'], $supAddressesForOption)) ?: '[]') ?>" data-types="<?= htmlspecialchars(json_encode($sup['types']) ?: '[]') ?>"><?= htmlspecialchars($sup['supplier_legal_name']) ?><?= $sup['types'] ? ' — ' . htmlspecialchars(implode(', ', $sup['types'])) : '' ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label id="spo-supplier-type-field" style="display:none">Supplier Type for this order
          <select name="supplier_type" id="spo-supplier-type-select"></select>
          <small class="muted">This supplier has more than one type — pick the one that applies to this order. It prints on the Supplier PO.</small>
        </label>
        <label>Material / Stone Type<input type="text" name="material_stone_type" placeholder="e.g., Black Granite" maxlength="150"></label>
        <label>Product Form <small class="muted">(from the lines' Sold as — prints on the Supplier PO; empty = not printed)</small><input type="text" name="product_form" maxlength="80" placeholder="e.g., Raw block" value="<?= htmlspecialchars((string) (\App\Repositories\OrderSupplierPoRepository::defaultProductForm((int) $order['id']) ?? '')) ?>"></label>
        <label>Grade<input type="text" name="grade" value="Grade A" placeholder="e.g. Grade A" maxlength="50"></label>
        <label>Surface Finish
          <select name="surface_finish">
            <option value="">—</option>
            <?php foreach ($surfaceFinishes as $o): ?>
              <option value="<?= htmlspecialchars($o['option_value']) ?>" <?= $o['is_default'] ? 'selected' : '' ?>><?= htmlspecialchars($o['option_value']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Dimensions<input type="text" name="dimensions" placeholder="e.g., 600 x 600 x 20 mm" maxlength="150"></label>
        <label>Dimensional Tolerance
          <select name="dimensional_tolerance">
            <option value="">—</option>
            <?php foreach ($dimensionalTolerances as $o): ?>
              <option value="<?= htmlspecialchars($o['option_value']) ?>" <?= $o['is_default'] ? 'selected' : '' ?>><?= htmlspecialchars($o['option_value']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Quantity<input type="text" name="quantity" data-spo-calc="quantity" placeholder="e.g., 500"></label>
        <label>Unit
          <select name="unit">
            <?php foreach ($units as $o): ?>
              <option value="<?= htmlspecialchars($o['option_value']) ?>" <?= $o['is_default'] ? 'selected' : '' ?>><?= htmlspecialchars($o['option_value']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Colour Reference<input type="text" name="colour_reference" placeholder="e.g., Jet Black" maxlength="150"></label>
        <label>Special Requirements/Instructions<input type="text" name="special_requirements" placeholder="e.g., Polished finish, edge chamfer"></label>
        <label>Unit Price (INR) <small class="muted">(auto-calculates Basic Value when multiplied by Quantity)</small><input type="text" name="unit_price_inr" data-spo-calc="unit_price_inr" placeholder="e.g., 450.00"></label>
        <label>Reason the price differs from the quote <small class="muted" data-spo-filled>(only when you change a quoted price)</small><textarea name="price_override_reason" rows="2" maxlength="500" data-required-if-differs="unit_price_inr|quoted_unit_price_inr" data-required-if-differs-message="You changed the quoted price — give the reason (at least 10 characters); it is kept with the PO." placeholder="e.g. Agreed ₹178,000 after negotiation on 13 Nov"></textarea></label>
        <label>Basic Value (INR) <small class="muted">(auto: Unit Price &times; Quantity)</small><input type="text" name="basic_value_inr" data-spo-calc="basic_value_inr" placeholder="e.g., 225000.00"></label>
        <label>GST Rate (%)
          <select name="gst_rate_pct" data-spo-calc="gst_rate_pct">
            <option value="">—</option>
            <?php foreach ($gstRates as $o): ?>
              <option value="<?= htmlspecialchars($o['option_value']) ?>" <?= $o['is_default'] ? 'selected' : '' ?>><?= htmlspecialchars($o['option_value']) ?>%</option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>GST Amount (INR) <small class="muted">(auto: Basic Value &times; GST Rate)</small><input type="text" name="gst_amount_inr" data-spo-calc="gst_amount_inr" placeholder="e.g. 1800.00"></label>
        <label>Total Payable (INR) <small class="muted">(auto: Basic Value + GST Amount)</small><input type="text" name="total_payable_inr" data-spo-calc="total_payable_inr" placeholder="e.g. 11800.00"></label>
        <label>Advance (%)<input type="text" name="advance_pct" data-spo-calc="advance_pct" placeholder="e.g., 30"></label>
        <label>Advance Amount (INR) <small class="muted">(auto: Total Payable &times; Advance %)</small><input type="text" name="advance_amount_inr" data-spo-calc="advance_amount_inr" placeholder="e.g. 150000.00"></label>
        <label>Balance Amount (INR) <small class="muted">(auto: Total Payable &minus; Advance Amount)</small><input type="text" name="balance_amount_inr" data-spo-calc="balance_amount_inr" placeholder="e.g. 250000.00"></label>
        <label>Delivery Location
          <select id="spo-delivery-location-select">
            <option value="">Choose…</option>
            <option value="__other__">Other (not listed) — specify</option>
          </select>
          <input type="text" id="spo-delivery-location-input" name="delivery_location" placeholder="Select a supplier first, or specify" style="display:none" maxlength="255">
        </label>
        <label>Required Delivery Date<input type="date" name="required_delivery_date"></label>
        <label>Packing Requirement<input type="text" name="packing_requirement" placeholder="e.g., Wooden crates, export packing" maxlength="255"></label>
        </div>
        <?= $stepBadge('7a') ?><button type="submit" class="btn-sm">Save Supplier PO Terms</button>
      </form>
      <?php endif; ?>
      <script>
      (function () {
        var form = document.getElementById('supplier-po-form');
        if (!form) { return; }
        var f = function (name) { return form.querySelector('[data-spo-calc="' + name + '"]'); };
        var num = function (el) { var v = parseFloat(el && el.value); return isNaN(v) ? 0 : v; };
        function recalc() {
          var unitPrice = num(f('unit_price_inr'));
          var quantity = num(f('quantity'));
          var basicValue = unitPrice * quantity;
          f('basic_value_inr').value = basicValue ? basicValue.toFixed(2) : '';

          var gstRatePct = num(f('gst_rate_pct'));
          var gstAmount = basicValue * (gstRatePct / 100);
          f('gst_amount_inr').value = basicValue ? gstAmount.toFixed(2) : '';

          var totalPayable = basicValue + gstAmount;
          f('total_payable_inr').value = basicValue ? totalPayable.toFixed(2) : '';

          // Owner decision (2026-10-27): 0% advance is a real choice — advance
          // 0.00 and the whole amount as the balance — not a blank field.
          var advancePct = num(f('advance_pct'));
          var pctEntered = !!f('advance_pct') && f('advance_pct').value.trim() !== '';
          var advanceAmount = totalPayable * (advancePct / 100);
          f('advance_amount_inr').value = totalPayable && pctEntered ? advanceAmount.toFixed(2) : '';
          f('balance_amount_inr').value = totalPayable && pctEntered ? (totalPayable - advanceAmount).toFixed(2) : '';
        }
        ['quantity', 'unit_price_inr', 'gst_rate_pct', 'advance_pct'].forEach(function (name) {
          var el = f(name);
          if (el) {
            el.addEventListener('input', recalc);
            el.addEventListener('change', recalc);
          }
        });

        // User-reported batch item 12: Delivery Location offers the
        // selected supplier's own factory addresses, repopulated here
        // whenever the Supplier changes, plus an "Other" free-text
        // fallback — same dropdown-with-other-fallback pattern as the
        // Incoterm fields on the client-facing intake forms.
        var supplierSelect = document.getElementById('spo-supplier-select');

        // A supplier can hold several types: when the selected one has more
        // than one, staff pick which applies to this order (it prints on the
        // Supplier PO). With one type it's recorded automatically.
        var typeField = document.getElementById('spo-supplier-type-field');
        var typeSelect = document.getElementById('spo-supplier-type-select');
        if (supplierSelect && typeField && typeSelect) {
          function repopulateTypeOptions() {
            var opt = supplierSelect.options[supplierSelect.selectedIndex];
            var types = [];
            try { types = opt && opt.dataset.types ? JSON.parse(opt.dataset.types) : []; } catch (e) { types = []; }
            typeSelect.innerHTML = '';
            if (types.length > 1) {
              var blank = document.createElement('option');
              blank.value = '';
              blank.textContent = 'Choose…';
              typeSelect.appendChild(blank);
            }
            types.forEach(function (t) {
              var o = document.createElement('option');
              o.value = t;
              o.textContent = t;
              typeSelect.appendChild(o);
            });
            var multiple = types.length > 1;
            typeField.style.display = multiple ? '' : 'none';
            typeSelect.required = multiple;
          }
          supplierSelect.addEventListener('change', repopulateTypeOptions);
          repopulateTypeOptions();
        }

        var deliverySelect = document.getElementById('spo-delivery-location-select');
        var deliveryInput = document.getElementById('spo-delivery-location-input');
        if (supplierSelect && deliverySelect && deliveryInput) {
          function applyDeliveryInput() {
            var isOther = deliverySelect.value === '__other__';
            deliveryInput.style.display = isOther ? '' : 'none';
            deliveryInput.readOnly = !isOther;
            if (!isOther) { deliveryInput.value = deliverySelect.value; }
          }
          function repopulateDeliveryOptions() {
            var opt = supplierSelect.options[supplierSelect.selectedIndex];
            var addresses = [];
            try { addresses = opt && opt.dataset.addresses ? JSON.parse(opt.dataset.addresses) : []; } catch (e) { addresses = []; }
            deliverySelect.innerHTML = '';
            var blank = document.createElement('option');
            blank.value = '';
            blank.textContent = 'Choose…';
            deliverySelect.appendChild(blank);
            addresses.forEach(function (addr) {
              var o = document.createElement('option');
              o.value = addr;
              o.textContent = addr;
              deliverySelect.appendChild(o);
            });
            var other = document.createElement('option');
            other.value = '__other__';
            other.textContent = 'Other (not listed) — specify';
            deliverySelect.appendChild(other);
            applyDeliveryInput();
          }
          supplierSelect.addEventListener('change', repopulateDeliveryOptions);
          deliverySelect.addEventListener('change', applyDeliveryInput);
          repopulateDeliveryOptions();
        }
      })();
      </script>
    <?php endif; ?>
  </details>

  <div class="step-group-connector">generate the actual Supplier PO document</div>

  <details class="step-card" id="step-7b-supplier-po-generate"<?= $subCardOpen('7', '7b') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('7', '7b')) ?><h2>Step 7b &middot; Generate Supplier PO</h2></summary>
    <?php if ($supplierPoLocked): ?>
      <p class="muted">Confirm buyer acknowledgement first to unlock this gate.</p>
    <?php elseif ($supplierPo): ?>
      <div class="kv-grid">
        <div><span class="k">Supplier</span><span class="v"><?= htmlspecialchars($supplierPo['supplier_legal_name']) ?></span></div>
        <div><span class="k">Supplier Type</span><span class="v"><?= htmlspecialchars($supplierPo['supplier_type'] ?? '—') ?></span></div>
        <div><span class="k">Supplier PO Ref</span><span class="v"><?= htmlspecialchars($supplierPo['supplier_po_reference']) ?></span></div>
        <div><span class="k">Material</span><span class="v"><?= htmlspecialchars($supplierPo['material_stone_type'] ?? '—') ?></span></div>
        <?php if (!empty($supplierPo['product_form'])): ?><div><span class="k">Product Form</span><span class="v"><?= htmlspecialchars((string) $supplierPo['product_form']) ?></span></div><?php endif; ?>
        <?php if ($sees['purchase']): ?><div><span class="k">Total Payable (INR)</span><span class="v"><?= htmlspecialchars($supplierPo['total_payable_inr'] ?? '—') ?></span></div><?php endif; ?>
        <div><span class="k">Status</span><span class="v"><?= htmlspecialchars($supplierPo['status']) ?></span></div>
      </div>
      <?php if ($canGenerateDocuments): // QA Round 5, R5-20 ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/documents/generate" style="display:inline" onsubmit="return confirmDocumentRegeneration(this);">
        <?= Csrf::field() ?>
        <input type="hidden" name="document_type" value="SUPPO">
        <label class="checkbox-row" style="display:inline-block; margin:0 6pt 0 0; font-weight:normal;"><input type="checkbox" name="generate_pdf" value="1" checked disabled> PDF</label><input type="hidden" name="generate_pdf" value="1">
        <label class="checkbox-row" style="display:inline-block; margin:0 6pt 0 0; font-weight:normal;"><input type="checkbox" name="generate_docx" value="1"> DOCX</label>
        <?= $stepBadge('7b') ?><button type="submit" class="<?= $__docBtnClass('SUPPO') ?>" data-loading-text="Generating…">Generate Supplier PO</button><?= $__docAlreadyNote('SUPPO') ?>
      </form>
      <?php endif; ?>
    <?php else: ?>
      <p class="muted">Save Supplier PO Terms first (Step 7a).</p>
    <?php endif; ?>
  </details>

  <div class="step-group-connector">once the supplier signs and returns it</div>

  <?php
    // Owner decision (2026-10-25), same as Step 4: attach the supplier's
    // signed acknowledgment BEFORE confirming the signature — the confirm
    // gate already refuses without one (WetSignatureGuardService::
    // supplierPoBlocked(), on by default).
  ?>
  <details class="step-card" id="step-7c-supplier-po-attach"<?= $subCardOpen('7', '7c') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('7', '7c')) ?><h2>Step 7c &middot; Attach Supplier PO Acknowledgment<?= $supplierPoCopyRequired ? '' : ' <small class="muted">(optional)</small>' ?></h2></summary>
    <?php if ($supplierPoLocked): ?>
      <p class="muted">Confirm buyer acknowledgement first to unlock this gate.</p>
    <?php elseif ($supplierPo): ?>
      <?php
        // Owner 2 Nov 2026 (point 13): the Supplier Link comes first, then the supplier's acknowledgment.
        // Owner request (2026-10-26, t4): the supplier can upload it themselves
        // through a no-login link (like the Buyer Action Link), and when they
        // never acknowledge, staff record that with a reason.
        $supplierActionTokenPlain = \App\Services\EncryptionService::decrypt($supplierPo['supplier_action_token_plain'] ?? null);
        $supplierActionLinkValid = !empty($supplierActionTokenPlain) && !empty($supplierPo['supplier_action_token_expires_at']) && strtotime((string) $supplierPo['supplier_action_token_expires_at']) > time();
      ?>
      <div class="supplier-action-link" style="margin-top:6px;">
        <p class="muted small"><strong>1. Send the Supplier Link first:</strong> a direct link (no login) where the supplier uploads their signed PO / acknowledgment — emailed to them when the PO has their email<?= !empty($supplierPo['supplier_email']) ? ' (' . htmlspecialchars((string) $supplierPo['supplier_email']) . ')' : '' ?>. You'll be notified when they upload.</p>
        <?php if ($supplierActionLinkValid): ?>
          <?php $supplierActionFullLink = rtrim(Env::get('APP_URL', ''), '/') . '/supplier-action/' . $supplierActionTokenPlain; ?>
          <div style="display:flex;gap:6px;align-items:center;margin-bottom:6px">
            <input type="text" readonly value="<?= htmlspecialchars($supplierActionFullLink) ?>" onclick="this.select()" data-focus-link style="flex:1;font-family:monospace;font-size:12px" aria-label="Supplier Action Link">
            <button type="button" class="btn-sm" onclick="navigator.clipboard.writeText('<?= htmlspecialchars($supplierActionFullLink, ENT_QUOTES) ?>'); this.textContent='Copied!'; setTimeout(() => this.textContent='Copy Link', 1500);">Copy Link</button>
          </div>
          <p class="muted small">Valid until <?= htmlspecialchars(Dates::human($supplierPo['supplier_action_token_expires_at'])) ?>.</p>
        <?php endif; ?>
        <?php if ($canManageSupplierPo): // QA Round 5, R5-20 ?>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/supplier-po/supplier-link" style="display:inline">
          <?= Csrf::field() ?>
          <button type="submit" class="btn-sm btn-secondary"><?= $supplierActionLinkValid ? 'Regenerate Supplier Link' : 'Generate Supplier Link' ?></button>
        </form>
        <?php endif; ?>
      </div>
      <p class="muted small" style="margin-top:10px;border-top:1px solid var(--line);padding-top:8px;"><strong>2. When the supplier has acknowledged:</strong> their upload appears below — or attach the signed PO / acknowledgment yourself.</p>
      <?php if (!empty($supplierPoDocuments)): ?>
        <table class="list" style="margin-top:8px">
          <tr><th>File</th><th>Uploaded</th><th></th></tr>
          <?php foreach ($supplierPoDocuments as $sd): ?>
            <tr>
              <td><?= htmlspecialchars($sd['original_filename']) ?></td>
              <td><?= htmlspecialchars($sd['uploaded_at']) ?></td>
              <td><?php if (\App\Services\MoneyVisibility::canSeeFile((int) $sd['file_id'])): // QA R7-N06: no link that would answer 403 ?><a href="/file-store/<?= (int) $sd['file_id'] ?>/download">Download</a><?php else: ?>Download<?php endif; ?></td>
            </tr>
          <?php endforeach; ?>
        </table>
      <?php endif; ?>
      <?php if ($canManageSupplierPo): // QA Round 5, R5-20 ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/supplier-po/documents" enctype="multipart/form-data" style="margin-top:6px">
        <?= Csrf::field() ?>
        <input type="file" name="document" required aria-label="Document">
        <?= $stepBadge('7c') ?><button type="submit" class="btn-sm">Attach Supplier PO Acknowledgment</button>
      </form>
      <?php endif; ?>
      <?php if (!empty($supplierPo['ack_skipped_at'])): ?>
        <p class="small" style="margin-top:8px;">&#10003; Recorded that the supplier did not acknowledge — <?= htmlspecialchars((string) $supplierPo['ack_skip_reason']) ?> <span class="muted">(<?= htmlspecialchars((string) $supplierPo['ack_skipped_at']) ?>)</span></p>
      <?php elseif (empty($supplierPoDocuments) && $supplierPo['status'] !== 'signed' && $canManageSupplierPo): ?>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/supplier-po/ack-skip" style="margin-top:8px;" data-confirm="Record that the supplier did not acknowledge this PO? Step 7d then opens without an acknowledgment on file.">
          <?= Csrf::field() ?>
          <label>Skip — supplier did not acknowledge <small class="muted">(reason required)</small>
            <input type="text" name="skip_reason" required minlength="<?= \App\Helpers\ReasonValidator::MIN_LENGTH ?>" placeholder="e.g. supplier confirmed by phone, will not sign">
          </label>
          <button type="submit" class="btn-sm">Skip Acknowledgment</button>
        </form>
      <?php endif; ?>
    <?php else: ?>
      <p class="muted">Save Supplier PO Terms first (Step 7a).</p>
    <?php endif; ?>
  </details>

  <div class="step-group-connector">then confirm it to complete Step 7</div>

  <details class="step-card" id="step-7d-supplier-po-signed"<?= $subCardOpen('7', '7d') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('7', '7d')) ?><h2>Step 7d &middot; Confirm Supplier Signed &amp; Returned PO</h2></summary>
    <?php if ($supplierPoLocked): ?>
      <p class="muted">Confirm buyer acknowledgement first to unlock this gate.</p>
    <?php elseif ($supplierPo && $supplierPo['status'] !== 'signed' && $suppoDocGenerated && $supplierPoCopyRequired && empty($supplierPoDocuments) && empty($supplierPo['ack_skipped_at'])): ?>
      <p class="muted">Attach the supplier's signed acknowledgment in Step 7c first (or send them the Supplier Link, or record that they did not acknowledge) &mdash; this step completes Step 7 and needs it on file.</p>
    <?php elseif ($supplierPo && $supplierPo['status'] !== 'signed' && $suppoDocGenerated): ?>
      <?php if ($canManageSupplierPo): ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/supplier-po/signed">
        <?= Csrf::field() ?>
        <?= $stageGateNotice(5, "confirm the supplier signed the PO") ?>
        <?= $stepBadge('7d') ?><button type="submit"<?= $stageGateDisabled(5) ?> class="btn-sm btn-success">Confirm Supplier Signed &amp; Returned PO (unlocks Stage 6)</button>
      </form>
      <?php else: ?>
      <p class="muted small">Waiting for Procurement to confirm the supplier signed and returned the PO.</p>
      <?php endif; ?>
    <?php elseif ($supplierPo && $supplierPo['status'] !== 'signed'): ?>
      <p class="muted small">Generate the Supplier PO document above before confirming the supplier's signature — they can't have signed and returned a document that was never sent.</p>
    <?php elseif ($supplierPo): ?>
      <p>Supplier has signed and returned the PO.</p>
    <?php else: ?>
      <p class="muted">Save Supplier PO Terms first (Step 7a).</p>
    <?php endif; ?>

  </details>

  <div class="step-group-connector">pay the supplier's advance</div>

  <details class="step-card" id="step-7e-supplier-advance-paid"<?= $subCardOpen('7', '7e') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('7', '7e')) ?><h2>Step 7e &middot; Supplier Advance Paid</h2></summary>
    <?php $renderSupplierPayment('advance'); ?>
  </details>

  </details>

  <details class="step-group" id="step-group-stage-production"<?= $stepCardOpen('8') ?>>
    <summary><?= $stepStatusIcon($stepStates['8']) ?><span class="step-group-num">STEP 8</span><h3>Production &amp; Estimated Shipment</h3></summary>

  <details class="step-card" id="step-production"<?= $stepCardOpen('8') ?>>
    <summary><?= $stepStatusIcon($stepStates['8']) ?><h2>Step 8a &middot; Production &amp; Estimated Shipment</h2></summary>
    <div class="kv-grid">
      <div><span class="k">Production Status</span><span class="v"><?= htmlspecialchars($order['production_status_text'] ?? 'Not yet commenced') ?></span></div>
      <div><span class="k">Est. Shipment</span><span class="v"><?= htmlspecialchars($order['est_shipment_date_text'] ?? 'To Be Confirmed') ?></span></div>
    </div>
    <p class="muted small">Every update here is logged<?php if ($canViewAuditLog): ?> — <a href="/orders/<?= (int) $order['id'] ?>/audit-log">view update history</a><?php endif; ?>. Changing the estimated shipment date notifies the client (order update + portal); the production status is for the team.</p>
    <?php if ($stage4 && $stage4['status'] !== 'locked' && (!$isLockedOrder || $canOverrideLockEdit)): ?>
      <?php if ($canManageSupplierPo): // QA Round 5, R5-20 ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/production-status">
        <?= Csrf::field() ?>
        <label>Production Status<input type="text" name="production_status_text" placeholder="e.g. Cutting and finishing in progress — 30% complete" maxlength="255"></label>
        <label>Estimated Shipment<input type="text" name="est_shipment_date_text" placeholder="e.g. Week of 15 October 2026" maxlength="255"></label>
        <label>Estimated Shipment Date <small class="muted">(drives the 7-day pre-shipment inspection reminder below)</small><input type="date" name="est_shipment_date" value="<?= htmlspecialchars($order['est_shipment_date'] ?? '') ?>"></label>
        <?php if ($isLockedOrder): ?>
          <?php // QA Round 5, R5-01: a locked order's production status is a locked-order edit. ?>
          <p class="notice notice-warning">This order is LOCKED (closed or marked lost). Changing its production status is logged as a locked-order edit override — a reason is required.</p>
          <label>Reason *<textarea name="reason" rows="2" required minlength="10" placeholder="Why is this changing after the order was closed?"></textarea></label>
        <?php endif; ?>
        <button type="submit" class="btn-sm"><?= $isLockedOrder ? 'Override &amp; Update' : 'Update' ?></button>
      </form>
      <?php endif; ?>
    <?php endif; ?>

    <?php // Gap list G-3 (owner, 1 Nov 2026): the inspection result — the Bill of Lading waits for a Passed one. ?>
    <?php if ($inspectionApplies): ?>
      <div id="step-8a-inspection" class="section">
        <h3 style="font-size:0.95em; margin-top:14px;">Pre-Shipment Inspection — result</h3>
        <?php if ($inspection): ?>
          <p><span class="badge <?= $inspection['result'] === 'passed' ? 'badge-active' : 'badge-lost' ?>"><?= $inspection['result'] === 'passed' ? 'Passed' : 'Failed' ?></span>
            on <?= htmlspecialchars(Dates::short((string) $inspection['inspected_on'])) ?> by <?= htmlspecialchars((string) $inspection['agency_name']) ?>
            <?php if (\App\Services\MoneyVisibility::canSeeFile((int) $inspection['report_file_id'])): ?> · <a href="/file-store/<?= (int) $inspection['report_file_id'] ?>/download">Report</a><?php endif; ?>
            <?php if (!empty($inspection['note'])): ?><br><small class="muted"><?= htmlspecialchars((string) $inspection['note']) ?></small><?php endif; ?></p>
        <?php else: ?>
          <p class="muted small">Not recorded yet. The Bill of Lading (Step 10f) waits for a Passed inspection; mark the inspection not applicable on the compliance checklist if this order has none.</p>
        <?php endif; ?>
        <?php if ($canManageShipping && $order['status'] === 'active' && ($inspection['result'] ?? null) !== 'passed'): ?>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/inspection-result" enctype="multipart/form-data" class="field-grid">
          <?= Csrf::field() ?>
          <label>Result *<select name="inspection_result" required><option value="">Choose…</option><option value="passed">Passed</option><option value="failed">Failed</option></select></label>
          <label>Inspected on *<input type="date" name="inspected_on" required max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>"></label>
          <label>Agency *<input type="text" name="agency_name" required minlength="2" maxlength="150" value="<?= htmlspecialchars((string) ($inspection['agency_name'] ?? ($orderInspectionFee['agency_name'] ?? ''))) ?>" placeholder="e.g. SGS India"></label>
          <label>Report (PDF or image) *<input type="file" name="inspection_report" required accept=".pdf,.jpg,.jpeg,.png"></label>
          <label style="grid-column:1/-1">Note <small class="muted">(required when failed: what failed)</small><textarea name="inspection_note" rows="2" maxlength="500" data-required-if="inspection_result=failed" data-required-if-message="Say what failed (at least 10 characters)." minlength="10" placeholder="e.g. Thickness out of tolerance on 3 slabs"></textarea></label>
          <div><button type="submit" class="btn-sm">Record Inspection Result</button></div>
        </form>
        <?php endif; ?>
      </div>
    <?php endif; ?>
    <?php if ($pendingInspectionTask && $canManageOrderFinancials): ?>
      <h3 style="font-size:0.95em; margin-top:14px;">3rd-Party Pre-Shipment Inspection (step 8a)</h3>
      <p class="muted small">This order has a Pre-Shipment Inspection on its Compliance Checklist (not marked not-applicable) — staff get reminded starting 7 days before the estimated shipment date above.</p>
      <p class="muted small">Recorded under <a href="#order-financials">Order Financials</a> (Step 12) → Costs, alongside this order's other costs.</p>
    <?php endif; ?>
  </details>

  </details>

  </details>

  <details class="phase-group" id="phase-shipment"<?= $phaseOpen('shipment') ?>>
    <?= $phaseSummary('shipment') ?>

  <?php
    // Owner decisions (2026-10-27): the logistics partners' bills — CHA,
    // transport, freight forwarder — on every incoterm. Runs alongside
    // Steps 9-11 and never locks them; on CFR/CIF orders a bill can be paid
    // only once the buyer's Debit Note payment has cleared (9d).
    $__logisticsBills = array_values(array_filter($vendorBills, static fn (array $b): bool => $b['vendor_kind'] === 'logistics'));
    $__logisticsUnpaid = count(array_filter($__logisticsBills, static fn (array $b): bool => !$b['settled']));
    $__logisticsStatus = $__logisticsBills !== [] && $__logisticsUnpaid === 0 ? 'done' : (in_array($currentUserStep, ['9', '10', '11'], true) ? 'current' : 'locked');
  ?>
  <?php // Owner decision (2 Nov 2026): Logistics sees the card (view_logistics_costs) and adds bills (manage_logistics_bills); Accounts pays them. ?>
  <?php if ($canManageSupplierPayments || $canManageOrderFinancials || $sees['logistics']): ?>
  <details class="step-card step-card-parallel" id="logistics-bills"<?= in_array($currentUserStep, ['9', '10', '11'], true) && ($__logisticsBills === [] || $__logisticsUnpaid > 0) ? ' open' : '' ?>>
    <summary><?= $stepStatusIcon($__logisticsStatus) ?><h2>Logistics Partner Bills &amp; Payments — CHA · Transport · Freight Forwarder<?php if ($__logisticsUnpaid > 0): ?> <small class="muted">(<?= $__logisticsUnpaid ?> unpaid)</small><?php endif; ?></h2></summary>
    <p class="muted small">One row per bill from the partner — a partner doing both CHA and transport can send one combined bill or separate bills. Runs alongside Steps 9–11 and never locks them.<?= $isFob ? '' : ' On this ' . htmlspecialchars((string) $order['incoterm_code']) . ' order an Advance bill can be paid any time; the Final bill once the buyer\'s Debit Note payment has cleared (Step 9d).' ?> Bills go into the order's financials (Step 12) automatically.</p>
    <p class="small pay-guide-link"><a href="/help/supplier-logistics-payments#guide-c" target="_blank" rel="noopener">How to fill this — step-by-step guide with screenshots</a></p>
    <?php $renderVendorBills($__logisticsBills, true, $canManageSupplierPayments, $logisticsPaymentBlocked, static fn (array $b): string => $vendorBillPayTo($logisticsBanks[(int) $b['logistics_partner_id']] ?? null, '/logistics-partners/' . (int) $b['logistics_partner_id'] . '/edit', $canManageLogisticsPartners), null, [], $canManageLogisticsBills); ?>
    <?php if ($canManageLogisticsBills): ?>
    <?php $__activePartners = array_values(array_filter($logisticsPartners, static fn (array $lp): bool => !empty($lp['is_active']))); ?>
    <details class="vendor-bill-add"<?= $__logisticsBills === [] ? ' open' : '' ?>>
      <summary class="small"><strong>+ Add a bill</strong></summary>
      <?php if ($__activePartners === []): ?>
        <p class="muted small">No logistics partners in the directory yet — <a href="/logistics-partners/create" target="_blank" rel="noopener">add one</a>.</p>
      <?php else: ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/vendor-bills/logistics" enctype="multipart/form-data" class="field-grid">
        <?= Csrf::field() ?>
        <label>Logistics partner *
          <select name="logistics_partner_id" required>
            <option value="">Choose…</option>
            <?php foreach ($__activePartners as $lp): ?>
              <option value="<?= (int) $lp['id'] ?>"><?= htmlspecialchars((string) $lp['partner_name']) ?> (<?= htmlspecialchars(\App\Repositories\LogisticsPartnerRepository::SERVICE_TYPES[$lp['service_type']] ?? (string) $lp['service_type']) ?>)</option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>For *
          <select name="bill_for" required>
            <option value="">Choose…</option>
            <?php foreach (\App\Repositories\OrderVendorBillRepository::LOGISTICS_SERVICES as $__key => $__label): ?><option value="<?= htmlspecialchars($__key) ?>"><?= htmlspecialchars($__label) ?></option><?php endforeach; ?>
          </select>
        </label>
        <?php // Owner decision (2026-10-27): an Advance can be paid any time; the Final bill waits for Step 9d on CFR/CIF. ?>
        <label>Payment *
          <select name="payment_kind" required>
            <option value="">Choose…</option>
            <option value="advance">Advance — paid before the service</option>
            <option value="final">Final — against the completed service</option>
          </select>
          <small class="muted"><?= $isFob ? 'Advance and Final bills can both be paid any time on an FOB order.' : 'An Advance bill can be paid any time; a Final bill waits for Step 9d.' ?> Advance = a Proforma / advance request; Final = the Tax invoice / final bill.</small>
        </label>
        <?php // Owner decision 2026-10-29 (CA advice): a road transporter (GTA) that charges no GST is booked under reverse charge. ?>
        <label data-show-when="bill_for=transport">GST on this bill *
          <select name="gst_charge" required>
            <option value="">Choose…</option>
            <option value="forward">Charged on the bill</option>
            <option value="reverse">Reverse charge — no GST on the bill</option>
          </select>
          <small class="muted">Reverse charge: the bill shows no GST; we pay 5% to the government and claim it back. Pick GST rate 0% below.</small>
        </label>
        <?php $vendorBillFields('invoice', array_values(array_filter($__logisticsBills, static fn (array $b): bool => $b['doc_kind'] === 'proforma' && $b['replaced_by'] === null)), null, ['hint' => 'The amount before GST printed on the partner\'s bill (e.g. the CHA, transport or freight charge without GST).']); ?>
        <div><button type="submit" class="btn-sm">Add Bill</button></div>
        <script>/* Owner decision (3 Nov 2026): Payment Advance => Proforma / advance request; Final => Tax invoice / final bill. */(function(){var f=document.currentScript.parentNode;var s=f.querySelector('select[name="payment_kind"]');if(!s)return;function sync(){var want=s.value==='advance'?'proforma':'invoice';f.querySelectorAll('input[name="doc_kind"]').forEach(function(r){r.disabled=r.value!==want;if(r.value===want&&!r.checked){r.checked=true;r.dispatchEvent(new Event('change',{bubbles:true}));}});}s.addEventListener('change',sync);sync();})();</script>
      </form>
      <?php endif; ?>
    </details>
    <?php endif; ?>
  </details>
  <?php endif; ?>

  <?php if ($isFob): ?>
  <?php // FOB: the buyer arranges and pays freight, so this whole step never applies — shown greyed out, with nothing to expand. ?>
  <div class="step-group step-group-disabled" id="step-group-stage-6" aria-disabled="true" title="Not applicable — FOB order: the buyer arranges and pays freight directly.">
    <div class="step-group-head"><?= $stepStatusIcon($stepStates['9']) ?><span class="step-group-num">STEP 9</span><h3>Freight Payment</h3><span class="step-group-na">Not applicable — FOB</span></div>
  </div>
  <?php else: ?>
  <?php $freightLocked = !$stage6 || $stage6['status'] === 'locked'; ?>

  <details class="step-group" id="step-group-stage-6"<?= $stepCardOpen('9') ?>>
    <summary><?= $stepStatusIcon($stepStates['9']) ?><span class="step-group-num">STEP 9</span><h3>Freight Payment</h3></summary>

  <details class="step-card" id="step-9a-freight-terms"<?= $subCardOpen('9', '9a') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('9', '9a')) ?><h2>Step 9a &middot; Save Freight Terms</h2></summary>
    <?php if ($freightLocked): ?>
      <p class="muted">Confirm the Supplier PO is signed first to unlock this gate.</p>
    <?php elseif (!$freight): ?>
      <?php if ($canManageShipping): // QA Round 5, R5-20 ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/freight-terms">
        <?= Csrf::field() ?>
        <label>Confirmed Freight Rate<input type="text" name="confirmed_freight_rate" placeholder="e.g. 950.00"></label>
        <?php if (strtoupper((string) ($order['incoterm_code'] ?? '')) === 'CIF'): // Q-R5-2: only a CIF seller insures ?>
        <label>Insurance Amount (CIF only) *<input type="text" name="insurance_amount" required inputmode="decimal" pattern="\d+(\.\d{1,2})?" data-max-decimals="2" placeholder="e.g. 120.00 (0 if none)" value="<?= htmlspecialchars((string) ($order['indicative_insurance_amount'] ?? '')) ?>"></label><?php /* QA R11-N03: pre-filled with the order's calculated insurance (D-405) */ ?>
        <?php endif; ?>
        <?php // Owner request (2026-10-27): the forwarder comes from the Logistics Partners directory, like the supplier in 7a. ?>
        <label>Freight Forwarder (Logistics Partner) *
          <?php $__suggestedForwarder = \App\Repositories\LogisticsPartnerRepository::suggestedForwarderId($freight ?: null, $vendorBills, $logisticsPartners); // owner request (2 Nov 2026) ?>
          <select name="freight_forwarder_partner_id" required>
            <option value="">Choose a logistics partner…</option>
            <?php foreach ($logisticsPartners as $lp): ?>
              <option value="<?= (int) $lp['id'] ?>"<?= (int) $lp['id'] === $__suggestedForwarder ? ' selected' : '' ?>><?= htmlspecialchars($lp['partner_name']) ?> (<?= htmlspecialchars(\App\Repositories\LogisticsPartnerRepository::SERVICE_TYPES[$lp['service_type']] ?? $lp['service_type']) ?>)</option>
            <?php endforeach; ?>
          </select>
        </label>
        <?php if ($__suggestedForwarder !== null): ?><p class="muted small bill-prefill-hint">Pre-selected: the logistics partner already used on this order — change it if a different forwarder carries the freight.</p><?php endif; ?>
        <p class="muted small">Partners come from the Logistics Partners directory<?php if ($canManageLogisticsPartners): ?> — <a href="/logistics-partners/create" target="_blank" rel="noopener">add one</a> (opens in a new tab; reload this page afterwards)<?php else: ?> — ask an Admin/MD/ED to add one there<?php endif; ?>. Their name and contact are copied onto this order.</p>
        <?= $stepBadge('9a') ?><button type="submit" class="btn-sm">Save Freight Terms</button>
      </form>
      <?php endif; ?>
    <?php else: ?>
      <div class="kv-grid">
        <?php if ($sees['logistics'] || $sees['selling']): ?>
        <div><span class="k">Confirmed Rate</span><span class="v"><?= $freight['confirmed_freight_rate'] !== null ? htmlspecialchars($freight['confirmed_freight_rate']) . ' ' . htmlspecialchars($order['currency_code'] ?? '') : '—' ?></span></div>
        <div><span class="k">Insurance</span><span class="v"><?= strtoupper((string) ($order['incoterm_code'] ?? '')) !== 'CIF' ? 'NIL — buyer arranges insurance' : ($freight['insurance_amount'] !== null ? htmlspecialchars($freight['insurance_amount']) . ' ' . htmlspecialchars($order['currency_code'] ?? '') : 'NIL') ?></span></div>
        <?php endif; ?>
        <div><span class="k">Forwarder</span><span class="v"><?= htmlspecialchars($freight['freight_forwarder_name'] ?? '—') ?></span></div>
        <div><span class="k">Forwarder Contact</span><span class="v"><?= htmlspecialchars($freight['freight_forwarder_contact'] ?? '—') ?></span></div>
      </div>
      <p class="muted small">Terms already saved — see Step 9b to generate the debit note.</p>
    <?php endif; ?>
  </details>

  <div class="step-group-connector">generates the debit note for the buyer</div>

  <details class="step-card" id="step-9b-freight-debit-note"<?= $subCardOpen('9', '9b') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('9', '9b')) ?><h2>Step 9b &middot; Generate Debit Note</h2></summary>
    <?php if ($freightLocked): ?>
      <p class="muted">Confirm the Supplier PO is signed first to unlock this gate.</p>
    <?php elseif (!$freight): ?>
      <p class="muted">Save Freight Terms first (Step 9a).</p>
    <?php else: ?>
      <?php if ($canGenerateDocuments): // QA Round 5, R5-20 ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/documents/generate" style="display:inline" onsubmit="return confirmDocumentRegeneration(this);">
        <?= Csrf::field() ?>
        <input type="hidden" name="document_type" value="FDN">
        <label class="checkbox-row" style="display:inline-block; margin:0 6pt 0 0; font-weight:normal;"><input type="checkbox" name="generate_pdf" value="1" checked disabled> PDF</label><input type="hidden" name="generate_pdf" value="1">
        <label class="checkbox-row" style="display:inline-block; margin:0 6pt 0 0; font-weight:normal;"><input type="checkbox" name="generate_docx" value="1"> DOCX</label>
        <?= $stepBadge('9b') ?><button type="submit" class="<?= $__docBtnClass('FDN') ?>" data-loading-text="Generating…">Generate Debit Note</button><?= $__docAlreadyNote('FDN') ?>
      </form>
      <?php endif; ?>
    <?php endif; ?>
  </details>

  <div class="step-group-connector">once their payment lands</div>

  <details class="step-card" id="step-9c-freight-remittance"<?= $subCardOpen('9', '9c') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('9', '9c')) ?><h2>Step 9c &middot; Record Freight Remittance</h2></summary>
    <?php $renderReceipts('freight'); ?>
    <?php if (!$freightCleared) { $renderPaymentActionLink('freight', 'step-9c-freight-remittance'); } ?>
    <?php if ($freightLocked): ?>
      <p class="muted">Confirm the Supplier PO is signed first to unlock this gate.</p>
    <?php elseif (!$freight): ?>
      <p class="muted">Save Freight Terms first (Step 9a).</p>
    <?php elseif (!$freightCleared && (!$payment || $payment['freight_remittance_received_at'] === null) && !$canManagePayments): ?>
      <p class="muted">Waiting for the buyer's freight remittance (recorded by Sales / Accounts).</p>
    <?php elseif (!$freightCleared && $canManagePayments): ?>
      <?php if ($payment && $payment['freight_remittance_received_at'] !== null): ?><?= $remittanceRecordedNote('freight', 'Next: Step 9d — mark it cleared once the bank confirms, or record another receipt below if the buyer paid in parts.') ?><?php endif; ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/payment/freight">
        <?= Csrf::field() ?>
        <label>Freight Amount Received * <small class="muted">(in <?= htmlspecialchars($order['currency_code'] ?? '') ?>)</small><input type="text" name="freight_amount" required data-remit-amount placeholder="e.g. 950.00"></label>
        <?php $rd = ['label' => 'Freight', 'due' => (float) (\App\Services\PartPaymentService::expected((int) $order['id'], 'freight') ?? 0.0), 'so_far' => \App\Services\PartPaymentService::receivedTotal((int) $order['id'], 'freight'), 'currency' => (string) ($order['currency_code'] ?? ''), 'max_pct' => \App\Services\RemittanceDifference::maxBankChargesPct()]; require __DIR__ . '/_remittance_difference.php'; ?>
        <label>Received On<input type="date" name="freight_received_at" value="<?= date('Y-m-d') ?>"></label>
          <?php $ri = ['prefix' => 'freight_', 'currency' => (string) ($order['currency_code'] ?? '')]; require __DIR__ . '/_remittance_inr.php'; ?>
          <label>Bank reference * <small class="muted">(SWIFT / UTR / reference on the bank's credit advice)</small><input type="text" name="freight_bank_reference" required minlength="4" maxlength="100" pattern="[A-Za-z0-9][A-Za-z0-9 .\/_#:\(\)\-]*" placeholder="e.g. HDFCN26304123456"><small class="muted">Lets anyone match this payment to the bank statement later. It goes into the payment's description here and in Zoho Books.</small></label>
          <p class="muted small remit-statement" data-remit-statement data-currency="<?= htmlspecialchars($order['currency_code'] ?? '') ?>"></p>
        <?= $stepBadge('9c') ?><button type="submit" class="btn-sm"><?= $payment && $payment['freight_remittance_received_at'] !== null ? 'Record Another Freight Receipt' : 'Record Freight Remittance' ?></button>
      </form>
      <?php if ($payment && $payment['freight_remittance_received_at'] !== null) { $renderInrActualWidget('freight', 'Freight Payment'); $renderExchangeRateWidget('freight', 'Freight Payment'); } ?>
    <?php else: ?>
      <?= $remittanceRecordedNote('freight', 'Next: Step 9d — mark it cleared once the bank confirms.') ?>
      <?php $renderInrActualWidget('freight', 'Freight Payment'); ?>
      <?php $renderExchangeRateWidget('freight', 'Freight Payment'); ?>
    <?php endif; ?>
  </details>

  <div class="step-group-connector">after funds are confirmed cleared</div>

  <details class="step-card" id="step-9d-freight-clear"<?= $subCardOpen('9', '9d') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('9', '9d')) ?><h2>Step 9d &middot; Mark Freight Cleared</h2></summary>
    <?php if ($freightLocked): ?>
      <p class="muted">Confirm the Supplier PO is signed first to unlock this gate.</p>
    <?php elseif (!$freight): ?>
      <p class="muted">Save Freight Terms first (Step 9a).</p>
    <?php elseif ($freightCleared): ?>
      <p>Freight payment already cleared.</p>
    <?php elseif ($payment && $payment['freight_remittance_received_at'] !== null && !$canClearPayments): ?>
      <p class="muted">Waiting for Accounts to confirm the freight money has cleared.</p>
    <?php elseif ($payment && $payment['freight_remittance_received_at'] !== null): ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/payment/freight/clear" onsubmit="return confirm('Mark the freight payment cleared? This unlocks Stage 7 — confirm the funds have actually landed first.');">
        <?= Csrf::field() ?>
        <label>Cleared On<input type="date" name="freight_cleared_at" value="<?= date('Y-m-d') ?>"></label>
        <?= $shortReasonField('freight') ?>
        <?= $stageGateNotice(6, "mark the freight cleared") ?>
        <?= $stepBadge('9d') ?><button type="submit"<?= $stageGateDisabled(6) ?> class="btn-sm btn-success">Mark Freight Cleared (unlocks Stage 7)</button>
      </form>
    <?php else: ?>
      <p class="muted">Record the freight remittance first (Step 9c).</p>
    <?php endif; ?>
  </details>

  </details>
  <?php endif; ?>

  <?php $packingLocked = !$stage7 || $stage7['status'] === 'locked'; ?>

  <details class="step-group" id="step-group-stage-7"<?= $stepCardOpen('10') ?>>
    <summary><?= $stepStatusIcon($stepStates['10']) ?><span class="step-group-num">STEP 10</span><h3>Packing &amp; BL Instruction</h3></summary>

  <?php $renderComplianceCard('shipment', '10'); ?>

  <details class="step-card" id="step-10a-supplier-balance-paid"<?= $subCardOpen('10', '10a') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('10', '10a')) ?><h2>Step 10a &middot; Supplier Balance Paid <small class="muted">(before packing)</small></h2></summary>
    <?php $renderSupplierPayment('balance'); ?>
  </details>

  <div class="step-group-connector">material paid for — pack it</div>

  <details class="step-card" id="step-10b-packing"<?= $subCardOpen('10', '10b') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('10', '10b')) ?><h2>Step 10b &middot; Save Packing &amp; Crates</h2></summary>
    <?php if ($packingLocked): ?>
      <p class="muted"><?= $isFob ? 'Confirm the Supplier PO is signed first' : 'Clear the freight payment first' ?> to unlock this gate.</p>
    <?php else: ?>
      <?php
        $orderedSummary = \App\Repositories\OrderProductRepository::orderedQuantitySummary((int) $order['id']);
        // D-262: the tolerance frozen with the order once its PI is approved, else today's setting.
        $shortfallTolerance = ($order['quantity_tolerance_pct'] ?? null) !== null
            ? rtrim(rtrim((string) $order['quantity_tolerance_pct'], '0'), '.')
            : (\App\Repositories\CompanySettingsRepository::get('quantity_shortfall_tolerance_pct') ?? '5');
      ?>
      <?php if ($orderedSummary['comparable']): ?>
        <p class="muted small">Ordered quantity: <strong><?= htmlspecialchars(rtrim(rtrim(number_format((float) $orderedSummary['total'], 3), '0'), '.')) ?> <?= htmlspecialchars((string) $orderedSummary['unit']) ?></strong> &middot; Shortfall tolerance: <strong><?= htmlspecialchars($shortfallTolerance) ?>%</strong> — the shortfall below is computed automatically from this. A shortfall over tolerance is blocked until the buyer's written approval is uploaded.</p>
      <?php else: ?>
        <p class="muted small">Ordered quantity can't be automatically compared for this order (mixed units across product lines, or quantity not yet confirmed) — enter Shortfall % manually below.</p>
      <?php endif; ?>
      <?php if (!empty($packing['buyer_approval_file_id'])): ?>
        <p class="muted small">&#9989; Buyer's written approval of the quantity shortfall is on file (recorded <?= htmlspecialchars((string) ($packing['shortfall_notice_recorded_at'] ?? '')) ?>).</p>
      <?php endif; ?>
      <?php if ($canManageShipping): // QA Round 5, R5-20 ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/packing" enctype="multipart/form-data">
        <?= Csrf::field() ?>
        <div class="kv-grid">
          <label>Actual Quantity Packed<input type="text" name="actual_quantity_packed" value="<?= htmlspecialchars((string) ($packing['actual_quantity_packed'] ?? '')) ?>" placeholder="e.g. 98"></label>
          <label>Actual Quantity Unit
            <?php $__packingUnit = $packing['actual_quantity_unit'] ?? ($orderedSummary['comparable'] ? $orderedSummary['unit'] : ''); ?>
            <select name="actual_quantity_unit">
              <option value="">Choose…</option>
              <?php foreach ($units as $__u): ?>
                <option value="<?= htmlspecialchars($__u['option_value']) ?>" <?= ($__packingUnit === $__u['option_value']) ? 'selected' : '' ?>><?= htmlspecialchars($__u['option_value']) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label>Crate Count<input type="text" name="crate_count" value="<?= htmlspecialchars((string) ($packing['crate_count'] ?? '')) ?>" placeholder="e.g. 12"></label>
          <label>Total Net Weight (kg)<input type="text" name="total_net_weight_kg" value="<?= htmlspecialchars((string) ($packing['total_net_weight_kg'] ?? '')) ?>" placeholder="e.g. 23500"></label>
          <label>Total Gross Weight (kg)<input type="text" name="total_gross_weight_kg" value="<?= htmlspecialchars((string) ($packing['total_gross_weight_kg'] ?? '')) ?>" placeholder="e.g. 24000"></label>
          <label>Total CBM (m&sup3;)<input type="text" name="total_cbm" value="<?= htmlspecialchars((string) ($packing['total_cbm'] ?? '')) ?>" placeholder="e.g. 28.5"></label>
          <label>Packing Date<input type="date" name="packing_date" value="<?= htmlspecialchars((string) ($packing['packing_date'] ?? '')) ?>"></label>
          <label>Shortfall % <?= $orderedSummary['comparable'] ? '(auto-computed — this field is ignored when the ordered quantity is comparable)' : '' ?><input type="text" name="shortfall_pct" value="<?= htmlspecialchars((string) ($packing['shortfall_pct'] ?? '')) ?>" placeholder="e.g. 2.5" <?= $orderedSummary['comparable'] ? 'readonly' : '' ?>></label>
          <label>Buyer's Written Approval of Shortfall <small class="muted">(required only if the shortfall exceeds tolerance)</small><input type="file" name="buyer_approval" accept=".pdf,.jpg,.jpeg,.png,.eml,.msg"></label>
        </div>

        <p class="muted small">Crate-level breakdown (add one row per physical crate). Pick the crate's product from this order — its HS code comes from the product record and cannot be typed here.</p>
        <table class="list">
          <tr><th>Crate No.</th><th>Marks &amp; Numbers</th><th>Product</th><th>L×W×H (cm)</th><th>Pcs</th><th>Net (kg)</th><th>Gross (kg)</th><th>CBM</th><th>HS Code</th></tr>
          <?php $existingCrates = $crates ?: [[], [], []]; foreach ($existingCrates as $c): ?>
          <tr>
            <td><input type="text" name="crate_no[]" value="<?= htmlspecialchars($c['crate_no'] ?? '') ?>" style="width:70px;" placeholder="e.g. 1" aria-label="Crate no" maxlength="20"></td>
            <td><input type="text" name="crate_marks_numbers[]" value="<?= htmlspecialchars($c['marks_numbers'] ?? '') ?>" style="width:130px;" placeholder="e.g. NX/01-12" aria-label="Crate marks numbers"></td>
            <td><?php $__crateProduct = (string) ($c['product_description'] ?? ''); $__crateKnown = in_array($__crateProduct, array_map(static fn(array $p): string => (string) $p['description'], $products), true); ?>
              <select name="crate_product_description[]" data-crate-product style="width:160px;" aria-label="Crate product description">
                <option value="" data-hs="">Choose a product…</option>
                <?php foreach ($products as $__p): ?>
                <option value="<?= htmlspecialchars((string) $__p['description']) ?>" data-hs="<?= htmlspecialchars((string) $__p['hs_code']) ?>" <?= $__crateProduct === (string) $__p['description'] ? 'selected' : '' ?>><?= htmlspecialchars(mb_strimwidth((string) $__p['description'], 0, 60, '…')) ?></option>
                <?php endforeach; ?>
                <?php if ($__crateProduct !== '' && !$__crateKnown): ?><option value="<?= htmlspecialchars($__crateProduct) ?>" data-hs="<?= htmlspecialchars((string) ($c['hs_code'] ?? '')) ?>" selected><?= htmlspecialchars($__crateProduct) ?> (earlier entry)</option><?php endif; ?>
              </select></td>
            <td><input type="text" name="crate_dimensions[]" value="<?= htmlspecialchars($c['dimensions_lwh_cm'] ?? '') ?>" style="width:80px;" placeholder="e.g. 120 x 80 x 90 cm" aria-label="Crate dimensions"></td>
            <td><input type="text" name="crate_pcs[]" value="<?= htmlspecialchars((string) ($c['pcs'] ?? '')) ?>" style="width:50px;" placeholder="e.g. 20" aria-label="Crate pcs"></td>
            <td><input type="text" name="crate_net_weight_kg[]" value="<?= htmlspecialchars((string) ($c['net_weight_kg'] ?? '')) ?>" style="width:70px;" placeholder="e.g. 800" aria-label="Crate net weight kg"></td>
            <td><input type="text" name="crate_gross_weight_kg[]" value="<?= htmlspecialchars((string) ($c['gross_weight_kg'] ?? '')) ?>" style="width:70px;" placeholder="e.g. 850" aria-label="Crate gross weight kg"></td>
            <td><input type="text" name="crate_cbm[]" value="<?= htmlspecialchars((string) ($c['cbm'] ?? '')) ?>" style="width:60px;" placeholder="e.g. 1.25" aria-label="Crate cbm"></td>
            <td><input type="text" aria-label="HS code" value="<?= htmlspecialchars($c['hs_code'] ?? '') ?>" data-crate-hs readonly tabindex="-1" title="Taken from the product's HS code" style="width:70px;"></td>
          </tr>
          <?php endforeach; ?>
        </table>
        <?= $stepBadge('10b') ?><button type="submit" class="btn-sm">Save Packing &amp; Crates</button>
      </form>
      <?php endif; ?>
    <?php endif; ?>
  </details>

  <div class="step-group-connector">generate the Packing List from those figures</div>

  <details class="step-card" id="step-10c-packing-list"<?= $subCardOpen('10', '10c') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('10', '10c')) ?><h2>Step 10c &middot; Generate Packing List</h2></summary>
    <?php if ($packingLocked): ?>
      <p class="muted"><?= $isFob ? 'Confirm the Supplier PO is signed first' : 'Clear the freight payment first' ?> to unlock this gate.</p>
    <?php elseif ($packing): ?>
      <?php if ($canGenerateDocuments): // QA Round 5, R5-20 ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/documents/generate" style="display:inline" onsubmit="return confirmDocumentRegeneration(this);">
        <?= Csrf::field() ?>
        <input type="hidden" name="document_type" value="PL">
        <label class="checkbox-row" style="display:inline-block; margin:0 6pt 0 0; font-weight:normal;"><input type="checkbox" name="generate_pdf" value="1" checked disabled> PDF</label><input type="hidden" name="generate_pdf" value="1">
        <label class="checkbox-row" style="display:inline-block; margin:0 6pt 0 0; font-weight:normal;"><input type="checkbox" name="generate_docx" value="1"> DOCX</label>
        <?= $stepBadge('10c') ?><button type="submit" class="<?= $__docBtnClass('PL') ?>" data-loading-text="Generating…">Generate Packing List</button><?= $__docAlreadyNote('PL') ?>
      </form>
      <?php endif; ?>
    <?php else: ?>
      <p class="muted">Save Packing &amp; Crates first (Step 10b).</p>
    <?php endif; ?>
  </details>

  <div class="step-group-connector">once the vessel/sailing is confirmed</div>

  <details class="step-card" id="step-10d-shipping-details"<?= $subCardOpen('10', '10d') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('10', '10d')) ?><h2>Step 10d &middot; Save Shipping Details</h2></summary>
    <?php if ($packingLocked): ?>
      <p class="muted"><?= $isFob ? 'Confirm the Supplier PO is signed first' : 'Clear the freight payment first' ?> to unlock this gate.</p>
    <?php else: ?>
      <?php if ($canManageShipping): // QA Round 5, R5-20 ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/shipping">
        <?= Csrf::field() ?>
        <div class="kv-grid">
          <label>Shipping Line<input type="text" name="shipping_line" value="<?= htmlspecialchars($shipping['shipping_line'] ?? '') ?>" placeholder="e.g. Maersk" maxlength="150"></label>
          <label>Vessel Name<input type="text" name="vessel_name" value="<?= htmlspecialchars($shipping['vessel_name'] ?? '') ?>" placeholder="e.g. MSC Gulsun" maxlength="150"></label>
          <label>Voyage Number<input type="text" name="voyage_number" value="<?= htmlspecialchars($shipping['voyage_number'] ?? '') ?>" placeholder="e.g. 645W" maxlength="50"></label>
          <label>ETD <small class="muted">(Estimated Time of Departure)</small><input type="date" name="etd" value="<?= htmlspecialchars($shipping['etd'] ?? '') ?>"></label>
          <label>ETA <small class="muted">(Estimated Time of Arrival)</small><input type="date" name="eta" value="<?= htmlspecialchars($shipping['eta'] ?? '') ?>"></label>
          <label>Container Type
            <select name="ship_container_type">
              <option value="">— To Be Confirmed —</option>
              <?php $shipContainerType = $shipping['container_type'] ?? $order['container_type'] ?? ''; ?>
              <?php foreach ($containerTypes as $o): ?>
                <option value="<?= htmlspecialchars($o['option_value']) ?>" <?= ($shipContainerType === $o['option_value']) ? 'selected' : '' ?>><?= htmlspecialchars($o['option_value']) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label>Number of Containers<input type="number" name="container_count" min="1" step="1" value="<?= htmlspecialchars((string) ($shipping['container_count'] ?? '')) ?>" placeholder="e.g. 1"></label>
          <label>Container No.<input type="text" name="container_no" value="<?= htmlspecialchars($shipping['container_no'] ?? '') ?>" placeholder="e.g. MSKU1234567" maxlength="50"></label>
          <label>Seal No.<input type="text" name="seal_no" value="<?= htmlspecialchars($shipping['seal_no'] ?? '') ?>" placeholder="e.g. SL123456" maxlength="50"></label>
        </div>
        <?= $stepBadge('10d') ?><button type="submit" class="btn-sm">Save Shipping Details</button>
      </form>
      <?php endif; ?>
    <?php endif; ?>
  </details>

  <div class="step-group-connector">tell the CHA / shipping line how to issue the BL</div>

  <details class="step-card" id="step-10e-bl-instruction"<?= $subCardOpen('10', '10e') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('10', '10e')) ?><h2>Step 10e &middot; Generate BL Instruction Sheet</h2></summary>
    <?php if ($packingLocked): ?>
      <p class="muted"><?= $isFob ? 'Confirm the Supplier PO is signed first' : 'Clear the freight payment first' ?> to unlock this gate.</p>
    <?php elseif ($shipping): ?>
      <h3 style="font-size:0.95em; margin-top:0;">BL Instruction Sheet (for your CHA / shipping line)</h3>
      <details class="how-it-works" data-step-note><summary>How it works</summary><p class="muted small">Generates the shipping-booking worksheet your CHA or shipping line needs before confirming the BL booking — shipper, consignee/notify party, shipment and container details from above, cargo description from the order's products, and the mandatory BL-type instruction from Settings. Review the Shipping and Packing details above first; anything left blank there shows as "To Be Confirmed" on the sheet.</p></details>
      <?php if ($canGenerateDocuments): // QA Round 5, R5-20 ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/documents/generate" style="display:inline" onsubmit="return confirmDocumentRegeneration(this);">
        <?= Csrf::field() ?>
        <input type="hidden" name="document_type" value="BLI">
        <label class="checkbox-row" style="display:inline-block; margin:0 6pt 0 0; font-weight:normal;"><input type="checkbox" name="generate_pdf" value="1" checked disabled> PDF</label><input type="hidden" name="generate_pdf" value="1">
        <label class="checkbox-row" style="display:inline-block; margin:0 6pt 0 0; font-weight:normal;"><input type="checkbox" name="generate_docx" value="1"> DOCX</label>
        <?= $stepBadge('10e') ?><button type="submit" class="<?= $__docBtnClass('BLI') ?>" data-loading-text="Generating…">Generate BL Instruction Sheet</button><?= $__docAlreadyNote('BLI') ?>
      </form>
      <?php endif; ?>
    <?php else: ?>
      <p class="muted">Save Shipping Details first (Step 10d).</p>
    <?php endif; ?>
  </details>

  <div class="step-group-connector">after the CHA draft-review loop below</div>

  <details class="step-card" id="step-10f-bl-issued"<?= $subCardOpen('10', '10f') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('10', '10f')) ?><h2>Step 10f &middot; Confirm BL Issued <small class="muted">(after the CHA draft-review loop)</small></h2></summary>
    <?php // D-441 (2 Dec 2026): the Bill of Lading destination check — a warning only; the order always goes on.
      if (($__dc = \App\Services\DestinationCheck::status((int) $order['id'])) !== null):
        $__dcSees = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'view_price_buildup'); ?>
      <div class="<?= $__dc['matches'] ? 'notice notice-success' : 'notice notice-warning' ?>" data-destination-check>
        <?php if ($__dc['matches']): ?>
          Destination check: the Bill of Lading matches the quote (<?= htmlspecialchars($__dc['quoted']) ?>) ✓
        <?php else: ?>
          ⚠ Destination check: quoted <b><?= htmlspecialchars($__dc['quoted']) ?></b><?= $__dcSees ? ' (' . htmlspecialchars(\App\Services\DestinationMarkets::name($__dc['quoted_market'])) . ')' : '' ?>, Bill of Lading <b><?= htmlspecialchars($__dc['bl']) ?></b><?= $__dcSees ? ' (' . htmlspecialchars(\App\Services\DestinationMarkets::name($__dc['bl_market'])) . ')' : '' ?> — the MD / ED have been told. The order goes on and the associate's commission is paid as usual.
          <?php if ($__dc['kept']): ?><br><small>Quoted price kept<?= $__dc['kept_note'] !== null ? ': ' . htmlspecialchars($__dc['kept_note']) : '' ?>.</small>
          <?php elseif ($__dcSees): ?>
            <form method="post" action="/orders/<?= (int) $order['id'] ?>/destination-kept" class="inline-form"><?= Csrf::field() ?>
              <input type="text" name="note" maxlength="300" placeholder="Optional note, e.g. agreed with the buyer" aria-label="Note for keeping the quoted price">
              <button type="submit" class="btn-sm">Keep the quoted price</button>
              <span class="small muted">or re-price through a Products &amp; prices amendment (optional — nothing waits)</span></form>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    <?php endif; ?>
    <?php if ($packingLocked): ?>
      <p class="muted"><?= $isFob ? 'Confirm the Supplier PO is signed first' : 'Clear the freight payment first' ?> to unlock this gate.</p>
    <?php elseif (!$blIssued): ?>
      <details class="how-it-works" data-step-note><summary>How it works</summary><p class="muted small">After sending the BL Instruction Sheet and packing list above to your CHA, log each draft BL they send back here. Approve it, or request a revision with notes — the CHA's corrected draft is then logged as the next round. At most one round can be awaiting your decision at a time.</p></details>
      <?php $latestDraftRound = $draftBlReviews[0] ?? null; ?>
      <?php if (empty($draftBlReviews)): ?>
        <p class="muted">No draft BL logged yet.</p>
      <?php else: ?>
        <table class="list">
          <tr><th>Round</th><th>Received</th><th>Draft</th><th>Status</th><th>Reviewed</th><th></th></tr>
          <?php foreach ($draftBlReviews as $round): ?>
          <tr>
            <td><?= (int) $round['round_number'] ?></td>
            <td><?= htmlspecialchars((string) $round['uploaded_at']) ?></td>
            <td><?php if (\App\Services\MoneyVisibility::canSeeFile((int) $round['draft_file_id'])): // QA R7-N06: no link that would answer 403 ?><a href="/file-store/<?= (int) $round['draft_file_id'] ?>/download" target="_blank">View draft</a><?php else: ?>View draft<?php endif; ?></td>
            <td>
              <?php if ($round['status'] === 'pending'): ?><span class="badge badge-inactive">Pending Review</span>
              <?php elseif ($round['status'] === 'approved'): ?><span class="badge badge-active">Approved</span>
              <?php else: ?><span class="badge">Revision Requested</span><?php endif; ?>
              <?php if (!empty($round['review_notes'])): ?><br><small class="muted"><?= htmlspecialchars($round['review_notes']) ?></small><?php endif; ?>
            </td>
            <td><?= $round['reviewed_by_name'] ? htmlspecialchars($round['reviewed_by_name']) . ' — ' . htmlspecialchars((string) $round['reviewed_at']) : '—' ?></td>
            <td>
              <?php if ($round['status'] === 'pending'): ?>
                <details>
                  <summary class="small">Review</summary>
                  <form method="post" action="/orders/<?= (int) $order['id'] ?>/draft-bl/<?= (int) $round['id'] ?>/review">
                    <?= Csrf::field() ?>
                    <label>Decision
                      <select name="decision" required>
                        <option value="">Choose…</option>
                        <option value="approved">Approve</option>
                        <option value="revision_requested">Request Revision</option>
                      </select>
                    </label>
                    <label>Notes <small class="muted">(required if requesting a revision)</small><input type="text" name="notes" placeholder="Optional notes"></label>
                    <button type="submit" class="btn-sm">Submit Review</button>
                  </form>
                </details>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
        </table>
      <?php endif; ?>
      <?php if (!$latestDraftRound || $latestDraftRound['status'] !== 'pending'): ?>
        <?php if ($canManageShipping): // QA Round 5, R5-20 ?>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/draft-bl" enctype="multipart/form-data">
          <?= Csrf::field() ?>
          <label>Draft BL from CHA *<input type="file" name="draft_bl" accept=".pdf,.doc,.docx,.xls,.xlsx,.odt,.ods,.rtf,.txt,.csv,.jpg,.jpeg,.png,.gif,.webp,.bmp,.tif,.tiff,.heic,.eml,.msg,.zip" required></label>
          <button type="submit" class="btn-sm">Log Draft BL for Review</button>
        </form>
        <?php endif; ?>
      <?php endif; ?>

      <?php // Gap list G-1 / G-3 (owner, 1 Nov 2026): what the Bill of Lading waits for. ?>
      <?php if ($shipmentGateBlockers !== []): ?>
        <div class="notice notice-warning shipment-gate-blockers">
          <?php foreach ($shipmentGateBlockers as $__gateMsg): ?><p style="margin:0 0 4px;"><?= htmlspecialchars($__gateMsg) ?></p><?php endforeach; ?>
          <p class="muted small" style="margin:0;"><?= $canOverrideShipmentGates ? 'You can release the step with a written reason below; it is recorded on the order.' : 'A manager (Override shipment gates) can release the step with a written reason.' ?></p>
        </div>
      <?php endif; ?>
      <?php if ($canManageShipping): // QA Round 5, R5-20 ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/bl-issued" enctype="multipart/form-data">
        <?= Csrf::field() ?>
        <label>BL Number *<input type="text" name="bl_number" required placeholder="e.g. MAEU123456789" maxlength="60"></label>
        <label>BL Date<input type="date" name="bl_date" value="<?= date('Y-m-d') ?>"></label>
        <?php // D-441 (2 Dec 2026): the destination as on the Bill of Lading — checked against the quoted country (a warning only).
          $__blCountries = \App\Helpers\CountryList::names(); $__bq = (string) ($order['country_of_destination'] ?? ''); ?>
        <label>Country of discharge (as on the BL) *<select name="bl_discharge_country" required><option value="">Choose…</option><?php foreach ($__blCountries as $__cn): ?><option value="<?= htmlspecialchars($__cn) ?>"<?= $__bq === $__cn ? ' selected' : '' ?>><?= htmlspecialchars($__cn) ?></option><?php endforeach; ?></select></label>
        <label>Port of discharge (as on the BL) *<input type="text" name="bl_discharge_port" required maxlength="150" placeholder="e.g. Newark, NJ" value="<?= htmlspecialchars((string) ($order['port_of_discharge_name'] ?? $order['port_of_discharge_text'] ?? '')) ?>"></label>
        <label>Consignee country (as on the BL) *<select name="bl_consignee_country" required><option value="">Choose…</option><?php foreach ($__blCountries as $__cn): ?><option value="<?= htmlspecialchars($__cn) ?>"<?= $__bq === $__cn ? ' selected' : '' ?>><?= htmlspecialchars($__cn) ?></option><?php endforeach; ?></select></label>
        <label>Scanned BL Copy <small class="muted">(optional — can be attached later)</small><input type="file" name="bl_copy" accept=".pdf,.doc,.docx,.xls,.xlsx,.odt,.ods,.rtf,.txt,.csv,.jpg,.jpeg,.png,.gif,.webp,.bmp,.tif,.tiff,.heic,.eml,.msg,.zip"></label>
        <?php if ($shipmentGateBlockers !== [] && $canOverrideShipmentGates): ?>
          <label>Reason for releasing the Bill of Lading step *<textarea name="gate_override_reason" rows="2" required minlength="10" maxlength="500" placeholder="Why may the goods ship before this is done?"></textarea></label>
        <?php endif; ?>
        <?= $stageGateNotice(7, "confirm the BL issued") ?>
        <?= $stepBadge('10f') ?><button type="submit"<?= $stageGateDisabled(7) ?><?= $shipmentGateBlockers !== [] && !$canOverrideShipmentGates ? ' disabled' : '' ?> class="btn-sm btn-success"><?= $shipmentGateBlockers !== [] && $canOverrideShipmentGates ? 'Release &amp; Confirm BL Issued (unlocks Stage 8)' : 'Confirm BL Issued (unlocks Stage 8)' ?></button>
      </form>
      <?php endif; ?>
    <?php else: ?>
      <p>Bill of Lading recorded: <strong><?= htmlspecialchars((string) ($shipping['bl_number'] ?? '')) ?></strong> (<?= htmlspecialchars((string) ($shipping['bl_date'] ?? '')) ?>)</p>
      <?php foreach ($shipmentGateOverrides as $__ov): ?>
        <p class="notice notice-warning small">Bill of Lading step released by <?= htmlspecialchars((string) $__ov['user_name']) ?> on <?= htmlspecialchars(Dates::human((string) $__ov['created_at'])) ?> before <?= htmlspecialchars(\App\Services\ShipmentGateService::gatesLabel((string) $__ov['gates'])) ?> was done. Reason: <?= htmlspecialchars((string) $__ov['reason']) ?></p>
      <?php endforeach; ?>
      <?php if (!empty($shipping['bl_copy_file_id'])): ?>
        <p class="muted small"><?php if (\App\Services\MoneyVisibility::canSeeFile((int) $shipping['bl_copy_file_id'])): // QA R7-N06: no link that would answer 403 ?><a href="/file-store/<?= (int) $shipping['bl_copy_file_id'] ?>/download">Download scanned BL copy</a><?php else: ?>Download scanned BL copy<?php endif; ?></p>
      <?php else: ?>
        <?php if ($canManageShipping): // QA Round 5, R5-20 ?>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/bl-copy" enctype="multipart/form-data">
          <?= Csrf::field() ?>
          <label>Scanned BL Copy<input type="file" name="bl_copy" accept=".pdf,.doc,.docx,.xls,.xlsx,.odt,.ods,.rtf,.txt,.csv,.jpg,.jpeg,.png,.gif,.webp,.bmp,.tif,.tiff,.heic,.eml,.msg,.zip" required></label>
          <button type="submit" class="btn-sm">Attach Scanned BL Copy</button>
        </form>
        <?php endif; ?>
      <?php endif; ?>
    <?php endif; ?>

    <?php // Owner decision 2026-10-29: the shipping bill and its customs exchange rate — the CI and Debit Note go to Zoho Books at that rate. ?>
    <div id="shipping-bill" class="section">
      <h3>Shipping Bill</h3>
      <?php if (!empty($shipping['shipping_bill_no'])): ?>
        <p>Shipping bill <strong><?= htmlspecialchars((string) $shipping['shipping_bill_no']) ?></strong> dated <?= htmlspecialchars(date('d M Y', strtotime((string) $shipping['shipping_bill_date']))) ?> &middot; customs exchange rate <strong>&#8377;<?= htmlspecialchars(rtrim(rtrim(number_format((float) $shipping['customs_exchange_rate'], 4, '.', ''), '0'), '.')) ?></strong> for 1 <?= htmlspecialchars((string) $order['currency_code']) ?></p>
      <?php else: ?>
        <p class="muted small">Not recorded yet. The Commercial Invoice and the Debit Note go to Zoho Books at the customs exchange rate printed on the shipping bill, so they wait for it.</p>
      <?php endif; ?>
      <?php if ($canManageShipping): ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/shipping-bill" class="field-grid">
        <?= Csrf::field() ?>
        <label>Shipping Bill No. *<input type="text" name="shipping_bill_no" required maxlength="30" value="<?= htmlspecialchars((string) ($shipping['shipping_bill_no'] ?? '')) ?>" placeholder="e.g. 1234567"></label>
        <label>Shipping Bill Date *<input type="date" name="shipping_bill_date" required max="<?= date('Y-m-d') ?>" value="<?= htmlspecialchars((string) ($shipping['shipping_bill_date'] ?? '')) ?>"></label>
        <label>Customs Exchange Rate (&#8377; for 1 <?= htmlspecialchars((string) $order['currency_code']) ?>) *<input type="number" name="customs_exchange_rate" required min="0.0001" max="100000" step="0.0001" value="<?= htmlspecialchars((string) ($shipping['customs_exchange_rate'] ?? '')) ?>" placeholder="e.g. 83.25"><small class="muted">As printed on the shipping bill. An invoice already in Zoho Books keeps the rate it was sent at.</small></label>
        <div><button type="submit" class="btn-sm"><?= !empty($shipping['shipping_bill_no']) ? 'Update Shipping Bill' : 'Save Shipping Bill' ?></button></div>
      </form>
      <?php endif; ?>
    </div>
  </details>

  <?php $ciBalanceLocked = !$stage8 || $stage8['status'] === 'locked'; ?>

  </details>

  <details class="step-group" id="step-group-stage-8"<?= $stepCardOpen('11') ?>>
    <summary><?= $stepStatusIcon($stepStates['11']) ?><span class="step-group-num">STEP 11</span><h3>Commercial Invoice &amp; Balance</h3></summary>

  <details class="step-card" id="step-ci-generate"<?= $subCardOpen('11', '11a') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('11', '11a')) ?><h2>Step 11a &middot; Generate Commercial Invoice<?= $isFob ? ' (before shipment)' : ' (against BL)' ?></h2></summary>
    <?php if ($ciBalanceLocked): ?>
      <p class="muted">Confirm BL issuance first to unlock this gate.</p>
    <?php else: ?>
      <?php // Owner request (2026-10-26, t4): the CI is made against the BL, so the scanned BL copy goes in first (FOB raises its CI before shipment, so no BL yet). ?>
      <?php if ($isFob): ?>
      <?php elseif (empty($shipping['bl_copy_file_id'])): ?>
        <p class="review-banner warn bl-copy-first">&#9888; <strong>Upload the scanned BL copy first</strong> — attach it in <a href="#step-10f-bl-issued">Step 10f</a> (Attach Scanned BL Copy), then generate the Commercial Invoice against it.</p>
      <?php else: ?>
        <p class="muted small">Scanned BL copy is on file (<?php if (\App\Services\MoneyVisibility::canSeeFile((int) $shipping['bl_copy_file_id'])): // QA R7-N06: no link that would answer 403 ?><a href="/file-store/<?= (int) $shipping['bl_copy_file_id'] ?>/download">download</a><?php else: ?>download<?php endif; ?>) — generate the Commercial Invoice against it.</p>
      <?php endif; ?>
      <?php if ($canGenerateDocuments): // QA Round 5, R5-20 ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/documents/generate" style="display:inline" onsubmit="return confirmDocumentRegeneration(this);">
        <?= Csrf::field() ?>
        <input type="hidden" name="document_type" value="CI">
        <?php // Owner request (2026-10-27): the CI can be dated today or earlier, e.g. to match the BL. ?>
        <label class="ci-date-field">Invoice date (printed on the CI) *<input type="date" name="document_date" required value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" min="<?= htmlspecialchars(substr((string) $order['created_at'], 0, 10)) ?>"><small class="muted">Today by default. To match the BL, pick the BL date here — today or any earlier date.</small></label>
        <?php
        // Owner decision D-336: the annexure printed with the CI and Packing List — saved with the order on Generate.
        $__ciAnnex = \App\Services\AnnexureChoice::ciStep($order);
        $__ciAnnexOk = ['B' => $__ciAnnex['b']['has'], 'A' => $__ciAnnex['a']['has'], 'NONE' => $__ciAnnex['lines'] === []];
        $__ciAnnexPick = $__ciAnnexOk[$__ciAnnex['choice']] ? $__ciAnnex['choice'] : ($__ciAnnexOk[$__ciAnnex['default']] ? $__ciAnnex['default'] : null);
        ?>
        <fieldset class="ci-annexure-choice">
          <legend>Annexure printed with the Commercial Invoice and Packing List *</legend>
          <label class="checkbox-row"><input type="radio" name="ci_annexure" value="B" required<?= $__ciAnnexPick === 'B' ? ' checked' : '' ?><?= $__ciAnnexOk['B'] ? '' : ' disabled' ?>> Annexure B — as shipped <span class="muted small">(<?= $__ciAnnex['b']['has'] ? $__ciAnnex['b']['count'] . ' product' . ($__ciAnnex['b']['count'] === 1 ? '' : 's') . ($__ciAnnex['b']['saved'] !== null ? ' · saved ' . htmlspecialchars($__ciAnnex['b']['saved']) : '') : 'not made yet' ?>) · <a href="/orders/<?= (int) $order['id'] ?>/annexure?which=B">open</a></span></label>
          <label class="checkbox-row"><input type="radio" name="ci_annexure" value="A" required<?= $__ciAnnexPick === 'A' ? ' checked' : '' ?><?= $__ciAnnexOk['A'] ? '' : ' disabled' ?>> Annexure A — as quoted <span class="muted small">(<?= $__ciAnnex['a']['has'] ? 'same as on the PI and OC' : 'empty' ?>)</span></label>
          <label class="checkbox-row"><input type="radio" name="ci_annexure" value="NONE" required<?= $__ciAnnexPick === 'NONE' ? ' checked' : '' ?><?= $__ciAnnexOk['NONE'] ? '' : ' disabled' ?>> No annexure<?php if (!$__ciAnnexOk['NONE']): ?> <span class="muted small">(line <?= implode(', ', $__ciAnnex['lines']) ?> says "As per annexure")</span><?php endif; ?></label>
          <?php if (!$__ciAnnex['b']['made'] && $__ciAnnex['a']['has']): // D-341; owner 12 Nov: only when the order has an Annexure A from the Quotation ?>
          <p class="ci-annexure-b-missing">Annexure B not made — Annexure A will be printed.<?php if ($canManageOrders): ?> <button type="submit" form="ci-annexure-b-copy" class="btn-link">Make Annexure B (copy of A) &rsaquo;</button><?php endif; ?></p>
          <?php endif; ?>
          <details class="how-it-works" data-step-note><summary>How it works</summary><p class="muted small">Default: Annexure B when it has been made, otherwise Annexure A. A line ticked "As per annexure" says "as per Annexure B" or "as per Annexure A" to match. "No annexure" cannot be chosen while a line says "As per annexure". The choice is saved with the order; the Packing List uses the same annexure.</p></details>
        </fieldset>
        <label class="checkbox-row" style="display:inline-block; margin:0 6pt 0 0; font-weight:normal;"><input type="checkbox" name="generate_pdf" value="1" checked disabled> PDF</label><input type="hidden" name="generate_pdf" value="1">
        <label class="checkbox-row" style="display:inline-block; margin:0 6pt 0 0; font-weight:normal;"><input type="checkbox" name="generate_docx" value="1"> DOCX</label>
        <?= $stepBadge('11a') ?><button type="submit" class="<?= $__docBtnClass('CI') ?>" data-loading-text="Generating…">Generate Commercial Invoice</button><?= $__docAlreadyNote('CI') ?>
      </form>
      <?php if (!$__ciAnnex['b']['made'] && $canManageOrders): // D-341: "Make Annexure B (copy of A)" — outside the CI form (no nested forms) ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/annexure/copy-from-a" id="ci-annexure-b-copy" hidden>
        <?= Csrf::field() ?>
      </form>
      <?php endif; ?>
      <?php endif; ?>
    <?php endif; ?>
  </details>

  <div class="step-group-connector">timed with sending the scanned BL</div>

  <details class="step-card" id="step-ci-scanned-bl-sent"<?= $subCardOpen('11', '11b') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('11', '11b')) ?><h2>Step 11b &middot; Mark Scanned BL Copy Sent to Buyer</h2></summary>
    <?php if ($ciBalanceLocked): ?>
      <p class="muted">Confirm BL issuance first to unlock this gate.</p>
    <?php elseif ($shipping && !$shipping['scanned_bl_sent_to_buyer_at']): ?>
      <?php if ($canManageShipping): // QA Round 5, R5-20 ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/scanned-bl-sent">
        <?= Csrf::field() ?>
        <?= $stepBadge('11b') ?><button type="submit" class="btn-sm">Mark Scanned BL Copy Sent to Buyer</button>
      </form>
      <?php endif; ?>
    <?php elseif ($shipping): ?>
      <p class="muted small">Scanned BL copy sent to buyer.</p>
    <?php endif; ?>
  </details>

  <div class="step-group-connector">once the buyer's balance payment lands</div>

  <details class="step-card" id="step-balance-record"<?= $subCardOpen('11', '11c') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('11', '11c')) ?><h2>Step 11c &middot; Record Balance Remittance</h2></summary>
    <?php if (!$balanceMoneyCleared) { $renderPaymentActionLink('balance', 'step-balance-record'); } ?>
    <?php // Gap list G-1 (owner, 1 Nov 2026): a "before shipment" balance is recorded and cleared before the Bill of Lading. ?>
    <?php $__balanceLocked = $ciBalanceLocked && !$balanceOpenEarly; ?>
    <?php if ($preShipmentBalance && !$balanceMoneyCleared): ?>
      <p class="notice notice-info small">This order's balance is due <strong>before shipment</strong>: record and clear it here (against the PI) before the Bill of Lading is recorded in Step 10f.</p>
    <?php endif; ?>
    <?php if ($__balanceLocked): ?>
      <p class="muted"><?= $preShipmentBalance ? 'Reach Step 9 (freight) first to record this order\'s balance.' : 'Confirm BL issuance first to unlock this gate.' ?></p>
    <?php elseif (!$balanceMoneyCleared): ?>
      <?php $renderReceipts('balance'); ?>
      <?php if ($payment && $payment['balance_remittance_received_at'] !== null): ?><?= $remittanceRecordedNote('balance', 'Next: mark it cleared once the bank confirms, or record another receipt below if the buyer paid in parts.') ?><?php endif; ?>
      <?php if (!$ciDocGenerated && !$balanceOpenEarly): ?>
        <p class="muted small">Generate the Commercial Invoice first — the buyer can't be remitting against an invoice they were never sent.</p>
      <?php elseif (!$canManagePayments): ?>
        <p class="muted">Only Accounts/Export can record this payment.</p>
      <?php else: ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/payment/balance">
        <?= Csrf::field() ?>
        <?php $__balOwed = \App\Services\PartPaymentService::summary((int) $order['id'], 'balance')['owed']; ?>
        <label>Balance Amount Received * <small class="muted">(in <?= htmlspecialchars($order['currency_code'] ?? '') ?>)</small><input type="text" name="balance_amount" required data-remit-amount value="<?= htmlspecialchars($payment && $payment['balance_remittance_received_at'] !== null ? ($__balOwed !== null && $__balOwed > 0 ? number_format($__balOwed, 2, '.', '') : '') : (string) ($payment['balance_amount'] ?? '')) ?>" placeholder="e.g. 2700.00"></label>
        <?php $rd = ['label' => 'Balance', 'due' => (float) (\App\Services\PartPaymentService::expected((int) $order['id'], 'balance') ?? 0.0), 'so_far' => \App\Services\PartPaymentService::receivedTotal((int) $order['id'], 'balance'), 'currency' => (string) ($order['currency_code'] ?? ''), 'max_pct' => \App\Services\RemittanceDifference::maxBankChargesPct()]; require __DIR__ . '/_remittance_difference.php'; ?>
        <label>Received On<input type="date" name="balance_received_at" value="<?= date('Y-m-d') ?>"></label>
          <?php $ri = ['prefix' => 'balance_', 'currency' => (string) ($order['currency_code'] ?? '')]; require __DIR__ . '/_remittance_inr.php'; ?>
          <label>Bank reference * <small class="muted">(SWIFT / UTR / reference on the bank's credit advice)</small><input type="text" name="balance_bank_reference" required minlength="4" maxlength="100" pattern="[A-Za-z0-9][A-Za-z0-9 .\/_#:\(\)\-]*" placeholder="e.g. HDFCN26304123456"><small class="muted">Lets anyone match this payment to the bank statement later. It goes into the payment's description here and in Zoho Books.</small></label>
          <p class="muted small remit-statement" data-remit-statement data-currency="<?= htmlspecialchars($order['currency_code'] ?? '') ?>"></p>
        <?= $stepBadge('11c') ?><button type="submit" class="btn-sm"><?= $payment && $payment['balance_remittance_received_at'] !== null ? 'Record Another Balance Receipt' : 'Record Balance Remittance' ?></button>
      </form>
      <?php endif; ?>
    <?php else: ?>
      <?php $renderReceipts('balance'); ?>
      <?= $remittanceRecordedNote('balance', 'Next: mark it cleared once the bank confirms.') ?>
    <?php endif; ?>
    <?php if (!$__balanceLocked): ?>
      <?php $renderInrActualWidget('balance', 'Balance Payment'); ?>
      <?php $renderExchangeRateWidget('balance', 'Balance Payment'); ?>
    <?php endif; ?>
  </details>

  <div class="step-group-connector">after funds are confirmed cleared</div>

  <details class="step-card" id="step-balance-clear"<?= $subCardOpen('11', '11d') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('11', '11d')) ?><h2>Step 11d &middot; Mark Balance Cleared</h2></summary>
    <?php if ($__balanceLocked): ?>
      <p class="muted"><?= $preShipmentBalance ? 'Reach Step 9 (freight) first to record this order\'s balance.' : 'Confirm BL issuance first to unlock this gate.' ?></p>
    <?php elseif ($balanceMoneyCleared): ?>
      <p>Balance payment cleared<?= $payment && $payment['balance_cleared_at'] ? ' on ' . htmlspecialchars(Dates::short(substr((string) $payment['balance_cleared_at'], 0, 10))) : '' ?>.</p>
      <?php if (!$ciBalanceLocked && $stage8 && $stage8['status'] === 'in_progress' && $canClearPayments): ?>
        <?php // Gap list G-1: cleared before shipment — Step 11 completes once the Commercial Invoice is approved. ?>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/payment/balance/clear">
          <?= Csrf::field() ?>
          <?= $stageGateNotice(8, "complete Step 11") ?>
          <?= $stepBadge('11d') ?><button type="submit"<?= $stageGateDisabled(8) ?> class="btn-sm btn-success">Complete Step 11 (unlocks Stage 9)</button>
        </form>
      <?php endif; ?>
    <?php elseif ($payment && $payment['balance_remittance_received_at'] !== null): ?>
      <?php if (!$canClearPayments): ?>
        <p class="muted">Balance remittance recorded — awaiting Accounts to confirm it cleared.</p>
      <?php elseif ($ciBalanceLocked): ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/payment/balance/clear" onsubmit="return confirm('Mark the balance payment cleared before shipment? Confirm the funds have actually landed first.');">
        <?= Csrf::field() ?>
        <label>Cleared On<input type="date" name="balance_cleared_at" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>"></label>
        <?= $shortReasonField('balance') ?>
        <?= $stepBadge('11d') ?><button type="submit" class="btn-sm btn-success">Mark Balance Cleared (before shipment)</button>
      </form>
      <?php else: ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/payment/balance/clear" onsubmit="return confirm('Mark the balance payment cleared? This unlocks Stage 9 (final closure) — confirm the funds have actually landed first, and that the BL hasn\'t been released early if this is a post-BL preset.');">
        <?= Csrf::field() ?>
        <label>Cleared On<input type="date" name="balance_cleared_at" value="<?= date('Y-m-d') ?>"></label>
        <?= $shortReasonField('balance') ?>
        <?= $stageGateNotice(8, "mark the balance cleared") ?>
        <?= $stepBadge('11d') ?><button type="submit"<?= $stageGateDisabled(8) ?> class="btn-sm btn-success">Mark Balance Cleared (unlocks Stage 9)</button>
      </form>
      <?php endif; ?>
    <?php else: ?>
      <p class="muted">Record the balance remittance first.</p>
    <?php endif; ?>
  </details>

  </details>

  </details>

  <details class="phase-group" id="phase-closure"<?= $phaseOpen('closure') ?>>
    <?= $phaseSummary('closure') ?>

  <?php if ($canManageOrderFinancials): ?>
  <?php
    // Owner decision (2026-10-26): Step 12 as guided sub-steps (Option A) —
    // 12a costs, 12b scheme eligibility, 12c review & complete — with the
    // order's money picture on top.
    // Sub-steps here never lock each other (benefit money can arrive months
    // later); the next unfinished one is simply opened for you.
    $__finEligible = array_values(array_filter($exportBenefitEligibility, static fn($r) => $r['status'] === 'eligible'));
    $__finPending = count(array_filter($exportBenefitEligibility, static fn($r) => $r['status'] === 'pending'));
    $__finClaimedNames = array_column($orderBenefitClaims, 'scheme_name');
    $__finWaiting = count(array_filter($orderBenefitClaims, static fn($c) => $c['received_amount'] === null));
    $__finUnclaimed = count(array_filter($__finEligible, static fn($r) => !in_array($r['scheme_name'], $__finClaimedNames, true)));
    $__finSkipped = !empty($order['financials_skipped_at']);
    // Owner decision (2026-10-27): benefits claimed & received moved to
    // Step 13g (just before Mark Fully Settled) — Step 12 is now three parts.
    $__finDone = [
        '12a' => $__finSkipped || !empty($order['financials_costs_confirmed_at']),
        '12b' => $__finSkipped || $__finPending === 0,
        '12c' => $__finSkipped || !empty($order['financials_completed_at']),
    ];
    $__finCurrent = array_search(false, $__finDone, true) ?: null;
    $__finIcon = static fn(string $sub): string => $__finDone[$sub] ? 'done' : ($sub === $__finCurrent ? 'current' : 'locked');
    $__finOpen = static fn(string $sub): string => $sub === $__finCurrent ? ' open' : '';
    $__costTotal = array_sum(array_map(static fn($c) => (float) $c['amount_inr'], $orderCostEntries));
    $__benefitsApplicable = in_array($order['status'], ['shipped_docs_sent', 'complete'], true) && !empty($payment['balance_remittance_received_at']);
    $__benefitsDisabled = $__benefitsApplicable ? '' : ' disabled';
    $__receivedBenefits = array_sum(array_map(static fn($c) => (float) ($c['received_amount'] ?? 0), $orderBenefitClaims));
    $__claimedBenefits = array_sum(array_map(static fn($c) => (float) $c['claimed_amount'], $orderBenefitClaims));
  ?>
  <details class="step-group" id="order-financials"<?= $stepCardOpen('12') ?>>
    <summary><?= $stepStatusIcon($stepStates['12']) ?><span class="step-group-num">STEP 12</span><h3>Closure &mdash; Financials, Benefits &amp; Costs</h3><span class="fin-progress"><?= count(array_filter($__finDone)) ?> of 3 done</span></summary>
    <p class="muted small">Everything financial about this order, in three short parts (government benefits are recorded later, in Step 13g) — visible only to Super Admin and roles granted "Manage order financials". Work top to bottom; the next unfinished part opens by itself.</p>
    <?php if (!empty($zohoWaiting['enabled'])): $__zwLink = !empty($canCheckZoho); ?><p class="small"><?php require dirname(__DIR__) . '/partials/zoho_waiting.php'; ?></p><?php endif; ?>
    <?php if (!empty($canCheckZoho)): ?><p class="small"><a href="/orders/<?= (int) $order['id'] ?>/zoho-check">Check this order against Zoho Books &rarr;</a> <span class="muted">(reads only)</span></p>
    <?php // Owner 2 Nov 2026 (point 16): send this order's records to Zoho Books now. ?>
    <form method="post" action="/orders/<?= (int) $order['id'] ?>/zoho-sync" class="zoho-order-sync" data-confirm="Send this order's invoices, payments, bills, expenses and benefits to Zoho Books now?" style="margin:4px 0 10px">
      <?= Csrf::field() ?>
      <button type="submit" class="btn-sm btn-secondary">Sync this order to Zoho now</button>
      <span class="muted small">Only this order. The full sync (all orders) is under <a href="/ca/zoho-sync">Zoho Books Sync</a>.</span>
    </form><?php endif; ?>

    <div class="fin-kpis">
      <div class="fin-kpi"><span class="l">Received from buyer<?= $profitability && $profitability['revenue_is_estimated'] ? ' (estimated)' : '' ?></span><span class="v"><?= $profitability ? '&#8377;' . \App\Helpers\MoneyFormat::indian($profitability['revenue_inr'], 2) : '—' ?></span></div>
      <div class="fin-kpi"><span class="l">Total costs</span><span class="v"><?= $profitability ? '&#8377;' . \App\Helpers\MoneyFormat::indian($profitability['total_cost_inr'], 2) : '—' ?></span></div>
      <div class="fin-kpi"><span class="l">Govt benefits received</span><span class="v">&#8377;<?= \App\Helpers\MoneyFormat::indian($__receivedBenefits, 2) ?><?php if ($__claimedBenefits > $__receivedBenefits): ?> <small class="muted">of &#8377;<?= \App\Helpers\MoneyFormat::indian($__claimedBenefits, 2) ?> claimed</small><?php endif; ?></span></div>
      <?php $__seeInc = \App\Services\OrderProfitabilityService::viewerSeesIncentives(); ?>
      <?php if ($__seeInc): ?>
      <div class="fin-kpi good"><span class="l">Net profit<?= $profitability && !$profitability['incentives_locked'] ? ' (estimated)' : '' ?></span><span class="v"><?= $profitability ? '&#8377;' . \App\Helpers\MoneyFormat::indian($profitability['profit_after_incentive_inr'], 2) . ($profitability['margin_after_pct'] !== null ? ' · ' . number_format($profitability['margin_after_pct'], 1) . '%' : '') : '—' ?></span></div>
      <?php else: ?>
      <div class="fin-kpi good"><span class="l">Profit before incentives</span><span class="v"><?= $profitability ? '&#8377;' . \App\Helpers\MoneyFormat::indian($profitability['profit_before_commission_inr'], 2) : '—' ?></span></div>
      <?php endif; ?>
    </div>

    <details class="step-card" id="financials-12a"<?= $__finOpen('12a') ?>>
      <summary><?= $stepStatusIcon($__finIcon('12a')) ?><h2>Step 12a &middot; Order Costs</h2><span class="fin-sub-summary"><?= count($orderCostEntries) ?> cost<?= count($orderCostEntries) === 1 ? '' : 's' ?> · &#8377;<?= \App\Helpers\MoneyFormat::indian($__costTotal, 2) ?></span></summary>
      <p class="muted small">Every cost this order carried besides the supplier, freight and insurance (those come in automatically). All amounts in INR.</p>
        <?php if (empty($orderCostEntries)): ?>
          <p class="muted">No other costs recorded for this order yet.</p>
        <?php else: ?>
          <table class="list">
            <tr><th>Date</th><th>Category</th><th>Description</th><th>Amount (INR)</th><th>Paid from</th><th>Recorded By</th><th></th></tr>
            <?php foreach ($orderCostEntries as $c): ?>
            <tr>
              <td><?= htmlspecialchars((string) ($c['incurred_at'] ?? '—')) ?></td>
              <td><?= htmlspecialchars($costEntryCategories[$c['category']] ?? $c['category']) ?></td>
              <td><?= htmlspecialchars($c['description'] ?? '—') ?>
                <?php if (isset(\App\Repositories\OrderCostEntryRepository::NOT_IN_ZOHO[$c['category']])): ?><br><small class="muted"><?= htmlspecialchars(\App\Repositories\OrderCostEntryRepository::NOT_IN_ZOHO[$c['category']]) ?></small><?php elseif (!empty($c['zoho_expense_id'])): ?><br><small class="muted">In Zoho Books</small><?php endif; ?></td>
              <td><?= \App\Helpers\MoneyFormat::indian((float) $c['amount_inr'], 2) ?></td>
              <td><?= htmlspecialchars(\App\Repositories\OrderCostEntryRepository::PAID_FROM[$c['paid_from'] ?? ''] ?? '—') ?><?php if (($__ref = \App\Services\ZohoBooksService::moneyBankRef((string) ($c['paid_from'] ?? ''), $c['bank_reference'] ?? null)) !== null): // QA ZOH-005 (rule D-212) ?><br><small class="muted"><?= htmlspecialchars($__ref) ?></small><?php endif; ?></td>
              <td><?= htmlspecialchars($c['recorded_by_name']) ?></td>
              <td>
                <?php if (!empty($c['incentive_kind'])): ?>
                <small class="muted">Set by Team Incentive</small>
                <?php else: ?>
                <form method="post" action="/orders/<?= (int) $order['id'] ?>/cost-entries/<?= (int) $c['id'] ?>/delete" onsubmit="return confirm(<?= htmlspecialchars(json_encode(!empty($c['zoho_expense_id']) ? 'Remove this cost entry? It is in Zoho Books too, and is removed there as well.' : 'Remove this cost entry?')) ?>);">
                  <?= Csrf::field() ?>
                  <button type="submit" class="btn-sm btn-danger">Remove</button>
                </form>
                <?php endif; ?>
              </td>
            </tr>
            <?php endforeach; ?>
          </table>
        <?php endif; ?>
      <?php
        // Owner decisions (2026-10-27): the order's actual expenses, each with
        // its receipt (or a reason when no bill exists). The travel % of FOB
        // stays the provisional figure until real travel expenses are recorded.
        $__travelBudget = $orderTravelExpenses ? (float) $orderTravelExpenses['expense_amount'] : null;
        $__logisticsTotal = array_sum(array_map(static fn (array $b): float => $b['cost_inr'], array_filter($vendorBills, static fn (array $b): bool => $b['vendor_kind'] === 'logistics')));
      ?>
      <div class="order-expenses" id="order-expenses">
        <h3 style="font-size:0.95em; margin-top:10px;">Order Expenses — travel &amp; other</h3>
        <div class="plan-bar">
          <div>Travel budget<?= $orderTravelExpenses ? ' (' . number_format((float) $orderTravelExpenses['expense_pct'], 2) . '% of FOB)' : '' ?><b><?= $__travelBudget !== null ? '&#8377;' . \App\Helpers\MoneyFormat::indian($__travelBudget, 2) : '—' ?></b></div>
          <div>Actual travel<b>&#8377;<?= \App\Helpers\MoneyFormat::indian($expenseSummary['travel'], 2) ?></b></div>
          <div>All expenses<b>&#8377;<?= \App\Helpers\MoneyFormat::indian($expenseSummary['total'], 2) ?></b></div>
          <div>Receipts attached<b><?= (int) $expenseSummary['with_receipt'] ?> of <?= (int) $expenseSummary['count'] ?></b></div>
          <?php if ($expenseSummary['to_reimburse'] > 0): ?><div>Paid by staff, to reimburse<b class="vendor-bill-due">&#8377;<?= \App\Helpers\MoneyFormat::indian($expenseSummary['to_reimburse'], 2) ?></b></div><?php endif; ?>
        </div>
        <p class="muted small"><?= $expenseSummary['has_travel']
            ? 'Travel cost now uses the actual travel expenses below; the travel % stays only as the budget to compare against.'
            : 'Until real travel expenses are recorded, travel cost uses the travel % of FOB (provisional).' ?>
          A voucher can be added later with its real date — unless the CA has locked that financial year.
          <?php if ($__logisticsTotal > 0): ?>Logistics partner bills (&#8377;<?= \App\Helpers\MoneyFormat::indian($__logisticsTotal, 2) ?>) come in automatically from <a href="#logistics-bills">Group C</a>.<?php endif; ?></p>
        <?php if ($orderExpenses !== []): ?>
        <table class="list">
          <tr><th>Date</th><th>Category</th><th>Details</th><th style="text-align:right">&#8377;</th><th>Paid by</th><th>Receipt</th><th></th></tr>
          <?php foreach ($orderExpenses as $e): ?>
          <tr>
            <td><?= htmlspecialchars(\App\Helpers\Dates::short((string) $e['expense_date'])) ?><?php if (!empty($e['added_later'])): ?><br><small class="muted">added later (entered <?= htmlspecialchars(\App\Helpers\Dates::short((string) $e['created_at'])) ?>)</small><?php endif; ?></td>
            <td><?= htmlspecialchars(\App\Repositories\OrderExpenseRepository::CATEGORIES[$e['category']] ?? (string) $e['category']) ?></td>
            <td><?= htmlspecialchars((string) $e['details']) ?></td>
            <td style="text-align:right"><?= \App\Helpers\MoneyFormat::indian((float) $e['amount_inr'], 2) ?></td>
            <td><?= htmlspecialchars(\App\Repositories\OrderExpenseRepository::PAID_BY[$e['paid_by']] ?? (string) $e['paid_by']) ?><?= $e['paid_by'] === 'staff' && !empty($e['staff_name']) ? ' — ' . htmlspecialchars((string) $e['staff_name']) : '' ?><?php if (($__ref = \App\Services\ZohoBooksService::moneyBankRef((string) $e['paid_by'], $e['bank_reference'] ?? null)) !== null): // QA ZOH-005 (rule D-212) ?><br><small class="muted"><?= htmlspecialchars($__ref) ?></small><?php endif; ?></td>
            <td><?php if (!empty($e['receipt_file_id'])): ?><?php if (\App\Services\MoneyVisibility::canSeeFile((int) $e['receipt_file_id'])): // QA R7-N06: no link that would answer 403 ?><a href="/file-store/<?= (int) $e['receipt_file_id'] ?>/download">receipt</a><?php else: ?>receipt<?php endif; ?><?php else: ?><span class="vendor-bill-due">No bill — <?= htmlspecialchars((string) $e['no_receipt_reason']) ?></span><?php endif; ?></td>
            <td>
              <form method="post" action="/orders/<?= (int) $order['id'] ?>/expenses/<?= (int) $e['id'] ?>/delete" data-confirm="<?= !empty($e['zoho_expense_id']) ? 'Remove this expense? It is in Zoho Books too, and is removed there as well.' : 'Remove this expense?' ?>">
                <?= Csrf::field() ?>
                <button type="submit" class="btn-sm btn-danger">Remove</button>
              </form>
            </td>
          </tr>
          <?php endforeach; ?>
        </table>
        <?php endif; ?>
        <details class="vendor-bill-add"<?= $orderExpenses === [] ? ' open' : '' ?>>
          <summary class="small"><strong>+ Add an expense</strong></summary>
          <form method="post" action="/orders/<?= (int) $order['id'] ?>/expenses" enctype="multipart/form-data" class="field-grid">
            <?= Csrf::field() ?>
            <label>Date *<input type="date" name="expense_date" required max="<?= date('Y-m-d') ?>"></label>
            <label>Category *
              <select name="category" required>
                <option value="">Choose…</option>
                <?php foreach (\App\Repositories\OrderExpenseRepository::CATEGORIES as $__key => $__label): ?><option value="<?= htmlspecialchars($__key) ?>"><?= htmlspecialchars($__label) ?></option><?php endforeach; ?>
              </select>
            </label>
            <label>Amount (&#8377;) *<input type="number" step="0.01" min="0.01" max="999999999999.99" name="amount_inr" required placeholder="e.g. 25000.00"></label>
            <label>Paid by *
              <?php // Owner decision UI-013 (13 Nov 2026, replaces the 3 Nov default "Company account"): chosen, never preselected. ?>
              <select name="paid_by" required>
                <option value="">Choose…</option><?php foreach (\App\Repositories\OrderExpenseRepository::PAID_BY as $__key => $__label): ?><option value="<?= htmlspecialchars($__key) ?>"><?= htmlspecialchars($__label) ?></option><?php endforeach; ?>
              </select>
            </label>
            <label>Staff member to reimburse<input type="text" name="staff_name" maxlength="150" data-required-if="paid_by=staff" placeholder="only when staff paid"></label>
            <?php // Owner decision 13 Nov 2026 (QA ZOH-005, rule D-212): required when the company account paid. ?>
            <label>Bank reference (UTR / transaction ID) <small class="muted">(required when paid from the company account)</small><input type="text" name="bank_reference" maxlength="150" data-required-if="paid_by=company_account" data-required-if-message="<?= htmlspecialchars(\App\Repositories\OrderExpenseRepository::BANK_REFERENCE_REQUIRED) ?>" placeholder="e.g. HDFCN26304123456"></label>
            <label class="full">Details *<input type="text" name="details" required maxlength="255" placeholder="e.g. Factory visit 2 — Kota"></label>
            <label>Receipt / bill<input type="file" name="receipt" accept=".pdf,.jpg,.jpeg,.png"></label>
            <label>No receipt? Reason<input type="text" name="no_receipt_reason" maxlength="255" minlength="<?= \App\Helpers\ReasonValidator::MIN_LENGTH ?>" data-required-unless="receipt" placeholder="only if no bill exists"></label>
            <div><button type="submit" class="btn-sm">Add Expense</button></div>
          </form>
        </details>
      </div>
      <details class="fin-zoho">
        <summary class="muted small">Booked in Zoho Books and linked to this order (<?= count($linkedCaExpenses) ?>) — counted in the order's cost</summary>
        <?php if (empty($linkedCaExpenses)): ?>
          <p class="muted">Nothing linked to this order yet — link an expense from <a href="/ca/expenses">the Expenses register</a> if one belongs here.</p>
        <?php else: ?>
          <table class="list">
            <tr><th>Date</th><th>Category</th><th>Vendor</th><th>Description</th><th>Amount</th></tr>
            <?php foreach ($linkedCaExpenses as $e): ?>
            <tr>
              <td><?= htmlspecialchars((string) $e['expense_date']) ?></td>
              <td><?= htmlspecialchars($e['category']) ?><?php if (!empty($e['reason'])): ?><br><small class="muted"><?= htmlspecialchars((string) $e['reason']) ?></small><?php endif; ?></td>
              <td><?= htmlspecialchars((string) ($e['vendor_name'] ?? '—')) ?></td>
              <td class="small"><?php if (trim((string) ($e['description'] ?? '')) === ''): ?><span class="badge badge-danger" title="Every expense says what it was for. Add the description in Zoho Books (Purchases → Expenses), then run the Zoho sync.">No description in Zoho</span><?php else: ?><?= htmlspecialchars((string) $e['description']) ?><?php endif; ?></td>
              <td><?= number_format((float) $e['amount'], 2) ?> <?= htmlspecialchars($e['currency_code']) ?></td>
            </tr>
            <?php endforeach; ?>
          </table>
        <?php endif; ?>
      </details>
      <details class="fin-add-cost">
        <summary class="small"><strong>+ Add a cost</strong></summary>
        <label class="fin-add-cost-pick">Type of cost
          <select data-fin-cost-type aria-label="Type of cost">
            <option value="other">Other cost (CHA, port, courier, bank charges…)</option>
            <option value="travel">Travel budget — % of FOB (provisional until real travel expenses are recorded)</option>
            <?php if ($pendingInspectionTask): ?><option value="inspection">Pre-shipment inspection fee</option><?php endif; ?>
            <?php if ($isLcPayment): ?><option value="lc">LC / bank loan interest</option><?php endif; ?>
          </select>
        </label>
        <div data-fin-cost-form="other">
          <form method="post" action="/orders/<?= (int) $order['id'] ?>/cost-entries">
            <?= Csrf::field() ?>
            <label>Category *
              <select name="category" required>
                <option value="">Choose…</option>
                <?php foreach ($costEntryCategories as $key => $label): ?>
                  <option value="<?= htmlspecialchars($key) ?>"><?= htmlspecialchars($label) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label>Amount (INR) *<input type="text" inputmode="decimal" name="amount_inr" required data-max-decimals="2" data-max-value="999999999999.99" placeholder="e.g. 25000.00"></label>
            <label>Date<input type="date" name="incurred_at" value="<?= date('Y-m-d') ?>"></label>
            <label>Description * <small class="muted">(who was paid and for what — their invoice / receipt no.)</small><input type="text" name="description" required minlength="10" maxlength="255" placeholder="e.g. Agent commission — Demo Traders, their invoice DT/45 dated 20 Oct"></label>
            <?php // Owner decision 2026-10-29: real paid costs go to Zoho Books as expenses, paid from here. ?>
            <label>Paid from *
              <?php // Owner decision UI-013 (13 Nov 2026, replaces the 3 Nov default "Company account"): chosen, never preselected. ?>
              <select name="paid_from" required>
                <option value="">Choose…</option><?php foreach (\App\Repositories\OrderCostEntryRepository::PAID_FROM as $__key => $__label): ?><option value="<?= htmlspecialchars($__key) ?>"><?= htmlspecialchars($__label) ?></option><?php endforeach; ?>
              </select>
            </label>
            <?php // Owner decision 13 Nov 2026 (QA ZOH-005, rule D-212): required when the company account paid. ?>
            <label>Bank reference (UTR / transaction ID) <small class="muted">(required when paid from the company account)</small><input type="text" name="bank_reference" maxlength="150" data-required-if="paid_from=company_account" data-required-if-message="<?= htmlspecialchars(\App\Repositories\OrderCostEntryRepository::BANK_REFERENCE_REQUIRED) ?>" placeholder="e.g. HDFCN26304123456"></label>
            <p class="muted small">CHA, inland transport and port charges belong on <a href="#logistics-bills">logistics partner bills</a>; bank charges and loan interest the CA books from the bank statement — those entries here are not sent to Zoho Books.</p>
            <button type="submit" class="btn-sm">Record Cost</button>
          </form>
        </div>
        <div data-fin-cost-form="travel">
        <h3 style="font-size:0.95em; margin-top:10px;">Travel Expenses — Factory Visits</h3>
        <p class="muted small">Every order needs 3-4 trips to the factory; record the distance (for reference) and the percentage of the order's FOB value to charge as travel expenses.</p>
        <div class="kv-grid">
          <div><span class="k">Factory Distance</span><span class="v"><?= $orderTravelExpenses && $orderTravelExpenses['factory_distance_km'] !== null ? number_format((float) $orderTravelExpenses['factory_distance_km'], 2) . ' km' : '—' ?></span></div>
          <div><span class="k">Percentage</span><span class="v"><?= $orderTravelExpenses ? number_format((float) $orderTravelExpenses['expense_pct'], 2) . '%' : 'Not yet recorded' ?></span></div>
          <div><span class="k">Amount</span><span class="v"><?= $orderTravelExpenses ? number_format((float) $orderTravelExpenses['expense_amount'], 2) : '—' ?></span></div>
        </div>
          <form method="post" action="/orders/<?= (int) $order['id'] ?>/travel-expenses">
            <?= Csrf::field() ?>
            <label>Factory Distance (km) <small class="muted">(min 175km — for reference only)</small><input type="number" min="0" step="any" name="factory_distance_km" value="<?= htmlspecialchars($orderTravelExpenses && $orderTravelExpenses['factory_distance_km'] !== null ? (string) $orderTravelExpenses['factory_distance_km'] : '') ?>" placeholder="e.g. 120"></label>
            <label>Travel Expense % of FOB Value *
              <select name="expense_pct" required>
                <option value="">Choose…</option>
                <?php $savedPct = $orderTravelExpenses ? (string) (float) $orderTravelExpenses['expense_pct'] : ''; ?>
                <?php foreach (['5', '7', '10', '15'] as $pct): ?>
                  <option value="<?= $pct ?>" <?= $savedPct === $pct ? 'selected' : '' ?>><?= $pct ?>%</option>
                <?php endforeach; ?>
                <option value="other" <?= !in_array($savedPct, ['5', '7', '10', '15'], true) && $savedPct !== '' ? 'selected' : '' ?>>Other — specify</option>
              </select>
            </label>
            <label>Custom % <small class="muted">(only used when "Other" is selected above)</small><input type="number" min="0" step="any" name="expense_pct_other" value="<?= !in_array($savedPct, ['5', '7', '10', '15', ''], true) ? htmlspecialchars($savedPct) : '' ?>" placeholder="e.g. 5"></label>
            <button type="submit" class="btn-sm">Save</button>
          </form>
        </div>
        <?php if ($pendingInspectionTask): ?>
        <div data-fin-cost-form="inspection">
        <h3 style="font-size:0.95em; margin-top:14px;">3rd-Party Pre-Shipment Inspection (step 8a)</h3>
        <details class="how-it-works" data-step-note><summary>How it works</summary><p class="muted small">This order has a Pre-Shipment Inspection on its Compliance Checklist (not marked not-applicable) — staff get reminded starting 7 days before the estimated shipment date (Step 8a). If NexaCrest pays the inspection fee, record it below so it's included as an order expense; if the client pays it directly, there's nothing to record.</p></details>
        <div class="kv-grid">
          <div><span class="k">Fee Payer</span><span class="v"><?= $orderInspectionFee ? htmlspecialchars($orderInspectionFee['fee_payer'] === 'nexacrest' ? 'NexaCrest' : 'Client') : 'Not yet recorded' ?></span></div>
          <div><span class="k">Fee Amount</span><span class="v"><?= $orderInspectionFee && $orderInspectionFee['fee_amount'] !== null ? number_format((float) $orderInspectionFee['fee_amount'], 2) : '—' ?></span></div>
          <?php if (!empty($orderInspectionFee['agency_name'])): ?><div><span class="k">Agency</span><span class="v"><?= htmlspecialchars((string) $orderInspectionFee['agency_name']) ?>, invoice <?= htmlspecialchars((string) $orderInspectionFee['agency_invoice_no']) ?></span></div><?php endif; ?>
        </div>
        <details>
          <summary><?= $orderInspectionFee ? 'Edit inspection fee' : 'Record inspection fee' ?></summary>
          <form method="post" action="/orders/<?= (int) $order['id'] ?>/inspection-fee">
            <?= Csrf::field() ?>
            <label>Who pays the inspection fee? *
              <select name="fee_payer" required>
                <option value="">Choose…</option>
                <option value="nexacrest" <?= ($orderInspectionFee['fee_payer'] ?? '') === 'nexacrest' ? 'selected' : '' ?>>NexaCrest</option>
                <option value="client" <?= ($orderInspectionFee['fee_payer'] ?? '') === 'client' ? 'selected' : '' ?>>Client</option>
              </select>
            </label>
            <label>Fee Amount (INR) <small class="muted">(only recorded as an expense when NexaCrest pays)</small><input type="text" name="fee_amount" data-max-value="10000000" data-max-decimals="2" value="<?= htmlspecialchars($orderInspectionFee && $orderInspectionFee['fee_amount'] !== null ? (string) $orderInspectionFee['fee_amount'] : '') ?>" placeholder="e.g. 12000.00"></label>
            <?php // Owner decision 2026-10-29: the fee goes to Zoho Books as an expense, paid from here. ?>
            <?php $__feePaidFrom = null; foreach ($orderCostEntries as $__c) { if ($orderInspectionFee && (int) $__c['id'] === (int) ($orderInspectionFee['cost_entry_id'] ?? 0)) { $__feePaidFrom = $__c['paid_from']; } } ?>
            <label data-show-when="fee_payer=nexacrest">Paid from *
              <select name="paid_from" required>
                <option value="">Choose…</option><?php // UI-013: "Choose…" until saved; editing shows the saved value. ?><?php foreach (\App\Repositories\OrderCostEntryRepository::PAID_FROM as $__key => $__label): ?><option value="<?= htmlspecialchars($__key) ?>"<?= $__feePaidFrom === $__key ? ' selected' : '' ?>><?= htmlspecialchars($__label) ?></option><?php endforeach; ?>
              </select>
            </label>
            <?php // Owner rule D-212: the cost line is described from the agency and its invoice. ?>
            <label data-show-when="fee_payer=nexacrest">Inspection agency *<input type="text" name="agency_name" required minlength="2" maxlength="150" value="<?= htmlspecialchars((string) ($orderInspectionFee['agency_name'] ?? '')) ?>" placeholder="e.g. SGS India Pvt Ltd"></label>
            <label data-show-when="fee_payer=nexacrest">Agency's invoice no. *<input type="text" name="agency_invoice_no" required maxlength="60" value="<?= htmlspecialchars((string) ($orderInspectionFee['agency_invoice_no'] ?? '')) ?>" placeholder="e.g. SGS/MUM/26/0457"></label>
            <button type="submit" class="btn-sm">Save</button>
          </form>
        </details>
        </div>
        <?php endif; ?>
        <?php if ($isLcPayment): ?>
        <div data-fin-cost-form="lc">
        <?php // Only an order whose payment preset is a Letter of Credit has an LC / bank loan to record. ?>
        <?php $lcDetails = $orderLcDetails ?: ['lc_number' => null, 'lc_file_id' => null, 'bank_loan_amount' => null, 'bank_loan_interest_rate' => null, 'bank_loan_interest_paid' => null]; ?>
        <h3 style="font-size:0.95em; margin-top:0;">Letter of Credit &amp; Bank Loan</h3>
        <details class="how-it-works" data-step-note><summary>How it works</summary><p class="muted small">Export process steps 5-1a/5-2a/5-3a: only relevant if the client opted for payment by LC. Recording an interest-paid amount below automatically keeps a matching "Bank Loan Interest" row in Other Order Costs below in sync — editing it there directly isn't needed.</p></details>
        <div class="kv-grid">
          <div><span class="k">LC Number</span><span class="v"><?= htmlspecialchars($lcDetails['lc_number'] ?? '—') ?></span></div>
          <div><span class="k">LC Document</span><span class="v"><?php if (!empty($lcDetails['lc_file_id'])): ?><?php if (\App\Services\MoneyVisibility::canSeeFile((int) $lcDetails['lc_file_id'])): // QA R7-N06: no link that would answer 403 ?><a href="/file-store/<?= (int) $lcDetails['lc_file_id'] ?>/download" target="_blank">View LC</a><?php else: ?>View LC<?php endif; ?><?php else: ?>—<?php endif; ?></span></div>
          <div><span class="k">Bank Loan Amount</span><span class="v"><?= $lcDetails['bank_loan_amount'] !== null ? number_format((float) $lcDetails['bank_loan_amount'], 2) : '—' ?></span></div>
          <div><span class="k">Interest Rate</span><span class="v"><?= $lcDetails['bank_loan_interest_rate'] !== null ? number_format((float) $lcDetails['bank_loan_interest_rate'], 3) . '%' : '—' ?></span></div>
          <div><span class="k">Interest Paid</span><span class="v"><?= $lcDetails['bank_loan_interest_paid'] !== null ? number_format((float) $lcDetails['bank_loan_interest_paid'], 2) : '—' ?></span></div>
        </div>
        <details>
          <summary><?= $orderLcDetails ? 'Edit LC / bank loan details' : 'Record LC / bank loan details for this order' ?></summary>
          <form method="post" action="/orders/<?= (int) $order['id'] ?>/lc-details" enctype="multipart/form-data">
            <?= Csrf::field() ?>
            <label>LC Number<input type="text" name="lc_number" value="<?= htmlspecialchars($lcDetails['lc_number'] ?? '') ?>" placeholder="e.g. LC/ABN/2026/0451" maxlength="100"></label>
            <label>Final LC Document<input type="file" name="lc_file" accept=".pdf,.jpg,.jpeg,.png"></label>
            <label>Bank Loan Amount<input type="text" name="bank_loan_amount" value="<?= htmlspecialchars($lcDetails['bank_loan_amount'] !== null ? (string) $lcDetails['bank_loan_amount'] : '') ?>" placeholder="e.g. 500000.00"></label>
            <label>Interest Rate (%)<input type="text" name="bank_loan_interest_rate" value="<?= htmlspecialchars($lcDetails['bank_loan_interest_rate'] !== null ? (string) $lcDetails['bank_loan_interest_rate'] : '') ?>" placeholder="e.g. 9.50"></label>
            <label>Total Interest Paid<input type="text" name="bank_loan_interest_paid" value="<?= htmlspecialchars($lcDetails['bank_loan_interest_paid'] !== null ? (string) $lcDetails['bank_loan_interest_paid'] : '') ?>" placeholder="e.g. 4500.00"></label>
            <button type="submit" class="btn-sm">Save LC / Loan Details</button>
          </form>
        </details>
        </div>
        <?php endif; ?>
      </details>
      <?php if ($isLcPayment): ?>
      <?php // Owner decision 2026-10-29: the money the bank actually paid under the LC — it goes to Zoho Books as a payment against the CI. ?>
      <div id="lc-received">
      <h3 style="font-size:0.95em; margin-top:12px;">LC Payment Received</h3>
      <?php $__cur = (string) ($order['currency_code'] ?? 'INR'); ?>
      <?php if (!empty($orderLcDetails['lc_received_at'])): ?>
        <p>Paid by the bank on <strong><?= htmlspecialchars(\App\Helpers\Dates::short((string) $orderLcDetails['lc_received_at'])) ?></strong>: <?= htmlspecialchars($__cur) ?> <?= number_format((float) $orderLcDetails['lc_received_amount'], 2) ?> &middot; &#8377;<?= \App\Helpers\MoneyFormat::indian((float) $orderLcDetails['lc_inr_credited'], 2) ?> credited &middot; &#8377;<?= \App\Helpers\MoneyFormat::indian((float) $orderLcDetails['lc_bank_charges_inr'], 2) ?> bank charges<?= !empty($orderLcDetails['lc_zoho_synced_at']) ? ' &middot; <span class="muted">in Zoho Books</span>' : '' ?></p>
      <?php else: ?>
        <p class="muted small">Not recorded yet. When the bank pays under the LC (after the documents are presented), record it here: it goes to Zoho Books at the next sync (hourly, or Sync now) as the buyer's payment against the Commercial Invoice.</p>
      <?php endif; ?>
      <?php if (!empty($orderLcDetails['lc_received_at'])): ?>
        <?php // Owner decision 2026-10-29 (CAFIN change confirmed twice): the LC payment's FIRC / eBRC, like the other legs'. ?>
        <?php if (!empty($orderLcDetails['lc_firc_reference'])): ?>
          <p class="small">FIRC/eBRC: <strong><?= htmlspecialchars((string) $orderLcDetails['lc_firc_reference']) ?></strong> (<?= htmlspecialchars(\App\Helpers\Dates::short((string) $orderLcDetails['lc_firc_received_at'])) ?>)</p>
        <?php elseif (!empty($canEditInrActual)): ?>
          <form method="post" action="/orders/<?= (int) $order['id'] ?>/payment/lc/firc" class="field-grid">
            <?= Csrf::field() ?>
            <label>FIRC/eBRC reference *<input type="text" name="lc_firc_reference" required maxlength="100" placeholder="e.g. FIRC/HDFC/2026/0412"></label>
            <label>FIRC/eBRC date<input type="date" name="lc_firc_received_at" max="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>"></label>
            <div><button type="submit" class="btn-sm">Record FIRC/eBRC</button></div>
          </form>
        <?php else: ?>
          <p class="muted small">FIRC/eBRC not recorded yet.</p>
        <?php endif; ?>
      <?php endif; ?>
      <?php if (empty($orderLcDetails['lc_confirmed_at'])): ?>
        <p class="muted small">Confirm the LC usable (Step 5e) first.</p>
      <?php elseif (empty($orderLcDetails['lc_zoho_synced_at'])): ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/lc-received" class="field-grid">
        <?= Csrf::field() ?>
        <label>Date the bank paid *<input type="date" name="lc_received_at" required max="<?= date('Y-m-d') ?>" value="<?= htmlspecialchars((string) ($orderLcDetails['lc_received_at'] ?? '')) ?>"></label>
        <label>Amount paid under the LC (<?= htmlspecialchars($__cur) ?>) *<input type="number" name="lc_received_amount" required min="0.01" step="0.01" value="<?= htmlspecialchars((string) ($orderLcDetails['lc_received_amount'] ?? '')) ?>" placeholder="e.g. 45000.00"></label>
        <label>Rupees credited (&#8377;) *<input type="number" name="lc_inr_credited" required min="0.01" step="0.01" value="<?= htmlspecialchars((string) ($orderLcDetails['lc_inr_credited'] ?? '')) ?>" placeholder="e.g. 3700000.00"><small class="muted">As on the bank's credit advice.</small></label>
        <label>Bank charges deducted (&#8377;)<input type="number" name="lc_bank_charges_inr" min="0" step="0.01" value="<?= htmlspecialchars((string) ($orderLcDetails['lc_bank_charges_inr'] ?? '0')) ?>" placeholder="e.g. 2500.00"></label>
        <label style="grid-column:1 / -1">Bank reference of the credit * <small class="muted">(UTR / bank ref. / FIRC no. on the bank's advice)</small><input type="text" name="lc_bank_reference" required minlength="4" maxlength="100" pattern="[A-Za-z0-9][A-Za-z0-9 .\/_#:\(\)\-]*" value="<?= htmlspecialchars((string) ($orderLcDetails['lc_bank_reference'] ?? '')) ?>" placeholder="e.g. 0915-2026-778"><small class="muted">It goes into this payment's description here and in Zoho Books.</small></label>
        <div><button type="submit" class="btn-sm"><?= !empty($orderLcDetails['lc_received_at']) ? 'Update LC Payment' : 'Record LC Payment' ?></button></div>
      </form>
      <?php endif; ?>
      </div>
      <?php endif; ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/financials/costs-confirmed" class="fin-confirm">
        <?= Csrf::field() ?>
        <?php if (!empty($order['financials_costs_confirmed_at'])): ?>
          <span class="small">&#10003; Costs marked complete on <?= htmlspecialchars((string) $order['financials_costs_confirmed_at']) ?>.</span>
          <input type="hidden" name="action" value="reopen">
          <button type="submit" class="btn-sm btn-secondary">Reopen costs</button>
        <?php else: ?>
          <button type="submit" class="btn-sm">Costs are complete &rarr; next: 12b</button>
          <span class="muted small">You can still add a cost later.</span>
        <?php endif; ?>
      </form>
    </details>

    <div class="step-group-connector">then answer which government schemes apply</div>

    <details class="step-card" id="financials-12b"<?= $__finOpen('12b') ?>>
      <summary><?= $stepStatusIcon($__finIcon('12b')) ?><h2>Step 12b &middot; Export Benefit Eligibility</h2><span class="fin-sub-summary"><?= $__finPending > 0 ? $__finPending . ' still to answer' : count($__finEligible) . ' eligible' ?></span></summary>
        <details class="how-it-works" data-step-note><summary>How it works</summary><p class="muted small">Not every order qualifies for every scheme — resolve each one explicitly (never leave it "pending") so a report never has to guess whether "no claim" meant ineligible or forgotten. Marking the order fully settled (Step 13h) is blocked while any scheme here is still Pending.</p></details>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/export-benefit-schemes">
          <?= Csrf::field() ?>
          <table class="list">
            <tr><th>Scheme</th><th>Eligibility</th><th>Reason <small class="muted">(filled in when Not Eligible — edit if needed)</small></th></tr>
            <?php foreach ($exportBenefitEligibility as $__i => $sch): ?>
            <tr>
              <td><?= htmlspecialchars($sch['scheme_name']) ?>
                <input type="hidden" name="schemes[<?= (int) $__i ?>][scheme_name]" value="<?= htmlspecialchars($sch['scheme_name']) ?>">
                <?php if ($sch['resolved_at']): ?>
                <br><span class="muted small"><?= htmlspecialchars($sch['resolved_at']) ?><?php if ($sch['resolved_by_name']): ?> by <?= htmlspecialchars($sch['resolved_by_name']) ?><?php endif; ?></span>
                <?php endif; ?>
              </td>
              <td>
                <select name="schemes[<?= (int) $__i ?>][status]" data-scheme-status style="min-width:140px;" aria-label="Status">
                  <?php foreach (\App\Repositories\OrderExportBenefitSchemeRepository::STATUSES as $key => $label): ?>
                  <option value="<?= htmlspecialchars($key) ?>" <?= $sch['status'] === $key ? 'selected' : '' ?><?= $key === 'not_eligible' ? ' data-auto-reason="' . htmlspecialchars(\App\Repositories\OrderExportBenefitSchemeRepository::NOT_ELIGIBLE_REASON) . '"' : '' ?>><?= htmlspecialchars($label) ?></option>
                  <?php endforeach; ?>
                </select>
              </td>
              <td><input type="text" name="schemes[<?= (int) $__i ?>][reason]" value="<?= htmlspecialchars($sch['reason'] ?? '') ?>" placeholder="Why it doesn't apply to this order" data-scheme-reason aria-label="Why it doesn't apply to this order"></td>
            </tr>
            <?php endforeach; ?>
          </table>
          <button type="submit" class="btn-sm">Save All Schemes</button>
          <span class="muted small">Saves every row at once — only the rows you changed are updated.</span>
        </form>
    </details>

    <div class="step-group-connector">then review the profit and complete Step 12</div>

    <details class="step-card" id="financials-12c"<?= $__finOpen('12c') ?>>
      <summary><?= $stepStatusIcon($__finIcon('12c')) ?><h2>Step 12c &middot; Review Profit &amp; Complete Step 12</h2><span class="fin-sub-summary"><?php if ($profitability): ?><?= \App\Services\OrderProfitabilityService::viewerSeesIncentives() ? 'Net profit &#8377;' . \App\Helpers\MoneyFormat::indian($profitability['profit_after_incentive_inr'], 2) . ($profitability['incentives_locked'] ? '' : ' (estimated)') : 'Profit before incentives &#8377;' . \App\Helpers\MoneyFormat::indian($profitability['profit_before_commission_inr'], 2) ?><?php endif; ?></span></summary>
        <?php if ($profitability): ?>
          <h3 style="font-size:0.95em; margin-top:0;">Profitability Summary</h3>
          <div class="kv-grid">
            <div><span class="k">Revenue (INR)<?= $profitability['revenue_is_estimated'] ? ' — estimated' : '' ?></span><span class="v"><?= \App\Helpers\MoneyFormat::indian($profitability['revenue_inr'], 2) ?></span></div>
            <div><span class="k">Govt. Export Benefits (INR)<?= $profitability['export_benefits_is_estimated'] ? ' — claimed, not yet received' : '' ?></span><span class="v"><?= \App\Helpers\MoneyFormat::indian($profitability['export_benefits_inr'], 2) ?></span></div>
            <div><span class="k">Supplier Cost (INR)</span><span class="v"><?= \App\Helpers\MoneyFormat::indian($profitability['supplier_cost_inr'], 2) ?></span></div>
            <div><span class="k">Ocean Freight (INR)<?= $profitability['freight_from_bills'] ? ' — from the forwarder\'s bills' : '' ?></span><span class="v"><?= \App\Helpers\MoneyFormat::indian($profitability['freight_cost_inr'], 2) ?><?php if (!empty($profitability['freight_conversion_text'])): ?><br><small class="muted">Step 9a rate: <?= htmlspecialchars($profitability['freight_conversion_text']) ?></small><?php endif; ?></span></div>
            <div><span class="k">Insurance (INR)</span><span class="v"><?= \App\Helpers\MoneyFormat::indian($profitability['insurance_cost_inr'], 2) ?><?php if (!empty($profitability['insurance_conversion_text'])): ?><br><small class="muted">Step 9a: <?= htmlspecialchars($profitability['insurance_conversion_text']) ?></small><?php endif; ?></span></div>
            <div><span class="k">Logistics Bills — CHA / Transport (INR)</span><span class="v"><?= \App\Helpers\MoneyFormat::indian($profitability['logistics_cost_inr'], 2) ?></span></div>
            <div><span class="k">Order Expenses (INR)</span><span class="v"><?= \App\Helpers\MoneyFormat::indian($profitability['expenses_inr'], 2) ?></span></div>
            <div><span class="k">Expenses Booked in Zoho Books (INR)</span><span class="v"><?= \App\Helpers\MoneyFormat::indian($profitability['zoho_expenses_inr'], 2) ?></span></div>
            <div><span class="k">Other Costs (INR)<?= $profitability['travel_is_provisional'] ? '' : ' — travel % replaced by actual travel' ?></span><span class="v"><?= \App\Helpers\MoneyFormat::indian($profitability['other_costs_excl_incentives_inr'], 2) ?></span></div>
            <?php // Owner decision D-245 P5: commission and incentive shown apart, estimated until the MD locks the order (the locked figure then replaces the estimate). ?>
            <?php $__st = static fn (?string $s): string => \App\Services\OrderProfitabilityService::stateLabel($s); ?>
            <div><span class="k">Cost before Commission &amp; Incentive (INR)</span><span class="v"><?= \App\Helpers\MoneyFormat::indian($profitability['cost_before_incentives_inr'], 2) ?></span></div>
            <div><span class="k">Profit before Commission &amp; Incentive (INR)</span><span class="v"><?= \App\Helpers\MoneyFormat::indian($profitability['profit_before_commission_inr'], 2) ?></span></div>
            <?php if (\App\Services\OrderProfitabilityService::viewerSeesIncentives()): ?>
            <div><span class="k">Associate Commission (INR)<?= $profitability['commission_state'] !== null ? ' — ' . $__st($profitability['commission_state']) : '' ?></span><span class="v"><?= $profitability['commission_state'] !== null ? \App\Helpers\MoneyFormat::indian($profitability['commission_inr'], 2) : '— (no associate)' ?></span></div>
            <div><span class="k">Team Incentive (INR) — <?= $__st($profitability['incentive_state']) ?></span><span class="v"><?= \App\Helpers\MoneyFormat::indian($profitability['incentive_inr'], 2) ?></span></div>
            <div><span class="k">Order Profit after Commission &amp; Incentive (INR)<?= $profitability['incentives_locked'] ? '' : ' — estimated' ?></span><span class="v"><?= \App\Helpers\MoneyFormat::indian($profitability['profit_after_incentive_inr'], 2) ?></span></div>
            <div><span class="k">Order Margin % (after)</span><span class="v"><?= $profitability['margin_after_pct'] !== null ? number_format($profitability['margin_after_pct'], 2) . '%' : '—' ?></span></div>
            <?php else: ?>
            <div style="grid-column:1 / -1"><span class="k">Associate commission &amp; team incentive</span><span class="v muted small">Shown to whoever manages or pays incentives — the profit above is before them.</span></div>
            <?php endif; ?>
            <?php // Owner decision 2026-10-31 (option A): the GST on this order's purchases comes back through the period's LUT refund claim — information only, it stays in the cost. ?>
            <?php if (!empty($orderPurchaseGst) && $orderPurchaseGst['total'] > 0): ?>
            <div style="grid-column:1 / -1"><span class="k">For information — GST paid on this order's purchases (INR)</span><span class="v"><?= number_format($orderPurchaseGst['total'], 2) ?></span>
              <small class="muted" style="display:block">Supplier &#8377;<?= \App\Helpers\MoneyFormat::indian($orderPurchaseGst['supplier'], 2) ?> · logistics &#8377;<?= \App\Helpers\MoneyFormat::indian($orderPurchaseGst['logistics'], 2) ?>. Refundable under LUT: claimed for the whole period in <a href="/ca/gst-refunds">CA → GST refunds (LUT)</a>, not per order, so it is not added to this order's profit. It stays in the cost above.</small></div>
            <?php endif; ?>
          </div>
          <?php if (!empty($profitability['actual_money_only'])): // D-413 ?>
            <p class="muted small" data-actual-money-only>This order was cancelled or lost: only money that actually moved is counted — what the buyer paid (less a refund paid back), what was paid to the supplier, and real bills and expenses. Nothing is estimated.</p>
          <?php endif; ?>
          <?php if ($profitability['revenue_is_estimated']): ?>
            <p class="muted small">Revenue is estimated using the order's assumed exchange rate — it becomes the exact figure once both the advance and balance legs clear with their INR actual recorded. See <a href="/reports/order-profitability">the Order Profitability report</a> for every order side by side.</p>
          <?php endif; ?>
        <?php else: ?>
          <p class="muted">Not enough data recorded yet to compute profitability for this order.</p>
        <?php endif; ?>
      <p class="muted small">The internal financial annexure (CAFIN) is generated from <a href="#order-cafin">the CAFIN box at the top of this page</a> — available at any stage.</p>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/financials/complete" class="fin-confirm">
        <?= Csrf::field() ?>
        <?php if (!empty($order['financials_completed_at'])): ?>
          <span class="small">&#10003; Step 12 completed on <?= htmlspecialchars((string) $order['financials_completed_at']) ?><?= !empty($order['financials_completed_by']) ? ' by ' . htmlspecialchars($usersById[(int) $order['financials_completed_by']] ?? ('User #' . (int) $order['financials_completed_by'])) : '' ?>.</span>
          <input type="hidden" name="action" value="reopen">
          <button type="submit" class="btn-sm btn-secondary">Reopen Step 12</button>
        <?php elseif (!$__finSkipped): ?>
          <button type="submit" class="btn-sm btn-success">Mark Step 12 complete</button>
          <span class="muted small">Needs 12a marked complete and every scheme answered in 12b. Government benefits are recorded later, in Step 13g — just before the order is marked fully settled.</span>
        <?php endif; ?>
      </form>
      <?php // Owner request (2026-10-26, t4): skip Step 12 with a reason — figures stay blank, never 0. ?>
      <div class="financials-skip" style="margin-top:12px;border-top:1px solid var(--line);padding-top:10px;">
        <?php if (!empty($order['financials_skipped_at'])): ?>
          <p class="small">&#10003; <strong>Step 12 marked complete without financial figures</strong> on <?= htmlspecialchars((string) $order['financials_skipped_at']) ?><?= !empty($order['financials_skipped_by']) ? ' by ' . htmlspecialchars($usersById[(int) $order['financials_skipped_by']] ?? ('User #' . (int) $order['financials_skipped_by'])) : '' ?> — <?= htmlspecialchars((string) $order['financials_skip_reason']) ?>. Nothing was recorded as 0; you can still add figures above.</p>
          <form method="post" action="/orders/<?= (int) $order['id'] ?>/financials/skip/undo" style="display:inline">
            <?= Csrf::field() ?>
            <button type="submit" class="btn-sm btn-secondary">Reopen Step 12</button>
          </form>
        <?php else: ?>
          <form method="post" action="/orders/<?= (int) $order['id'] ?>/financials/skip" data-confirm="Mark Step 12 complete without recording these figures? Nothing will be saved as 0.">
            <?= Csrf::field() ?>
            <label>Skip financials — mark Step 12 complete <small class="muted">(nothing to record here, or figures will come later — reason required; nothing is written as 0, and export-benefit schemes still need answering before Mark Fully Settled)</small>
              <input type="text" name="skip_reason" required minlength="<?= \App\Helpers\ReasonValidator::MIN_LENGTH ?>" placeholder="Reason (mandatory)">
            </label>
            <button type="submit" class="btn-sm">Skip &amp; Mark Step 12 Complete</button>
          </form>
        <?php endif; ?>
      </div>
    </details>
    <?php if ($showIncentiveStep): // Owner decision 2026-10-30: Step 12d, manage_incentives only; 3 Nov 2026: hidden while the program is off (unless an associate is paid). ?>
      <div class="step-group-connector"><?= ($incentiveProgramOn ?? false) ? 'and the team\'s incentive' : 'and the associate\'s commission' ?></div>
      <?php require __DIR__ . '/_incentive.php'; ?>
    <?php endif; ?>
  </details>
  <?php endif; ?>

  <?php
    $despatchLocked = !$stage9 || $stage9['status'] === 'locked';
    // 90-item backlog #57 / Phase 6 Item 3: computed once here and
    // reused below to warn staff before they try to close — this is
    // now a real server-side hard gate too (see
    // DocumentGenerationService::closureBlockedBy()'s docblock and
    // OrderController::closeOrder()), not just a display-only hint.
    $__closeBlockedBy = $despatchLocked ? [] : DocumentGenerationService::closureBlockedBy((int) $order['id']);
    // Owner sequence (2026-10-26): 13c save the endorsement, 13d print it,
    // 13e mark the originals endorsed, 13f close, 13g government benefits
    // (owner decision 2026-10-27), 13h fully settled.
  ?>

  <details class="step-group" id="step-group-stage-9"<?= $stepCardOpen('13') ?>>
    <summary><?= $stepStatusIcon($stepStates['13']) ?><span class="step-group-num">STEP 13</span><h3>Closure &mdash; Documents &amp; Settlement</h3></summary>

  <details class="step-card" id="step-11a-coo-prep"<?= $subCardOpen('13', '13a') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('13', '13a')) ?><h2>Step 13a &middot; Generate COO Prep Sheet</h2></summary>
    <?php $__cooPrepLocked = !$stage8 || $stage8['status'] === 'locked'; // Owner 2 Nov 2026 (point 14): opens with Stage 8, not the balance ?>
    <?php if ($__cooPrepLocked): ?>
      <p class="muted">Opens once the BL is issued (Step 10) — you can prepare it before the balance is cleared.</p>
    <?php else: ?>
      <?php if ($despatchLocked): ?><p class="small review-banner info">&#8505; Prepared early — the Certificate of Origin can be applied for now; the original documents still go to the buyer only after the balance clears.</p><?php endif; ?>
      <h3 style="font-size:0.95em; margin-top:0;">COO Prep Sheet (internal — for the Chamber of Commerce application)</h3>
      <p class="muted small">Generates an internal worksheet summarizing everything needed to apply for the Certificate of Origin with the Chamber of Commerce — shipper, consignee, shipment, and cargo details, the same source data as the BL Instruction Sheet. Never shown to the client.</p>
      <?php if ($canGenerateComplianceDocuments): // QA Round 5, R5-20; D-226 Export Compliance ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/documents/generate" style="display:inline" onsubmit="return confirmDocumentRegeneration(this);">
        <?= Csrf::field() ?>
        <input type="hidden" name="document_type" value="COOPREP">
        <label class="checkbox-row" style="display:inline-block; margin:0 6pt 0 0; font-weight:normal;"><input type="checkbox" name="generate_pdf" value="1" checked disabled> PDF</label><input type="hidden" name="generate_pdf" value="1">
        <label class="checkbox-row" style="display:inline-block; margin:0 6pt 0 0; font-weight:normal;"><input type="checkbox" name="generate_docx" value="1"> DOCX</label>
        <?= $stepBadge('13a') ?><button type="submit" class="<?= $__docBtnClass('COOPREP') ?>" data-loading-text="Generating…">Generate COO Prep Sheet</button><?= $__docAlreadyNote('COOPREP') ?>
      </form>
      <?php endif; ?>
    <?php endif; ?>
  </details>

  <div class="step-group-connector">once the CHA delivers the original BLs</div>

  <details class="step-card" id="step-11b-bl-originals-received"<?= $subCardOpen('13', '13b') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('13', '13b')) ?><h2>Step 13b &middot; Record Original BLs Received from CHA</h2></summary>
    <?php if ($despatchLocked): ?>
      <p class="muted">Clear the balance payment first to unlock this gate.</p>
    <?php elseif (!$canManageShipping): ?>
      <p class="muted">Only Logistics can record the original BLs.</p>
    <?php elseif (!$shipping || !$shipping['bl_originals_received_at']): ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/bl-originals-received">
        <?= Csrf::field() ?>
        <label>No. of Original BL Copies Received *<input type="number" name="bl_originals_count" value="3" required min="1" max="10" step="1" placeholder="e.g. 3"></label>
        <?= $stepBadge('13b') ?><button type="submit" class="btn-sm">Record Original BLs Received from CHA</button>
      </form>
    <?php else: ?>
      <p class="muted small">Original BLs received (<?= (int) $shipping['bl_originals_received_count'] ?>).</p>
    <?php endif; ?>
  </details>

  <div class="step-group-connector">write up the endorsement</div>

  <details class="step-card" id="step-11d-bl-endorsement-save"<?= $subCardOpen('13', '13c') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('13', '13c')) ?><h2>Step 13c &middot; Save BL Endorsement Details</h2></summary>
    <?php if ($despatchLocked): ?>
      <p class="muted">Clear the balance payment first to unlock this gate.</p>
    <?php elseif ($canManageShipping && $shipping && $shipping['bl_originals_received_at']): ?>
      <details class="how-it-works" data-step-note><summary>How it works</summary><p class="muted small">Save these details, then generate the printable endorsement — it states who to endorse the BL to ("Pay to the order of"), the BL/vessel/voyage, both ports, the latest PI/CI references, and the authorised signatory, exactly as it should be written or stamped on the reverse of each original BL.</p></details>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/bl-endorsement">
        <?= Csrf::field() ?>
        <label>BL Number<input type="text" name="bl_number" value="<?= htmlspecialchars($blEndorsement['bl_number'] ?? $shipping['bl_number'] ?? '') ?>" placeholder="e.g. MAEU123456789" maxlength="60"></label>
        <label>Vessel / Voyage<input type="text" name="vessel_voyage" placeholder="e.g. MSC MAYA / 012W" value="<?= htmlspecialchars($blEndorsement['vessel_voyage'] ?? (trim(($shipping['vessel_name'] ?? '') . ' / ' . ($shipping['voyage_number'] ?? '')) !== '/' ? trim(($shipping['vessel_name'] ?? '') . ' / ' . ($shipping['voyage_number'] ?? '')) : '')) ?>" maxlength="150"></label>
        <label>Port of Loading<input type="text" name="port_of_loading" value="<?= htmlspecialchars($blEndorsement['port_of_loading'] ?? $order['port_of_loading_name'] ?? 'Chennai, India') ?>" placeholder="e.g. Chennai"></label>
        <label>Port of Discharge<input type="text" name="port_of_discharge" value="<?= htmlspecialchars($blEndorsement['port_of_discharge'] ?? $order['port_of_discharge_name'] ?? $order['port_of_discharge_text'] ?? '') ?>" placeholder="e.g. Rotterdam, Netherlands"></label>
        <label>Date of Endorsement<input type="date" name="date_of_endorsement" value="<?= htmlspecialchars($blEndorsement['date_of_endorsement'] ?? date('Y-m-d')) ?>"></label>
        <?= $stepBadge('13c') ?><button type="submit" class="btn-sm">Save BL Endorsement Details</button>
      </form>
    <?php else: ?>
      <p class="muted">Record the original BLs received first (Step 13b).</p>
    <?php endif; ?>
  </details>

  <div class="step-group-connector">print the endorsement for the courier pack</div>

  <details class="step-card" id="step-11f-bl-endorsement-generate"<?= $subCardOpen('13', '13d') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('13', '13d')) ?><h2>Step 13d &middot; Generate / Print BL Endorsement</h2></summary>
    <?php if ($despatchLocked): ?>
      <p class="muted">Clear the balance payment first to unlock this gate.</p>
    <?php elseif ($blEndorsement): ?>
      <?php if ($canManageShipping): // QA Round 5, R5-20 ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/bl-endorsement/generate" style="margin-top:8px;">
        <?= Csrf::field() ?>
        <?= $stepBadge('13d') ?><button type="submit" class="btn-sm btn-success">Generate / Print BL Endorsement</button>
      </form>
      <?php endif; ?>
      <?php if ($blEndorsementDoc): ?>
        <p class="small" style="margin-top:6px;">
          Latest: <?php if ($canDownloadPdf): ?><a href="/documents/<?= (int) $blEndorsementDoc['id'] ?>/download?format=pdf"><?= htmlspecialchars($blEndorsementDoc['document_reference']) ?></a><?php else: ?><?= htmlspecialchars($blEndorsementDoc['document_reference']) ?><?php endif; ?>
          (generated <?= htmlspecialchars((string) $blEndorsementDoc['generated_at']) ?>)
        </p>
      <?php endif; ?>
    <?php else: ?>
      <p class="muted">Save BL Endorsement Details first (Step 13c).</p>
    <?php endif; ?>
  </details>

  <div class="step-group-connector">endorse the original BLs over to the buyer's bank</div>

  <details class="step-card" id="step-11c-bl-endorsed-mark"<?= $subCardOpen('13', '13e') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('13', '13e')) ?><h2>Step 13e &middot; Mark Original BLs Endorsed by NexaCrest</h2></summary>
    <?php if ($despatchLocked): ?>
      <p class="muted">Clear the balance payment first to unlock this gate.</p>
    <?php elseif ($canManageShipping && $shipping && $shipping['bl_originals_received_at'] && !$shipping['bl_endorsed_at']): ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/bl-endorsed">
        <?= Csrf::field() ?>
        <?= $stepBadge('13e') ?><button type="submit" class="btn-sm">Mark Original BLs Endorsed by NexaCrest</button>
      </form>
    <?php elseif ($shipping && $shipping['bl_endorsed_at']): ?>
      <p class="muted small">Original BLs endorsed.</p>
    <?php else: ?>
      <p class="muted">Record the original BLs received first (Step 13b).</p>
    <?php endif; ?>
  </details>

  <div class="step-group-connector">once documents are despatched to the buyer</div>

  <details class="step-card" id="step-11g-close-order"<?= $subCardOpen('13', '13f') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('13', '13f')) ?><h2>Step 13f &middot; Close Order (Document Despatch)</h2></summary>
    <?php if ($orderClosed || $order['status'] === 'shipped_docs_sent'): ?>
      <p><strong>&#10003; Documents despatched.</strong> Courier tracking: <?= htmlspecialchars($shipping['courier_tracking_number'] ?? '—') ?> — see Step 13g (government benefits) and 13h to mark this order fully settled.</p>
    <?php elseif ($despatchLocked): ?>
      <p class="muted">Clear the balance payment first to unlock this gate.</p>
    <?php elseif (!$canCloseOrders): ?>
      <p class="muted">Only Export/Logistics can close this order.</p>
    <?php elseif (!empty($__closeBlockedBy)): ?>
      <p class="notice notice-error">⚠ Before closing: generate and get approval for <?= htmlspecialchars(implode(' and ', $__closeBlockedBy)) ?> above. Close Order is blocked until then<?= $canEditLockedData ? ' — or override below with a reason.' : '.' ?></p>
      <?php if ($canEditLockedData): ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/close" onsubmit="return confirmFieldOverride(this, 'closing this order without both required documents approved');" style="border:1px solid #D9822B; padding:10px; border-radius:4px;">
        <?= Csrf::field() ?>
        <input type="hidden" name="override_gate" value="1">
        <label>Courier Tracking Number *<input type="text" name="courier_tracking_number" required placeholder="e.g. DHL 1234567890" maxlength="100"></label>
        <?php // Owner request (3 Nov 2026): the courier charges go in with the tracking number — booked as an order cost at once. ?>
        <label>Courier company<input type="text" name="courier_company" maxlength="100" placeholder="e.g. DHL Express"></label>
        <label>Courier charges (&#8377;, incl. GST) <small class="muted">(optional — booked as the order cost "Courier Charges" now; goes to Zoho Books at the next sync)</small><input type="number" step="0.01" min="0" max="<?= number_format(\App\Services\CourierCharges::MAX_INR, 2, '.', '') ?>" name="courier_charges_inr" placeholder="e.g. 3540.00"></label>
        <label>Paid from
          <select name="courier_paid_from">
            <?php foreach (\App\Repositories\OrderCostEntryRepository::PAID_FROM as $__key => $__label): ?><option value="<?= htmlspecialchars($__key) ?>"<?= $__key === 'company_account' ? ' selected' : '' ?>><?= htmlspecialchars($__label) ?></option><?php endforeach; ?>
          </select>
        </label>
        <label>Reason for this override * <small class="muted">(minimum 10 characters — recorded in the audit log)</small>
          <textarea class="override-reason" name="override_reason" rows="2" required minlength="10" placeholder="At least 10 characters — say why"></textarea>
        </label>
        <?= $stepBadge('13f') ?><button type="submit" class="btn-sm btn-danger">Override &amp; Close Order</button>
      </form>
      <?php endif; ?>
    <?php else: ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/close">
        <?= Csrf::field() ?>
        <label>Courier Tracking Number *<input type="text" name="courier_tracking_number" required placeholder="e.g. DHL 1234567890" maxlength="100"></label>
        <?php // Owner request (3 Nov 2026): the courier charges go in with the tracking number — booked as an order cost at once. ?>
        <label>Courier company<input type="text" name="courier_company" maxlength="100" placeholder="e.g. DHL Express"></label>
        <label>Courier charges (&#8377;, incl. GST) <small class="muted">(optional — booked as the order cost "Courier Charges" now; goes to Zoho Books at the next sync)</small><input type="number" step="0.01" min="0" max="<?= number_format(\App\Services\CourierCharges::MAX_INR, 2, '.', '') ?>" name="courier_charges_inr" placeholder="e.g. 3540.00"></label>
        <label>Paid from
          <select name="courier_paid_from">
            <?php foreach (\App\Repositories\OrderCostEntryRepository::PAID_FROM as $__key => $__label): ?><option value="<?= htmlspecialchars($__key) ?>"<?= $__key === 'company_account' ? ' selected' : '' ?>><?= htmlspecialchars($__label) ?></option><?php endforeach; ?>
          </select>
        </label>
        <?= $stepBadge('13f') ?><button type="submit" class="btn-sm btn-success">Close Order — Complete Document Set Couriered to Buyer</button>
      </form>
    <?php endif; ?>
  </details>

  <div class="step-group-connector">then the government benefits — they usually arrive after the buyer has paid</div>

  <?php require __DIR__ . '/_compliance_tracking.php'; ?>
  <details class="step-card" id="step-13g-benefits"<?= $subCardOpen('13', '13g') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('13', '13g')) ?><h2>Step 13g &middot; Government Benefits &mdash; Claimed &amp; Received</h2><span class="fin-sub-summary"><?php if ($benefitSettlement['waiting'] !== []): ?><span class="phase-pill warn"><?= count($benefitSettlement['waiting']) ?> waiting for money</span><?php elseif ($benefitSettlement['unclaimed'] !== []): ?><?= count($benefitSettlement['unclaimed']) ?> not claimed yet<?php elseif ($benefitSettlement['undecided'] !== []): ?>eligibility not answered (12b)<?php else: ?>all received or skipped<?php endif; ?></span></summary>
    <?php
      // Owner decision D-226: Export Compliance answers the scheme eligibility here (Step 12b,
      // where Finance answers it, also shows the profit) — the same form and route.
      $__complianceOnly = $canFileBenefitClaims && !$canManageOrderFinancials;
      $__pendingSchemes = array_values(array_filter($exportBenefitEligibility, static fn(array $sch): bool => $sch['status'] === 'pending'));
    ?>
    <?php if ($__complianceOnly && $__pendingSchemes !== []): ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/export-benefit-schemes" id="step-13g-eligibility">
        <?= Csrf::field() ?>
        <p class="muted small"><strong>Which schemes is this order eligible for?</strong> Answer each one (never leave it Pending) — Mark Fully Settled waits for every answer.</p>
        <table class="list">
          <tr><th>Scheme</th><th>Eligibility</th><th>Reason <small class="muted">(required when Not Eligible)</small></th></tr>
          <?php foreach ($__pendingSchemes as $__i => $sch): ?>
          <tr>
            <td><?= htmlspecialchars($sch['scheme_name']) ?><input type="hidden" name="schemes[<?= (int) $__i ?>][scheme_name]" value="<?= htmlspecialchars($sch['scheme_name']) ?>"></td>
            <td>
              <select name="schemes[<?= (int) $__i ?>][status]" data-scheme-status style="min-width:140px;" aria-label="Eligibility">
                <?php foreach (\App\Repositories\OrderExportBenefitSchemeRepository::STATUSES as $key => $label): ?>
                <option value="<?= htmlspecialchars($key) ?>" <?= $sch['status'] === $key ? 'selected' : '' ?><?= $key === 'not_eligible' ? ' data-auto-reason="' . htmlspecialchars(\App\Repositories\OrderExportBenefitSchemeRepository::NOT_ELIGIBLE_REASON) . '"' : '' ?>><?= htmlspecialchars($label) ?></option>
                <?php endforeach; ?>
              </select>
            </td>
            <td><input type="text" name="schemes[<?= (int) $__i ?>][reason]" value="<?= htmlspecialchars((string) ($sch['reason'] ?? '')) ?>" placeholder="e.g. Product not covered by the scheme" data-scheme-reason aria-label="Reason"></td>
          </tr>
          <?php endforeach; ?>
        </table>
        <button type="submit" class="btn-sm">Save Eligibility</button>
      </form>
    <?php endif; ?>
    <?php if (!$orderClosed && $order['status'] !== 'shipped_docs_sent'): ?>
      <p class="muted">Not applicable until the order is complete — claims are recorded here once the documents are sent to the buyer (Step 13f) and the balance has landed.</p>
    <?php else: ?>
    <?php if ($benefitSettlement['undecided'] !== []): ?>
      <p class="review-banner warn">&#9888; Answer the scheme eligibility first (Step 12b): <?= htmlspecialchars(implode(', ', $benefitSettlement['undecided'])) ?>.</p>
    <?php endif; ?>
    <?php if (!$canManageOrderFinancials): ?>
      <table class="list">
        <tr><th>Scheme</th><th>Status</th></tr>
        <?php foreach ($benefitSettlement['schemes'] as $__s): ?>
          <?php if ($__s['settlement'] === 'not_eligible') { continue; } ?>
          <tr><td><?= htmlspecialchars($__s['scheme_name']) ?></td><td><?= htmlspecialchars(['undecided' => 'Eligibility not answered', 'skipped' => 'Skipped', 'received' => 'Received', 'waiting' => 'Claimed — waiting for money', 'unclaimed' => 'Not claimed yet'][$__s['settlement']]) ?></td></tr>
        <?php endforeach; ?>
      </table>
      <?php if ($__complianceOnly && in_array($order['status'], ['shipped_docs_sent', 'complete'], true) && !empty($payment['balance_remittance_received_at']) && $benefitSettlement['unclaimed'] !== []): ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/export-benefits" id="step-13g-file-claim" class="field-grid">
        <?= Csrf::field() ?>
        <p class="muted small full"><strong>File a claim</strong> once it is submitted to the government portal. The money received is recorded by Accounts &amp; Finance.</p>
        <label>Scheme *
          <select name="scheme_name" required>
            <option value="">Choose…</option>
            <?php foreach ($benefitSettlement['unclaimed'] as $__name): ?>
              <option value="<?= htmlspecialchars($__name) ?>"><?= htmlspecialchars($__name) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Reference Number (shipping bill / scroll no.)<input type="text" name="reference_number" placeholder="e.g. SB 1234567 / scroll 98765" maxlength="100"></label>
        <label>Claimed Amount (&#8377;) *<input type="number" step="0.01" min="0.01" name="claimed_amount" required placeholder="e.g. 25000.00"></label>
        <label>Claimed On *<input type="date" name="claimed_at" value="<?= date('Y-m-d') ?>" required></label>
        <input type="hidden" name="currency_code" value="INR">
        <label>Notes<input type="text" name="notes" placeholder="Optional — e.g. filed on ICEGATE"></label>
        <button type="submit" class="btn-sm">File Claim</button>
      </form>
      <?php endif; ?>
      <p class="muted small"><?= $__complianceOnly ? 'Eligibility and claims are filed by Export Compliance; the money received is recorded by users with the "Manage order financials" permission.' : 'Recorded by users with the "Manage order financials" permission.' ?></p>
    <?php else: ?>
      <details class="how-it-works" data-step-note><summary>How it works</summary><p class="muted small">The government benefits usually arrive after the buyer has paid in full. One row per claim, plus an empty row for each eligible scheme not claimed yet: fill in the claim when you file it and the <strong>received amount when the money lands</strong>, then <strong>Save Benefits</strong> — or skip a scheme you will not claim (reason required). The order can be marked fully settled (13h) once every eligible scheme is received or skipped.</p></details>
      <?php if (!$__benefitsApplicable): ?>
        <p class="review-banner warn">&#9888; Not applicable until the order is complete and the CI (balance) remittance has been received — claims are recorded here once the documents are sent to the buyer (13f) and the balance has landed.</p>
      <?php elseif ($__finEligible === [] && $orderBenefitClaims === []): ?>
        <p class="muted"><?= $__finPending > 0 ? 'Answer the eligibility in 12b first — eligible schemes appear here.' : 'No scheme is eligible on this order — nothing to claim.' ?></p>
      <?php else: ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/export-benefits/save-all">
        <?= Csrf::field() ?>
        <table class="list fin-benefits">
          <tr><th>Scheme</th><th>Claimed (&#8377;)</th><th>Received (&#8377;)</th></tr>
          <?php $__row = 0; ?>
          <?php foreach ($orderBenefitClaims as $b): ?>
          <tr>
            <td><strong><?= htmlspecialchars($b['scheme_name']) ?></strong><input type="hidden" name="benefits[<?= $__row ?>][benefit_id]" value="<?= (int) $b['id'] ?>"><br><?= $b['received_amount'] !== null ? '<span class="badge good">Received</span>' : '<span class="badge">Claimed — waiting</span>' ?></td>
            <td><?= number_format((float) $b['claimed_amount'], 2) ?><br><span class="muted small"><?= htmlspecialchars($b['reference_number'] ?? 'no ref.') ?> · <?= htmlspecialchars((string) $b['claimed_at']) ?></span></td>
            <?php if ($b['received_amount'] !== null): ?>
            <td><?= number_format((float) $b['received_amount'], 2) ?><br><span class="muted small">on <?= htmlspecialchars((string) $b['received_at']) ?></span></td>
            <?php else: ?>
            <td class="fin-claim-cell">
              <input type="number" step="0.01" min="0" name="benefits[<?= $__row ?>][received_amount]" placeholder="Amount received" aria-label="<?= htmlspecialchars($b['scheme_name']) ?> received amount">
              <input type="date" name="benefits[<?= $__row ?>][received_at]" value="<?= date('Y-m-d') ?>" aria-label="<?= htmlspecialchars($b['scheme_name']) ?> received on">
              <input type="text" name="benefits[<?= $__row ?>][received_reference]" minlength="4" maxlength="100" pattern="[A-Za-z0-9][A-Za-z0-9 .\/_#:\(\)\-]*" data-required-if="benefits[<?= $__row ?>][received_amount]" data-required-if-message="Say how it was credited (bank UTR / e-scrip no.)." placeholder="Credited by: UTR / e-scrip no." aria-label="<?= htmlspecialchars($b['scheme_name']) ?> credited by (bank UTR / e-scrip no.)">
            </td>
            <?php endif; ?>
          </tr>
          <?php $__row++; endforeach; ?>
          <?php foreach ($__finEligible as $sch): ?>
            <?php if (in_array($sch['scheme_name'], $__finClaimedNames, true)) { continue; } ?>
          <tr>
            <td><strong><?= htmlspecialchars($sch['scheme_name']) ?></strong><input type="hidden" name="benefits[<?= $__row ?>][scheme_name]" value="<?= htmlspecialchars($sch['scheme_name']) ?>"><br><span class="badge warn">Not claimed</span></td>
            <td class="fin-claim-cell">
              <input type="number" step="0.01" min="0" name="benefits[<?= $__row ?>][claimed_amount]" placeholder="Amount claimed" aria-label="<?= htmlspecialchars($sch['scheme_name']) ?> claimed amount"<?= $__benefitsDisabled ?>>
              <input type="text" name="benefits[<?= $__row ?>][reference_number]" placeholder="Shipping bill / scroll no." aria-label="<?= htmlspecialchars($sch['scheme_name']) ?> claim reference"<?= $__benefitsDisabled ?>>
              <input type="date" name="benefits[<?= $__row ?>][claimed_at]" value="<?= date('Y-m-d') ?>" aria-label="<?= htmlspecialchars($sch['scheme_name']) ?> claimed on"<?= $__benefitsDisabled ?>>
            </td>
            <td class="fin-claim-cell">
              <input type="number" step="0.01" min="0" name="benefits[<?= $__row ?>][received_amount]" placeholder="If already received" aria-label="<?= htmlspecialchars($sch['scheme_name']) ?> received amount"<?= $__benefitsDisabled ?>>
              <input type="date" name="benefits[<?= $__row ?>][received_at]" value="<?= date('Y-m-d') ?>" aria-label="<?= htmlspecialchars($sch['scheme_name']) ?> received on"<?= $__benefitsDisabled ?>>
              <input type="text" name="benefits[<?= $__row ?>][received_reference]" minlength="4" maxlength="100" pattern="[A-Za-z0-9][A-Za-z0-9 .\/_#:\(\)\-]*" data-required-if="benefits[<?= $__row ?>][received_amount]" data-required-if-message="Say how it was credited (bank UTR / e-scrip no.)." placeholder="Credited by: UTR / e-scrip no." aria-label="<?= htmlspecialchars($sch['scheme_name']) ?> credited by (bank UTR / e-scrip no.)"<?= $__benefitsDisabled ?>>
            </td>
          </tr>
          <?php $__row++; endforeach; ?>
        </table>
        <button type="submit" class="btn-sm"<?= $__benefitsApplicable || $__finWaiting > 0 ? '' : ' disabled' ?>>Save Benefits</button>
      </form>
      <?php endif; ?>
      <?php // Owner request (2026-10-27): a wrongly typed claim can be corrected or deleted (reason required, audit-logged). ?>
      <?php if (!empty($orderBenefitClaims) && $__benefitsApplicable): ?>
      <details class="fin-more-claim" id="step-13g-corrections">
        <summary class="muted small">Correct or delete a recorded claim (typed a wrong amount? fix it here — a reason is required)</summary>
        <?php foreach ($orderBenefitClaims as $b): ?>
          <div class="card-nested fin-correct-claim">
            <strong><?= htmlspecialchars($b['scheme_name']) ?></strong> <span class="muted small">— claimed &#8377;<?= \App\Helpers\MoneyFormat::indian((float) $b['claimed_amount'], 2) ?> on <?= htmlspecialchars((string) $b['claimed_at']) ?><?= $b['received_amount'] !== null ? ', received &#8377;' . number_format((float) $b['received_amount'], 2) : '' ?></span>
            <form method="post" action="/orders/<?= (int) $order['id'] ?>/export-benefits/<?= (int) $b['id'] ?>/correct" class="field-grid">
              <?= Csrf::field() ?>
              <label>Claimed (&#8377;) *<input type="number" step="0.01" min="0.01" name="claimed_amount" required value="<?= htmlspecialchars((string) $b['claimed_amount']) ?>" placeholder="e.g. 25000.00"></label>
              <label>Claimed On *<input type="date" name="claimed_at" required value="<?= htmlspecialchars((string) $b['claimed_at']) ?>"></label>
              <label>Claim Ref.<input type="text" name="reference_number" value="<?= htmlspecialchars((string) ($b['reference_number'] ?? '')) ?>" placeholder="e.g. REF-2026-001" maxlength="100"></label>
              <label>Received (&#8377;) <small class="muted">(empty = not received yet)</small><input type="number" step="0.01" min="0" name="received_amount" value="<?= htmlspecialchars((string) ($b['received_amount'] ?? '')) ?>" placeholder="e.g. 1500.00"></label>
              <label>Received On<input type="date" name="received_at" value="<?= htmlspecialchars((string) ($b['received_at'] ?? date('Y-m-d'))) ?>"></label>
              <label>Credited by <small class="muted">(bank UTR / e-scrip no.; needed with a received amount)</small><input type="text" name="received_reference" minlength="4" maxlength="100" pattern="[A-Za-z0-9][A-Za-z0-9 .\/_#:\(\)\-]*" data-required-if="received_amount" data-required-if-message="Say how it was credited (bank UTR / e-scrip no.)." value="<?= htmlspecialchars((string) ($b['received_reference'] ?? '')) ?>" placeholder="e.g. HDFCN26304123456"></label>
              <label class="full">Reason for the correction *<input type="text" name="reason" required minlength="10" placeholder="e.g. Typed 50,000 instead of 5,000"></label>
              <div><button type="submit" class="btn-sm">Save Correction</button></div>
            </form>
            <form method="post" action="/orders/<?= (int) $order['id'] ?>/export-benefits/<?= (int) $b['id'] ?>/delete" class="fin-delete-claim" data-confirm="Delete this <?= htmlspecialchars((string) $b['scheme_name'], ENT_QUOTES) ?> claim? This cannot be undone (it stays in the audit log).">
              <?= Csrf::field() ?>
              <input type="text" name="reason" required minlength="10" placeholder="Reason for deleting (e.g. recorded twice by mistake)" aria-label="Reason for deleting the <?= htmlspecialchars($b['scheme_name']) ?> claim">
              <button type="submit" class="btn-sm btn-danger">Delete Claim</button>
            </form>
          </div>
        <?php endforeach; ?>
      </details>
      <?php endif; ?>
      <?php if ($__benefitsApplicable): ?>
      <details class="fin-more-claim">
        <summary class="muted small">Record another claim (a second claim on the same scheme, or a scheme not listed above)</summary>
          <form method="post" action="/orders/<?= (int) $order['id'] ?>/export-benefits">
            <?= Csrf::field() ?>
            <label>Scheme *
              <select name="scheme_name" required>
                <option value="">Choose…</option>
                <?php foreach ($exportBenefitSchemes as $opt): ?>
                  <option value="<?= htmlspecialchars($opt['option_value']) ?>"><?= htmlspecialchars($opt['option_value']) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label>Reference Number (shipping bill / scroll no.)<input type="text" name="reference_number" placeholder="e.g. REF-2026-001" maxlength="100"></label>
            <label>Claimed Amount *<input type="text" name="claimed_amount" required placeholder="e.g. 25000.00"></label>
            <label>Claimed On *<input type="date" name="claimed_at" value="<?= date('Y-m-d') ?>" required></label>
            <p class="muted small">Amounts are in rupees (₹): export benefits are credited in INR.</p>
            <label>Notes<input type="text" name="notes" placeholder="Optional notes"></label>
            <button type="submit" class="btn-sm">Record Claim</button>
          </form>
      </details>
      <?php endif; ?>

      <?php // Owner decision (2026-10-27): skip a scheme the company won't claim (or whose money will never come). ?>
      <?php $__skippable = array_merge($benefitSettlement['unclaimed'], $benefitSettlement['waiting']); ?>
      <?php $__skippedRows = array_values(array_filter($benefitSettlement['schemes'], static fn($r) => $r['settlement'] === 'skipped')); ?>
      <?php if ($__skippedRows !== []): ?>
        <table class="list">
          <tr><th>Skipped scheme</th><th>Reason</th><th></th></tr>
          <?php foreach ($__skippedRows as $__s): ?>
          <tr>
            <td><strong><?= htmlspecialchars($__s['scheme_name']) ?></strong><br><span class="badge">Skipped</span></td>
            <td class="small"><?= htmlspecialchars((string) $__s['claim_skip_reason']) ?></td>
            <td>
              <form method="post" action="/orders/<?= (int) $order['id'] ?>/export-benefits/skip">
                <?= Csrf::field() ?>
                <input type="hidden" name="action" value="undo">
                <input type="hidden" name="scheme_name" value="<?= htmlspecialchars($__s['scheme_name']) ?>">
                <button type="submit" class="btn-sm btn-secondary">Undo skip</button>
              </form>
            </td>
          </tr>
          <?php endforeach; ?>
        </table>
      <?php endif; ?>
      <?php if ($__skippable !== []): ?>
      <details class="fin-more-claim" id="step-13g-skip">
        <summary class="muted small">Not claiming a scheme, or its money will never come? Skip it here (reason required)</summary>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/export-benefits/skip" class="field-grid">
          <?= Csrf::field() ?>
          <label>Scheme
            <select name="scheme_name">
              <?php foreach ($__skippable as $__name): ?>
                <option value="<?= htmlspecialchars($__name) ?>"><?= htmlspecialchars($__name) ?></option>
              <?php endforeach; ?>
              <?php if (count($__skippable) > 1): ?><option value="">All <?= count($__skippable) ?> still open</option><?php endif; ?>
            </select>
          </label>
          <label class="full">Reason *<input type="text" name="reason" required minlength="10" placeholder="e.g. Below the minimum claim amount — not worth filing"></label>
          <div><button type="submit" class="btn-sm btn-secondary">Skip — not claiming</button></div>
        </form>
      </details>
      <?php endif; ?>
    <?php endif; ?>
    <?php if (!$benefitSettlement['done'] && $order['status'] === 'shipped_docs_sent' && $canSettleOrders && $canEditLockedData): ?>
      <details>
        <summary class="small">Override &amp; fully settle anyway (a benefit genuinely never arriving)</summary>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/mark-fully-settled" onsubmit="return confirmFieldOverride(this, 'fully settling this order with a benefit claim still outstanding');" style="border:1px solid #D9822B; padding:10px; border-radius:4px;">
          <?= Csrf::field() ?>
          <input type="hidden" name="override_gate" value="1">
          <label>Reason for this override * <small class="muted">(minimum 10 characters — recorded in the audit log)</small>
            <textarea class="override-reason" name="override_reason" rows="2" required minlength="10" placeholder="At least 10 characters — say why"></textarea>
          </label>
          <button type="submit" class="btn-sm btn-danger">Override &amp; Mark Fully Settled</button>
        </form>
      </details>
    <?php endif; ?>
    <?php endif; ?>
  </details>

  <div class="step-group-connector">last — once every benefit is received or skipped</div>

  <details class="step-card" id="step-despatch"<?= $subCardOpen('13', '13h') ?>>
    <summary><?= $stepStatusIcon($subStepStatus('13', '13h')) ?><h2>Step 13h &middot; Mark Fully Settled</h2></summary>
    <?php if ($orderClosed): ?>
      <p><strong>&#10003; Order fully settled and closed.</strong> Courier tracking: <?= htmlspecialchars($shipping['courier_tracking_number'] ?? '—') ?></p>
    <?php elseif ($order['status'] === 'shipped_docs_sent'): ?>
      <p><strong>&#10003; Documents sent to buyer.</strong> Courier tracking: <?= htmlspecialchars($shipping['courier_tracking_number'] ?? '—') ?> — this order now shows as done to the client, but stays open internally for government export benefits (see Order Financials above).</p>
      <?php if ($canSettleOrders): ?>
      <form method="post" action="/orders/<?= (int) $order['id'] ?>/mark-fully-settled" onsubmit="return confirm('Mark this order fully settled and close it? This is the final, locked close.');">
        <?= Csrf::field() ?>
        <?= $stepBadge('13h') ?><button type="submit" class="btn-sm btn-success">Mark Fully Settled</button>
      </form>
      <p class="muted small">Blocked until Step 13g is done — every eligible government export benefit received, or skipped with a reason.</p>
      <?php // Owner decision (2 Nov 2026, Q-6a): a missing eBRC / FIRC is a warning here, never a block. ?>
      <?php $__missingFirc = \App\Services\ComplianceTrackingService::missingFircLegs((int) $order['id']); ?>
      <?php if ($__missingFirc !== []): ?>
        <p class="review-banner warn" id="missing-firc-warning">&#9888; No FIRC / eBRC reference yet for: <?= htmlspecialchars(implode(', ', array_map(static fn (array $m): string => $m['label'] . (!empty($sees['buyer_payments']) ? ' (' . $m['currency'] . ' ' . number_format($m['amount'], 2) . ')' : '') . ' — received ' . $m['received_at'], $__missingFirc))) ?>. You can still settle the order; it stays on the <a href="/reports/missing-ebrc">Missing eBRC / FIRC</a> list until the reference is recorded.</p>
      <?php endif; ?>
      <?php
        // Owner decision (2026-10-27): unpaid supplier / logistics bills are a
        // warning here, not a block — accounts may settle vendor bills later.
        $__unpaidBills = array_values(array_filter($vendorBills, static fn (array $b): bool => !$b['settled']));
      ?>
      <?php if ($__unpaidBills !== []): ?>
        <p class="review-banner warn" id="unpaid-vendor-bills-warning">&#9888; <?= count($__unpaidBills) ?> vendor bill<?= count($__unpaidBills) === 1 ? '' : 's' ?> still unpaid: &#8377;<?= \App\Helpers\MoneyFormat::indian(array_sum(array_map(static fn (array $b): float => $b['remaining'], $__unpaidBills)), 2) ?> due
          (<?= htmlspecialchars(implode(', ', array_map(static fn (array $b): string => ($b['vendor_kind'] === 'supplier' ? 'Supplier' : (string) ($b['partner_name'] ?? 'Logistics')) . ' ' . $b['bill_no'], $__unpaidBills))) ?>) — you can still mark the order fully settled.</p>
      <?php endif; ?>
      <?php if ($canEditLockedData): ?>
      <details>
        <summary class="small">Override &amp; fully settle anyway (benefit genuinely never arriving)</summary>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/mark-fully-settled" onsubmit="return confirmFieldOverride(this, 'fully settling this order with a benefit claim still outstanding');" style="border:1px solid #D9822B; padding:10px; border-radius:4px;">
          <?= Csrf::field() ?>
          <input type="hidden" name="override_gate" value="1">
          <label>Reason for this override * <small class="muted">(minimum 10 characters — recorded in the audit log)</small>
            <textarea class="override-reason" name="override_reason" rows="2" required minlength="10" placeholder="At least 10 characters — say why"></textarea>
          </label>
          <button type="submit" class="btn-sm btn-danger">Override &amp; Mark Fully Settled</button>
        </form>
      </details>
      <?php endif; ?>
      <?php else: ?>
      <p class="muted">Only Export/Logistics can mark this order fully settled.</p>
      <?php endif; ?>
    <?php else: ?>
      <p class="muted">Close the order first (Step 13f).</p>
    <?php endif; ?>
  </details>

  </details>

  <details class="step-card" id="step-complete"<?= $stepCardOpen('19') ?>>
    <summary><?= $stepStatusIcon($stepStates['19']) ?><span class="step-group-num">STEP 19</span><h2>Order Complete</h2></summary>
    <?php if ($orderClosed): ?>
      <p><strong>&#10003; This order is fully settled and closed.</strong> Nothing further is needed.</p>
    <?php else: ?>
      <p class="muted">Not yet complete — finish Step 13h above (Mark Fully Settled) to close this order.</p>
    <?php endif; ?>
  </details>

  </details>

  <details class="phase-group" id="phase-aftersales"<?= $phaseOpen('aftersales') ?>>
    <?= $phaseSummary('aftersales', ($openComplaintCount > 0 ? '<span class="phase-pill warn">' . (int) $openComplaintCount . ' open complaint' . ($openComplaintCount === 1 ? '' : 's') . '</span>' : '') . ($openDisputeCount > 0 ? '<span class="phase-pill warn">' . (int) $openDisputeCount . ' open dispute' . ($openDisputeCount === 1 ? '' : 's') . '</span>' : '')) ?>

  <?php if ($canManageOrders): ?>
  <details class="step-card step-card-reference" id="amendments">
    <summary><h2>Amendments <small class="muted">(reference — mutually-agreed term changes)</small></h2></summary>
    <p class="muted">Mutually-agreed changes to this order's terms (payment terms, pricing, quantity, etc), each going through its own maker-checker approval — a different process from a buyer complaint or claim, which belongs under Disputes.</p>
    <p><a href="/orders/<?= (int) $order['id'] ?>/amendments">Amendments (<?= (int) $amendmentCount ?>) — payment terms, products &amp; prices</a></p>
  </details>
  <?php endif; ?>

  <details class="step-card" id="step-additional-documents"<?= $stepCardOpen('14') ?>>
    <summary><?= $stepStatusIcon($stepStates['14']) ?><span class="step-group-num">STEP 14</span><h2>Additional Documents</h2></summary>
    <p class="muted small">Free-form extras that do not fit a fixed document type, e.g. a buyer-supplied certificate template or a special packing instruction sheet. Every generated document for this order is listed in the Documents tab.</p>
    <table class="list">
      <tr><th>Title</th><th>Notes</th><th>File</th><th>Uploaded</th><th></th></tr>
      <?php foreach ($additionalDocuments as $ad): ?>
      <tr>
        <td><?= htmlspecialchars($ad['document_type_label'] ?? '') ?></td>
        <td class="muted small"><?= htmlspecialchars($ad['notes'] ?? '') ?></td>
        <td><?php if (\App\Services\MoneyVisibility::canSeeFile((int) $ad['id'])): // QA R7-N06: no link that would answer 403 ?><a href="/file-store/<?= (int) $ad['id'] ?>/download"><?= htmlspecialchars($ad['original_filename']) ?></a><?php else: ?><?= htmlspecialchars($ad['original_filename']) ?><?php endif; ?></td>
        <td><?= htmlspecialchars((string) $ad['uploaded_at']) ?><?php if (!empty($ad['uploaded_by_name'])): ?> <span class="muted small">by <?= htmlspecialchars($ad['uploaded_by_name']) ?></span><?php endif; ?></td>
        <td>
          <?php if ($canManageOrders): ?>
          <form method="post" action="/orders/<?= (int) $order['id'] ?>/additional-documents/<?= (int) $ad['id'] ?>/delete" style="display:inline" onsubmit="return confirmRemoveAdditionalDocument(this);">
            <?= Csrf::field() ?>
            <input type="hidden" name="reason" class="remove-additional-document-reason">
            <button type="button" class="btn-sm btn-danger-outline" onclick="promptRemoveAdditionalDocument(this)">Remove</button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (empty($additionalDocuments)): ?>
      <tr><td colspan="5" class="muted">No additional documents attached yet.</td></tr>
      <?php endif; ?>
    </table>
    <?php if ($canManageOrders || $canUploadOrderDocuments): // D-226: Export Compliance attaches government / agency documents ?>
    <form method="post" action="/orders/<?= (int) $order['id'] ?>/additional-documents" enctype="multipart/form-data" style="margin-top:6px;display:flex;gap:8px;align-items:flex-start;flex-wrap:wrap">
      <?= Csrf::field() ?>
      <input type="text" name="title" placeholder="Title *" required style="width:220px" aria-label="Title">
      <input type="text" name="notes" placeholder="Notes (optional)" style="width:260px" aria-label="Notes">
      <input type="file" name="document" required aria-label="Document">
      <button type="submit" class="btn-sm">Attach Document</button>
    </form>
    <?php endif; ?>
    <?php if ($canManageOrders): ?><p class="muted small" style="margin-top:8px;"><a href="/orders/<?= (int) $order['id'] ?>/additional-documents/removed">Show removed documents</a></p><?php endif; ?>
  </details>

  <details class="step-card" id="order-feedback"<?= $stepCardOpen('16') ?>>
    <summary><?= $stepStatusIcon($stepStates['16']) ?><span class="step-group-num">STEP 16</span><h2>Order Feedback</h2></summary>
    <?php if (empty($orderFeedback)): ?>
      <p class="muted">The client hasn't submitted feedback for this order yet.</p>
      <?php if ($canManageOrders && in_array($order['status'], ['shipped_docs_sent', 'complete'], true)): ?>
        <p class="muted small">If the client told you how the order went over the phone or in person instead of using the portal, record it here on their behalf.</p>
        <form method="post" action="/orders/<?= (int) $order['id'] ?>/feedback">
          <?= Csrf::field() ?>
          <label>Rating
            <select name="rating" required>
              <option value="">Choose a rating…</option>
              <?php for ($i = 5; $i >= 1; $i--): ?>
                <option value="<?= $i ?>"><?= str_repeat('★', $i) ?><?= str_repeat('☆', 5 - $i) ?> (<?= $i ?>/5)</option>
              <?php endfor; ?>
            </select>
          </label>
          <label>Feedback / testimonial
            <textarea name="comments" rows="4" placeholder="Type your comments"><?= htmlspecialchars($testimonialSuggestion ?? '') ?></textarea>
          </label>
          <p class="muted small">A suggested testimonial written from this order's details — change it to what the client actually told you before recording it.</p>
          <button type="submit" class="btn-sm">Record Feedback</button>
        </form>
      <?php endif; ?>
    <?php else: ?>
      <div class="kv-grid">
        <div><span class="k">Rating</span><span class="v"><?= str_repeat('★', (int) $orderFeedback['rating']) ?><?= str_repeat('☆', 5 - (int) $orderFeedback['rating']) ?> (<?= (int) $orderFeedback['rating'] ?>/5)</span></div>
        <div><span class="k">Submitted</span><span class="v"><?= htmlspecialchars(Dates::human($orderFeedback['submitted_at'])) ?></span></div>
        <div class="full"><span class="k">Comments</span><span class="v"><?= $orderFeedback['comments'] ? nl2br(htmlspecialchars($orderFeedback['comments'])) : '—' ?></span></div>
      </div>
    <?php endif; ?>
  </details>

  <details class="step-card" id="complaints"<?= $stepCardOpen('17') ?>>
    <summary><?= $stepStatusIcon($stepStates['17']) ?><span class="step-group-num">STEP 17</span><h2>Complaints</h2></summary>
    <p class="muted">A process issue or flaw the client flagged for us to fix next time — separate from Disputes below, and always available to the client regardless of the Dispute toggle.</p>
    <p><?= $canViewOrderComplaints ? '<a href="/orders/' . (int) $order['id'] . '/complaints">Complaints (' . (int) $openComplaintCount . ' open)</a>' : 'Complaints (' . (int) $openComplaintCount . ' open)' ?></p>
  </details>

  <details class="step-card" id="disputes"<?= $stepCardOpen('18') ?>>
    <summary><?= $stepStatusIcon($stepStates['18']) ?><span class="step-group-num">STEP 18</span><h2>Disputes</h2></summary>
    <p class="muted">A buyer wanting to cancel this order and not proceed with us — separate from a Complaint above (no cancel intent) and from an Amendment, which is a planned, mutually-agreed change to order terms.</p>
    <?php if ($canManageDisputes): ?>
    <form method="post" action="/orders/<?= (int) $order['id'] ?>/dispute-visibility" style="margin-bottom:10px">
      <?= Csrf::field() ?>
      <label style="display:inline-flex;align-items:center;gap:0.5rem;font-weight:normal">
        <input type="checkbox" name="dispute_button_visible_to_client" value="1" onchange="this.form.submit()" <?= (int) $order['dispute_button_visible_to_client'] === 1 ? 'checked' : '' ?>>
        Show "Ask to cancel this order" (dispute) button to the client in their portal for this order
      </label>
    </form>
    <?php endif; ?>
    <p><?= $canViewOrderDisputes ? '<a href="/orders/' . (int) $order['id'] . '/disputes">Disputes (' . (int) $openDisputeCount . ' open)</a>' : 'Disputes (' . (int) $openDisputeCount . ' open)' ?>
       <?php if ($canViewAuditLog): ?>
       &nbsp;·&nbsp;
       <a href="/orders/<?= (int) $order['id'] ?>/audit-log">Audit Log</a>
       <?php endif; ?>
       <?php if ($canManageOrders): ?>
       &nbsp;·&nbsp;
       <a href="/orders/<?= (int) $order['id'] ?>/dossier" class="js-slow-download" data-loading-text="Building ZIP…">Download Full Dossier (ZIP)</a>
       <?php endif; ?>
    </p>
  </details>

  </details>

  </div></div><!-- /tab panel -->

  <?php if ($canEditLockedData): ?>
  <div id="order-tab-admin" data-page-tab-panel role="tabpanel"><div class="step-sequence">
  <?php endif; ?>
  <?php if ($canEditLockedData): ?>
  <details class="step-card step-card-reference">
    <summary><h2>Admin Override</h2></summary>
    <form method="post" action="/orders/<?= (int) $order['id'] ?>/override-status-lock" onsubmit="return confirmFieldOverride(this, 'this order\'s status/lock');">
      <?= Csrf::field() ?>
      <label>Status
        <select name="status">
          <option value="active" <?= $order['status'] === 'active' ? 'selected' : '' ?>>Active</option>
          <option value="shipped_docs_sent" <?= $order['status'] === 'shipped_docs_sent' ? 'selected' : '' ?>>Shipped &mdash; Docs Sent</option>
          <option value="complete" <?= $order['status'] === 'complete' ? 'selected' : '' ?>>Complete</option>
          <option value="disputed" <?= $order['status'] === 'disputed' ? 'selected' : '' ?>>Disputed</option>
          <option value="lost" <?= $order['status'] === 'lost' ? 'selected' : '' ?>>Lost</option>
          <option value="cancelled" <?= $order['status'] === 'cancelled' ? 'selected' : '' ?>>Cancelled</option>
        </select>
      </label>
      <label><input type="checkbox" name="is_locked" value="1" style="display:inline-block;width:auto;" <?= $order['is_locked'] ? 'checked' : '' ?>> Locked (normally set automatically once status = complete)</label>
      <label>Reason for this change * <textarea class="override-reason" name="reason" rows="2" required placeholder="At least 10 characters — say why"></textarea></label>
      <button type="submit" class="btn-sm btn-danger">Override Status/Lock</button>
    </form>
  </details>
  <script>
  function confirmFieldOverride(form, label) {
    var reasonEl = form.querySelector('.override-reason');
    if (!reasonEl || reasonEl.value.trim() === '') {
      alert('A reason is required before saving.');
      return false;
    }
    return confirm('Override ' + label + '? This is logged and cannot be undone through this screen.');
  }
  </script>
  <?php endif; ?>

  <?php if ($canEditLockedData): ?>
  <details class="step-card step-card-reference" style="border-color:#D9822B;">
    <summary><h2>Force-Generate a Document (privileged override)</h2></summary>
    <p class="muted small">Bypasses the normal stage sequence and, if this order is locked/complete, the lock itself. Use only to correct a genuine mistake — every use is logged with your reason against this order's audit trail.</p>
    <?php if ($canGenerateDocuments): // QA Round 5, R5-20 ?>
    <form method="post" action="/orders/<?= (int) $order['id'] ?>/documents/generate" onsubmit="return confirmDocumentRegeneration(this) && confirmFieldOverride(this, 'generating this document out of sequence');">
      <?= Csrf::field() ?>
      <input type="hidden" name="override_gate" value="1">
      <label>Document Type
        <select name="document_type" required>
          <option value="">Choose…</option>
          <?php foreach (['QT' => 'Quotation', 'BUYERPO' => 'Buyer PO', 'PI' => 'Proforma Invoice', 'OC' => 'Order Confirmation', 'SUPPO' => 'Supplier PO', 'FDN' => 'Debit Note', 'PL' => 'Packing List', 'BLI' => 'BL Instruction Sheet', 'CI' => 'Commercial Invoice', 'COOPREP' => 'COO Prep Sheet (internal)'] as $code => $label): ?>
            <option value="<?= $code ?>"><?= htmlspecialchars($label) ?> (<?= $code ?>)</option>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="checkbox-row" style="display:inline-block; margin:0 6pt 0 0; font-weight:normal;"><input type="checkbox" name="generate_docx" value="1"> Also generate DOCX</label>
      <label>Reason for this override * <small class="muted">(minimum 10 characters — recorded in the audit log)</small>
        <textarea class="override-reason" name="override_reason" rows="2" required minlength="10" placeholder="At least 10 characters — say why"></textarea>
      </label>
      <button type="submit" class="btn-sm btn-danger" data-loading-text="Generating…">Force-Generate</button>
    </form>
    <?php endif; ?>
  </details>
  <?php endif; ?>
  <?php if ($canEditLockedData): ?>
  </div></div><!-- /tab panel -->
  <?php endif; ?>
  </div><!-- /order-tabs -->

    </div>

    <aside class="order-detail-sidebar" id="order-detail-sidebar">
      <?php
      // Owner decision D-214, phase 4: one owner per department; a department's manager picks theirs.
      $__owners = \App\Repositories\DepartmentTaskRepository::ownersForOrder((int) $order['id']);
      $__canAssignOwner = PermissionService::can((int) $currentUser['id'], $currentUser['role_id'] !== null ? (int) $currentUser['role_id'] : null, 'assign_department_owner');
      $__ownScope = \App\Repositories\DepartmentTaskRepository::scopeFor(\App\Services\ActiveDepartmentService::current((int) $currentUser['id']));
      ?>
      <?php if ($__owners !== []): ?>
      <?php // D-473: the owners show in the header line; this panel (to set them) starts closed. ?>
      <details class="sidebar-panel" id="department-owners">
        <summary><h3 style="display:inline">Department owners</h3> <span class="muted small">— set or change</span></summary>
        <div class="kv-grid">
          <?php foreach ($__owners as $__o): $__mayAssign = $__canAssignOwner && ($__ownScope === null || in_array((string) $__o['code'], $__ownScope, true)); ?>
          <div><span class="k"><?= htmlspecialchars((string) $__o['name']) ?></span><span class="v"><?= $__o['owner_name'] !== null ? htmlspecialchars((string) $__o['owner_name']) : '<span class="muted">no owner yet</span>' ?>
            <?php if ($__mayAssign): $__cands = \App\Repositories\DepartmentTaskRepository::candidates((int) $__o['department_id']); ?>
              <?php if ($__cands !== []): ?>
              <form method="post" action="/orders/<?= (int) $order['id'] ?>/department-owners" class="dept-end">
                <?= Csrf::field() ?>
                <input type="hidden" name="department_id" value="<?= (int) $__o['department_id'] ?>">
                <select name="user_id" required aria-label="Owner for <?= htmlspecialchars((string) $__o['name']) ?>">
                  <option value="">Choose…</option>
                  <?php foreach ($__cands as $__c): ?><option value="<?= (int) $__c['id'] ?>" <?= (int) $__c['id'] === (int) ($__o['user_id'] ?? 0) ? 'selected' : '' ?>><?= htmlspecialchars(\App\Services\OrderTabsView::personLabel((string) $__c['name'], $__c['designation_title'] ?? null)) ?></option><?php endforeach; ?>
                </select>
                <button type="submit" class="btn-sm">Set</button>
              </form>
              <?php endif; ?>
            <?php endif; ?>
          </span></div>
          <?php endforeach; ?>
        </div>
      </details>
      <?php endif; ?>
      <div class="sidebar-panel sidebar-glance">
        <h3>At a Glance</h3>
        <?php // D-473 (owner 4 Dec 2026, mockup staff-1): five key facts first (red when something is blocked), then every detail below (open by default — D-031 keeps the full-width strip).
          $__blocking = !empty($sees['selling']) ? count($linePricing['blocking'] ?? []) : 0;
          $__docsWaiting = count($docPendingActions ?? []); ?>
        <div class="glance-facts" data-glance-facts>
          <?php if ($sees['selling']): ?>
          <div class="glance-fact"><span class="k">FOB value</span><span class="v"><?= htmlspecialchars((string) $order['currency_code']) ?> <?= number_format((float) $fobTotal, 2) ?></span><span class="s"><?= count($products) ?> product line<?= count($products) === 1 ? '' : 's' ?></span></div>
          <div class="glance-fact<?= $__blocking > 0 ? ' alert' : '' ?>"><span class="k">Price check</span><span class="v"><?= $__blocking > 0 ? $__blocking . ' line' . ($__blocking === 1 ? '' : 's') . ' below lowest' : ($products === [] ? 'No lines yet' : 'All lines OK') ?></span><span class="s"><?= $__blocking > 0 ? 'needs MD approval or a higher price' : 'at or above the lowest price' ?></span></div>
          <?php else: ?>
          <div class="glance-fact"><span class="k">Products</span><span class="v"><?= count($products) ?> line<?= count($products) === 1 ? '' : 's' ?></span><span class="s">on this order</span></div>
          <?php endif; ?>
          <div class="glance-fact"><span class="k">Payments</span><span class="v"><?= $paymentLegsResolved ?> of <?= $paymentLegsApplicable ?> cleared</span><span class="s"><?= $paymentLegsApplicable === 0 ? 'nothing recorded yet' : '<a href="#payment-overview">see Payment Overview</a>' ?></span></div>
          <?php if ($canCloseOrders): ?>
          <div class="glance-fact"><span class="k">Compliance</span><span class="v"><?= $complianceSummary['total'] === 0 ? 'No tasks set up' : $complianceSummary['approved'] . ' of ' . $complianceSummary['total'] . ' resolved' ?></span><span class="s"><a href="#compliance-checklist">see checklist</a></span></div>
          <?php endif; ?>
          <div class="glance-fact<?= $__docsWaiting > 0 ? ' warn' : '' ?>"><span class="k">Documents</span><span class="v"><?= count($visibleDocuments ?? $documents) ?> generated</span><span class="s"><?= $__docsWaiting ?> waiting for action</span></div>
        </div>
        <details class="glance-more" open>
        <summary>All order details</summary>
        <div class="kv-grid">
          <div><span class="k">Current Stage</span><span class="v"><?= $currentStage ? 'Stage ' . (int) $currentStage['stage_number'] . ' — ' . htmlspecialchars($currentStage['stage_name']) : ($orderClosed ? 'Complete — all 9 stages resolved' : '—') ?></span></div>
          <?php // D-473: Products, Payments, Compliance and Documents are the key facts above — not repeated here. ?>
          <?php if (!empty($zohoWaiting['enabled'])): $__zwLink = !empty($canCheckZoho); // D-233 ?>
          <div><span class="k">Zoho Books</span><span class="v"><?php require dirname(__DIR__) . '/partials/zoho_waiting.php'; ?></span></div>
          <?php endif; ?>
          <?php if ($sees['client']): // D-214: Procurement sees the order number only (QA R7-N02) ?>
          <div><span class="k">Client</span><span class="v"><?php if ($canOpenClient): ?><a href="/clients/<?= (int) $order['client_id'] ?>"><?= htmlspecialchars($order['company_legal_name']) ?></a><?php else: ?><?= htmlspecialchars($order['company_legal_name']) ?><?php endif; ?></span></div>
          <?php endif; ?>
          <?php if ($sees['client']) { $__clientId = (int) $order['client_id']; require dirname(__DIR__) . '/partials/associate_line.php'; } ?>
          <div><span class="k">Buyer Inquiry Ref</span><span class="v"><?= htmlspecialchars($order['buyer_inquiry_ref']) ?></span></div>
          <div><span class="k">Incoterm &amp; Port of Loading</span><span class="v"><?= htmlspecialchars($order['incoterm_code']) ?> <?= htmlspecialchars($order['port_of_loading_name'] ?? '—') ?></span></div>
          <div><span class="k">Quotation Date</span><span class="v"><?= htmlspecialchars(!empty($order['quotation_date']) ? \App\Helpers\Dates::short((string) $order['quotation_date']) : '—') ?></span></div>
          <?php if ($sees['selling']): ?><div><span class="k">FOB Value</span><span class="v"><?= htmlspecialchars($order['currency_code']) ?> <?= number_format((float) $fobTotal, 2) ?></span></div><?php endif; ?>
          <div><span class="k">Port of Discharge</span><span class="v"><?= htmlspecialchars($order['port_of_discharge_name'] ?? $order['port_of_discharge_text'] ?? 'To Be Confirmed') ?></span></div>
          <div><span class="k">Container Type</span><span class="v"><?= htmlspecialchars($order['container_type'] ?? '—') ?></span></div>
          <div><span class="k">Certificate of Origin Type</span><span class="v"><?= htmlspecialchars($order['coo_type'] ?? 'To Be Confirmed') ?></span></div>
          <div><span class="k">Production Lead Time (<?= htmlspecialchars($leadTimeDisplayUnit) ?>)</span><span class="v"><?= htmlspecialchars(LeadTimeDisplay::formatRange($order['lead_time_min_days'] !== null ? (int) $order['lead_time_min_days'] : null, $order['lead_time_max_days'] !== null ? (int) $order['lead_time_max_days'] : null, $leadTimeDisplayUnit)) ?></span></div>
          <div><span class="k">Sailing Lead Time (<?= htmlspecialchars($leadTimeDisplayUnit) ?>)</span><span class="v"><?= htmlspecialchars(LeadTimeDisplay::formatRange($order['sailing_lead_time_min_days'] !== null ? (int) $order['sailing_lead_time_min_days'] : null, $order['sailing_lead_time_max_days'] !== null ? (int) $order['sailing_lead_time_max_days'] : null, $leadTimeDisplayUnit)) ?></span></div>
          <div><span class="k">Payment Preset</span><span class="v"><?= htmlspecialchars($order['preset_name']) ?></span></div>
          <div><span class="k">Buyer's PO Ref</span><span class="v">
            <?php if (!empty($order['buyers_po_ref']) && $order['buyers_po_ref'] !== 'NIL'): ?>
              <?= htmlspecialchars($order['buyers_po_ref']) ?>
            <?php elseif (!empty($buyerPoDocuments)): ?>
              <span class="muted">Not yet recorded &mdash; <?= count($buyerPoDocuments) ?> file<?= count($buyerPoDocuments) === 1 ? '' : 's' ?> attached (see Step 4b below)</span>
            <?php else: ?>
              NIL
            <?php endif; ?>
          </span></div>
          <div><span class="k">Special Requirements/Instructions</span><span class="v"><?= htmlspecialchars($order['special_requirements'] ?? '—') ?></span></div>
        </div>
        </details>
      </div>

      <?php if ($canViewCafin): ?>
      <?php // Owner request (2026-10-27): CAFIN can be generated whenever it is wanted — at any stage, no "enable" step. Shown to view_cafin holders (owner decision 2026-10-28). ?>
      <div class="sidebar-panel sidebar-cafin" id="order-cafin">
        <h3>Internal Financial Annexure (CAFIN) <span class="badge badge-internal">INTERNAL ONLY — never shown to the client</span></h3>
        <div class="sidebar-cafin-row">
          <?php if ($canManageCaInternalDoc): ?>
            <form method="post" action="/orders/<?= (int) $order['id'] ?>/ca-internal-doc/generate" style="display:inline;">
              <?= Csrf::field() ?>
              <button type="submit" class="btn-sm" data-loading-text="Generating…">Generate CAFIN now (PDF)</button>
            </form>
          <?php endif; ?>
          <?php if ($caInternalDoc): ?>
            <span class="small">Latest: <a href="/documents/<?= (int) $caInternalDoc['id'] ?>/download?format=pdf"><?= htmlspecialchars($caInternalDoc['document_reference']) ?></a> (generated <?= htmlspecialchars((string) $caInternalDoc['generated_at']) ?>)</span>
          <?php else: ?>
            <span class="muted small">None generated yet.</span>
          <?php endif; ?>
          <span class="muted small"><?= $canManageCaInternalDoc ? 'Available at any stage — it shows whatever is recorded so far.' : 'Only Admin/MD/ED (or someone specifically granted the permission) can generate it.' ?> Never sent, attached or shown to the client.</span>
        </div>
      </div>
      <?php endif; ?>

      <div class="sidebar-panel">
        <details class="sidebar-docs-toggle">
          <?php $uploadedFiles = $uploadedFiles ?? []; ?>
          <summary>All Documents (<?= count($visibleDocuments) + count($uploadedFiles) ?>) &mdash; quick links</summary>
          <p class="small sidebar-doc-group"><strong>Generated (<?= count($visibleDocuments) ?>)</strong></p>
        <?php if (empty($visibleDocuments)): ?>
          <p class="muted small">No documents generated yet.</p>
        <?php else: ?>
          <ul class="sidebar-doc-list">
            <?php foreach ($visibleDocuments as $d): ?>
              <li>
                <?php if ($d['pdf_file_id'] && $canDownloadPdf): ?><a href="/documents/<?= (int) $d['id'] ?>/download?format=pdf"><?= htmlspecialchars($d['document_type_code']) ?> <?= htmlspecialchars($d['document_reference'] ?? '—') ?></a><?php else: ?><?= htmlspecialchars($d['document_type_code']) ?> <?= htmlspecialchars($d['document_reference'] ?? '—') ?><?php endif; ?>
                <span class="muted small">Rev.<?= (int) $d['revision_number'] ?> &middot; <?= htmlspecialchars(\App\Services\OrderTabsView::statusWord((string) $d['status'])) ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
        <p class="small sidebar-doc-group"><strong>Uploaded / received (<?= count($uploadedFiles) ?>)</strong></p>
        <?php if (empty($uploadedFiles)): ?>
          <p class="muted small">No files uploaded yet.</p>
        <?php else: ?>
          <ul class="sidebar-doc-list sidebar-uploaded-list">
            <?php foreach ($uploadedFiles as $f): ?>
              <?php $fileFrom = trim((string) ($f['received_from'] ?? '')) !== '' ? (string) $f['received_from'] : (string) ($f['uploader_name'] ?? ''); ?>
              <li>
                <a href="/file-store/<?= (int) $f['id'] ?>/download"><?= htmlspecialchars((string) (($f['document_type_label'] ?? '') !== '' ? $f['document_type_label'] : $f['original_filename'])) ?></a>
                <span class="muted small"><?= $fileFrom !== '' ? 'from ' . htmlspecialchars($fileFrom) . ' &middot; ' : '' ?><?= htmlspecialchars(substr((string) $f['uploaded_at'], 0, 10)) ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
        <p class="muted small"><a href="#document-review-approval">Full list with review/approval status &rarr;</a></p>
        </details>
      </div>
    </aside>
  </div>
  <script>
  // External QA report M-08: "Regenerating an earlier-stage document after
  // later stages passed: mandatory confirmation ... App only warns." Named,
  // specific confirm() before the POST goes out — not a server-side hard
  // block (same convention this page's own confirmFieldOverride() already
  // uses elsewhere), reading the submitting form's own document_type field
  // (a fixed hidden input on every button except the privileged
  // Force-Generate form, where it's a <select> the staff member just
  // chose — either way, this reads whatever value is about to be posted).
  var regenerationRisk = <?= json_encode($regenerationRisk) ?>;
  function confirmDocumentRegeneration(form) {
    var typeEl = form.querySelector('[name="document_type"]');
    var downstream = typeEl ? regenerationRisk[typeEl.value] : null;
    if (downstream && downstream.length) {
      return confirm(
        'Regenerating ' + typeEl.value + ' may leave ' + downstream.join(', ') +
        ' out of step with the new data — those documents were generated before this change. Continue?'
      );
    }
    return true;
  }
  </script>
  <script>
  // Order detail page rebuild: step-cards are native <details>/<summary> —
  // open/closed state, keyboard toggling, and the no-JS fallback (every
  // card simply stacked, all collapsed) all come from the browser for
  // free. This script only handles the parts <details> doesn't: opening
  // AND scrolling to a card when something links to it (an in-page
  // "see X" reference, the top stepper dots, or a direct #hash URL), and
  // mapping the stage-stepper's numeric stage to the right card id since
  // one DB stage can span two cards (Stage 2/3 -> Buyer PO + PI-Stage
  // Intake) — Stage 6 (Freight, user Step 9) and Stage 7 (Packing & BL,
  // user Step 10) are now separate numbered steps, each with its own card.
  (function () {
    var panelsContainer = document.getElementById('order-panels');
    if (!panelsContainer) { return; }

    // App audit (5 Dec 2026, mockup a03): the order's tab bar (Steps · Products · Payments · Documents · Communication ·
    // Admin). A card inside a tab that is not open is reached by opening its tab first — for every in-page link, the
    // stage dots, the Next step bar and a #anchor after a save. Done here as well as by the sitewide tab script, which
    // only starts once the page has loaded (and only handles links inside the tab area).
    var orderTabs = document.querySelector('[data-order-tabs]');
    var stepsPanel = document.getElementById('order-tab-steps');
    function showTab(panel) {
      if (!orderTabs || !panel) { return; }
      Array.prototype.forEach.call(orderTabs.querySelectorAll('[data-page-tab-panel]'), function (p) { p.hidden = p !== panel; });
      Array.prototype.forEach.call(orderTabs.querySelectorAll('.tabs-nav [data-tab-target]'), function (b) {
        b.setAttribute('aria-selected', String(b.getAttribute('data-tab-target') === panel.id));
      });
    }
    function showTabOf(el) {
      if (!orderTabs || !el || !orderTabs.contains(el)) { return; }
      var panel = el.hasAttribute('data-page-tab-panel') ? el : el.closest('[data-page-tab-panel]');
      if (panel && panel.hidden) { showTab(panel); }
    }

    function openAndScrollTo(id) {
      var el = document.getElementById(id);
      if (!el) { return false; }
      showTabOf(el);
      var details = el.tagName === 'DETAILS' ? el : el.closest('details');
      if (details) {
        // A card nested inside a .step-group (Step 7's compliance card, Step 10's 10a, etc.) is
        // invisible while that group itself is still closed — a closed
        // ancestor <details> hides every descendant regardless of its
        // own `open` state. Climb every ancestor <details>, not just
        // the nearest one, so a direct link into a nested card (the
        // "At a Glance" sidebar's "see checklist", the ECGC cross-
        // reference, etc.) actually reveals it rather than only
        // scrolling to a still-hidden element.
        for (var node = details; node; node = node.parentElement ? node.parentElement.closest('details') : null) {
          node.open = true;
        }
        // Opening a .step-group only reveals the group shell — every
        // one of its own step-cards needs opening too, not just
        // whichever one the server happened to mark current. Several
        // (Step 5a, 6c) are deliberately reachable before their stage
        // is actually current at all (optional, never-blocking
        // channels available from the very first render), so a direct
        // click always has to reach them regardless of server state.
        var children = details.querySelectorAll(':scope > details:not(.how-it-works)');
        Array.prototype.forEach.call(children, function (child) { if (!child.hasAttribute("data-locked")) { child.open = true; } });
      }
      el.scrollIntoView({ block: 'start' });
      return true;
    }

    // Any in-page link to a card's #id (the sidebar's "At a Glance" cross
    // references, "see Payment Overview", "see checklist", etc.) opens
    // the target card before the browser's default jump, since a closed
    // <details> has nothing visible to scroll to otherwise.
    document.addEventListener('click', function (e) {
      var link = e.target.closest ? e.target.closest('a[href^="#"]') : null;
      if (!link) { return; }
      var targetId = link.getAttribute('href').slice(1);
      if (!targetId || !openAndScrollTo(targetId)) { return; }
      e.preventDefault();
      if (window.history && window.history.pushState) {
        window.history.pushState(null, '', '#' + targetId);
      }
    });

    // The top-of-page stage stepper dots jump to the stage's own parent
    // group box (stages 2-9 each have exactly one — see the
    // .step-group <details> above) rather than diving into one of its
    // sub-items, so a click always lands on the same collapsible unit
    // staff would reach by scrolling and opening it themselves. Stage 1
    // has no group (standalone Quotation cards), so it targets the
    // first of those instead.
    var stageToGroupId = {
      1: 'step-1-quotation-prepare',
      2: 'step-group-stage-2',
      3: 'step-group-stage-3',
      4: 'step-group-stage-4',
      5: 'step-group-stage-5',
      6: 'step-group-stage-6',
      7: 'step-group-stage-7',
      8: 'step-group-stage-8',
      9: 'step-group-stage-9',
    };
    var stepperSteps = document.querySelectorAll('.process-stepper .process-step');
    function jumpToStage(stageNumber) {
      var id = stageToGroupId[String(stageNumber)];
      if (id) { openAndScrollTo(id); }
    }
    Array.prototype.forEach.call(stepperSteps, function (step) {
      var stageNumber = step.dataset.stage;
      if (!stageNumber) { return; }
      step.addEventListener('click', function () { jumpToStage(stageNumber); });
      step.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); jumpToStage(stageNumber); }
      });
    });

    // On load: a direct #hash URL wins (open + scroll to it); otherwise
    // scroll to whichever card the server already marked `open` (the
    // order's real current step) so staff land on it without hunting —
    // the innermost one, i.e. the current sub-step card inside its step
    // group rather than the top of the group.
    var initialId = (window.location.hash || '').replace('#', '');
    showTab(stepsPanel); // the Steps tab opens first, unless the address points into another tab (below)
    if (initialId && document.getElementById(initialId)) {
      openAndScrollTo(initialId);
    } else {
      // Inside the five sections first — a pinned reference card (Document
      // Review opens itself when something needs action) must not steal
      // the landing spot from the order's actual current step.
      var landingArea = stepsPanel || panelsContainer;
      var openCards = landingArea.querySelectorAll('.phase-group details[open]');
      if (!openCards.length) { openCards = landingArea.querySelectorAll('details[open]'); }
      var current = null;
      for (var i = 0; i < openCards.length; i++) {
        if (!openCards[i].querySelector('details[open]')) { current = openCards[i]; break; }
      }
      if (current) {
        // Show the step's own header and its already-ticked sub-steps
        // above the current one whenever that still fits on screen;
        // otherwise go straight to the current sub-step card.
        var group = current.parentElement ? current.parentElement.closest('details.step-group') : null;
        var fitsFromGroupTop = group && (current.getBoundingClientRect().bottom - group.getBoundingClientRect().top) < window.innerHeight - 56;
        (fitsFromGroupTop ? group : current).scrollIntoView({ block: 'start' });
      }
    }
  })();

  // Payment Overview's Snapshot/Ledger/Full Status: real single-pane
  // tabs, zero-JS-safe. No panel is ever marked `hidden` in the static
  // markup, so with JS disabled every panel shows stacked (degraded but
  // fully usable); here JS switches to true tab behavior, hiding every
  // panel but the one clicked, with the first active by default.
  (function () {
    var tabGroups = document.querySelectorAll('[data-tabs]');
    Array.prototype.forEach.call(tabGroups, function (group) {
      var buttons = group.querySelectorAll('[data-subtab-target]');
      var panels = group.querySelectorAll('[data-tab-panel]');
      function activate(targetId) {
        Array.prototype.forEach.call(panels, function (panel) {
          panel.hidden = panel.id !== targetId;
        });
        Array.prototype.forEach.call(buttons, function (btn) {
          btn.setAttribute('aria-selected', String(btn.dataset.subtabTarget === targetId));
        });
      }
      Array.prototype.forEach.call(buttons, function (btn) {
        btn.addEventListener('click', function () { activate(btn.dataset.subtabTarget); });
      });
      if (buttons.length) { activate(buttons[0].dataset.subtabTarget); }
    });
  })();
  </script>
</div>
