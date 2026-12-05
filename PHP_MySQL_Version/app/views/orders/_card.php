<?php
/**
 * One order card, shared by the Standard list (orders/index.php) and the
 * Kanban board (orders/index_kanban.php) — owner hard rule 2026-11-01:
 * both templates show exactly the same. Expects $o, $seesAllOrders, $sees
 * and $cardHref; included once per card (no declarations here).
 */
$stageTotal = 9;
$stageNumber = (int) ($o['current_stage_number'] ?? 0);
// D-257: a Domestic Trade order (or an Import & Distribution local sale) shows its own 8 stages and its ₹ amount.
$domStage = $o['dom_stage'] ?? null;
if ($domStage !== null) {
    $domStages = \App\Services\DomesticOrderService::STAGES;
    $stageTotal = count($domStages);
    $stageNumber = array_search($domStage, array_keys($domStages), true) + 1;
    $o['current_stage_name'] = $domStages[$domStage] ?? $domStage;
}
$isLost = $o['status'] === 'lost';
$isShippedDocsSent = $o['status'] === 'shipped_docs_sent';
$isComplete = $o['status'] === 'complete';
$isCancelled = $o['status'] === 'cancelled';
$filledSegments = ($isComplete || $isShippedDocsSent) ? $stageTotal : (($isLost || $isCancelled) ? min(1, max($stageNumber, 1)) : $stageNumber);
$amount = $domStage !== null
    ? 'INR ' . number_format((float) $o['dom_amount'], 2) . (!empty($o['dom_amount_with_gst']) ? '' : ' + GST')
    : trim(($o['currency_code'] ?? '') . ' ' . number_format((float) $o['total_fob_value'], 2));
?>
    <a class="entity-card<?= isset($kanbanCard) && $kanbanCard ? ' kanban-card' : '' ?><?= !empty($o['is_overdue']) ? ' entity-card-overdue' : '' ?>" href="<?= htmlspecialchars($cardHref) ?>">
      <div class="entity-card-header">
        <span class="entity-card-title"><?= htmlspecialchars($o['order_reference']) ?></span>
        <?php if ($domStage === null && !empty($o['incoterm_code'])): ?><span class="tag tag-gold"><?= htmlspecialchars($o['incoterm_code']) ?></span><?php endif; ?>
        <?php if (!empty($seesAllOrders) && !empty($o['assignee_names'])): // App audit 5 Dec 2026 (a03): at most 3 name chips, then "+N"
            $__names = array_values(array_filter(array_map('trim', explode(',', (string) $o['assignee_names'])), static fn ($n) => $n !== ''));
            foreach (array_slice($__names, 0, 3) as $__n): ?><span class="tag tag-navy" data-assignee-chip><?= htmlspecialchars($__n) ?></span><?php endforeach;
            if (count($__names) > 3): ?><span class="tag tag-navy" data-assignee-more title="<?= htmlspecialchars(implode(', ', array_slice($__names, 3))) ?>">+<?= count($__names) - 3 ?></span><?php endif; ?>
        <?php endif; ?>
        <?php $__prospect = \App\Controllers\OrderController::isProspectOrder($o); // D-394 (mockups 4/5) ?>
        <?php if ($__prospect): ?><span class="tag tag-gold" data-testid="prospect-badge">Prospect</span><?php endif; ?>
      </div>
      <?php if (!isset($sees['client']) || $sees['client']): // D-214: Procurement sees the order number only (QA R7-N02) ?><div class="entity-card-sub"><?= htmlspecialchars((string) ($o['company_legal_name'] ?? '')) ?></div>
        <?php // D-410 / M13 (owner 24 Nov 2026): the contact person and e-mail on two short lines, same visibility as the client name. ?>
        <?php if (trim((string) ($o['contact_person'] ?? '')) !== ''): ?><div class="entity-card-contact small muted" data-card-contact><?= htmlspecialchars((string) $o['contact_person']) ?></div><?php endif; ?>
        <?php if (trim((string) ($o['client_email'] ?? '')) !== ''): ?><div class="entity-card-contact small muted" data-card-email><?= htmlspecialchars((string) $o['client_email']) ?></div><?php endif; ?>
      <?php endif; ?>
      <?php if ($__prospect): ?><div class="small prospect-expiry<?= \App\Services\ProspectService::isUrgent($o['client_prospect_expires_on'] ?? null) ? ' prospect-expiry-urgent' : '' ?>"><?= htmlspecialchars(\App\Services\ProspectService::orderExpiryLine($o['client_prospect_expires_on'] ?? null)) ?></div><?php endif; ?>
      <div>
        <div class="mini-stage-track">
          <?php for ($i = 1; $i <= $stageTotal; $i++): ?>
            <div class="mini-stage-seg<?= $i <= $filledSegments ? ' filled' . (($isLost || $isCancelled) ? ' lost' : '') : '' ?>"></div>
          <?php endfor; ?>
        </div>
        <div class="mini-stage-label">
          <?php if ($isCancelled): ?>
            Cancelled
          <?php elseif ($isLost): ?>
            <?= htmlspecialchars($o['lost_reason'] ? mb_strimwidth($o['lost_reason'], 0, 46, '…') : 'Marked lost') ?>
          <?php elseif ($isComplete): ?>
            Stage <?= $stageTotal ?> of <?= $stageTotal ?> &middot; Closed
          <?php elseif ($isShippedDocsSent): ?>
            Stage 9 of 9 &middot; Docs Sent &mdash; Awaiting Benefits
          <?php else: ?>
            Stage <?= $stageNumber ?: 1 ?> of <?= $stageTotal ?> &middot; <?= htmlspecialchars($o['current_stage_name'] ?? 'Quotation') ?>
          <?php endif; ?>
        </div>
      </div>
      <?php if (!empty($o['cancellation_pending']) && !$isCancelled): // D-408 ?><div class="cancellation-pending-line"><span class="badge badge-cancel-pending" data-testid="cancellation-pending-badge">⏳ Cancellation requested — waiting for approval</span></div><?php endif; ?>
      <div class="entity-card-footer">
        <?php if (!empty($o['is_overdue'])): ?>
          <span class="badge badge-lost">Overdue</span>
        <?php elseif ($isCancelled): ?>
          <span class="badge badge-lost">Cancelled</span>
        <?php elseif ($isLost): ?>
          <span class="badge badge-lost">Lost</span>
        <?php elseif ($isComplete): ?>
          <span class="badge badge-complete">Complete</span>
        <?php elseif ($isShippedDocsSent): ?>
          <span class="badge badge-complete">Docs Sent</span>
        <?php else: ?>
          <span class="badge badge-active">Active</span>
        <?php endif; ?>
        <?php if ($sees['selling']): ?><span class="entity-card-amount"><?= htmlspecialchars($amount) ?></span><?php endif; ?>
      </div>
    </a>
