<?php
use App\Helpers\AuditWords;
/**
 * Owner hard rule 2026-11-01: every field and action of the Standard list (client_intake_review/index.php) — the
 * card shares its details (_details.php) and its decision (_decision.php: Accept, Reject… with a reason, Resend link)
 * with the list. App audit 5 Dec 2026 (mockup a03): "Quotation requests", columns Waiting / Accepted / Rejected,
 * dates "04 Dec 2026, 22:12", the last 20 resolved with "Show all". A closure, not a top-level function — see
 * orders/index_kanban.php's own note on repeated includes.
 */
$renderKanbanCard = static function (array $s): string {
    $status = (string) ($s['status'] ?? 'pending');
    ob_start();
    ?>
    <div class="entity-card kanban-card" data-intake-request>
      <?php if ($status === 'pending'): ?>
        <?php require __DIR__ . '/_details.php'; ?>
        <div class="kanban-card-actions">
          <?php require __DIR__ . '/_decision.php'; ?>
        </div>
      <?php else: ?>
        <div class="entity-card-header">
          <span class="entity-card-title"><?= htmlspecialchars($s['company_legal_name']) ?></span>
          <span class="badge <?= $status === 'converted' ? 'badge-success' : 'badge-danger' ?>"><?= $status === 'converted' ? 'Accepted' : 'Rejected' ?></span>
        </div>
        <div class="entity-card-sub"><?= htmlspecialchars((string) $s['contact_person']) ?></div>
        <div class="muted small">Resolved by <?= htmlspecialchars($s['reviewed_by_name'] ?? '—') ?> · <?= htmlspecialchars(AuditWords::when((string) $s['reviewed_at'])) ?></div>
        <div class="entity-card-footer">
          <?php if ($status === 'converted' && !empty($s['client_unique_number'])): ?>
            <a href="/clients/<?= (int) $s['converted_client_id'] ?>">&rarr; <?= htmlspecialchars($s['client_unique_number']) ?></a>
          <?php elseif ($status === 'rejected'): ?>
            <span class="muted small"><?= htmlspecialchars($s['rejection_reason'] ?? '') ?></span>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </div>
    <?php
    return (string) ob_get_clean();
};
?>
<div class="card page-wide">
  <div class="page-header-row">
    <div>
      <h1>Quotation requests — Kanban Board</h1>
      <p class="muted" style="margin:0;">Requests buyers send from the public quotation form. Accepting one creates the client — you then create the order and the Quotation yourself.</p>
    </div>
    <div class="btn-row" style="margin-top:0;">
      <a class="btn-sm btn-secondary" href="/client-intake?view=list">Switch to list view</a>
    </div>
  </div>

  <div class="kanban-board">
    <div class="kanban-column">
      <div class="kanban-column-header">
        <span class="kanban-column-title">Waiting</span>
        <span class="kanban-column-count"><?= count($pending) ?></span>
      </div>
      <?php if (empty($pending)): ?>
        <p class="kanban-column-empty">No requests waiting. A request a buyer sends from the public quotation form appears here.</p>
      <?php else: ?>
        <?php foreach ($pending as $s): ?><?= $renderKanbanCard($s) ?><?php endforeach; ?>
      <?php endif; ?>
    </div>

    <div class="kanban-column">
      <div class="kanban-column-header">
        <span class="kanban-column-title">Accepted</span>
        <span class="kanban-column-count"><?= count($converted) ?></span>
      </div>
      <?php if (empty($converted)): ?>
        <p class="kanban-column-empty">No accepted requests yet.</p>
      <?php else: ?>
        <?php foreach ($converted as $s): ?><?= $renderKanbanCard($s) ?><?php endforeach; ?>
      <?php endif; ?>
    </div>

    <div class="kanban-column">
      <div class="kanban-column-header">
        <span class="kanban-column-title">Rejected</span>
        <span class="kanban-column-count"><?= count($rejected) ?></span>
      </div>
      <?php if (empty($rejected)): ?>
        <p class="kanban-column-empty">No rejected requests yet.</p>
      <?php else: ?>
        <?php foreach ($rejected as $s): ?><?= $renderKanbanCard($s) ?><?php endforeach; ?>
      <?php endif; ?>
    </div>
  </div>
  <?php if (empty($resolvedAll)): ?><p class="small"><a href="/client-intake?resolved=all">Show all resolved requests &rsaquo;</a></p><?php endif; ?>
</div>
