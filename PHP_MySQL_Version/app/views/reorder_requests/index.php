<?php use App\Helpers\Csrf; use App\Helpers\AuditWords; // App audit 5 Dec 2026: dates "04 Dec 2026, 22:12", sentence case, empty states. ?>
<div class="card page-wide">
  <h1>Reorder requests</h1>
  <?php if (!empty($kanbanUser)): ?><div class="btn-row"><a class="btn-sm btn-secondary" href="/reorder-requests">Switch to board view</a></div><?php endif; ?>
  <p class="muted">Repeat orders clients ask for from an earlier order. Open one to confirm each line's HS code and unit price — nothing becomes an order until you approve it.</p>

  <div class="section">
    <h2>Waiting (<?= count($pending) ?>)</h2>
    <div class="table-scroll">
    <table class="list">
      <tr><th>Client</th><th>From order</th><th>Notes</th><th>Submitted</th><th>Action</th></tr>
      <?php foreach ($pending as $r): ?>
      <tr>
        <td><?= htmlspecialchars($r['company_legal_name']) ?></td>
        <td><a href="/orders/<?= (int) $r['source_order_id'] ?>"><?= htmlspecialchars($r['source_order_reference']) ?></a></td>
        <td><?= htmlspecialchars($r['notes'] ?? '—') ?></td>
        <td class="nowrap"><?= htmlspecialchars(AuditWords::when((string) $r['submitted_at'])) ?></td>
        <td><a href="/reorder-requests/<?= (int) $r['id'] ?>" class="btn-sm">Review</a></td>
      </tr>
      <?php endforeach; ?>
      <?php if (empty($pending)): ?>
        <tr><td colspan="5" class="muted">No reorder requests waiting. When a client asks to repeat an order from the client portal, the request appears here.</td></tr>
      <?php endif; ?>
    </table>
    </div>
  </div>

  <div class="section">
    <h2>Recently resolved</h2>
    <div class="table-scroll">
    <table class="list">
      <tr><th>Client</th><th>From order</th><th>Status</th><th>Resolved by</th><th>When</th><th>Result</th></tr>
      <?php foreach ($resolved as $r): ?>
      <tr>
        <td><?= htmlspecialchars($r['company_legal_name']) ?></td>
        <td><a href="/orders/<?= (int) $r['source_order_id'] ?>"><?= htmlspecialchars($r['source_order_reference']) ?></a></td>
        <td><?= htmlspecialchars(ucfirst($r['status'])) ?></td>
        <td><?= htmlspecialchars($r['reviewed_by_name'] ?? '—') ?></td>
        <td class="nowrap"><?= htmlspecialchars(AuditWords::when((string) $r['reviewed_at'])) ?></td>
        <td>
          <?php if ($r['status'] === 'approved' && $r['new_order_reference']): ?>
            <a href="/orders/<?= (int) $r['new_order_id'] ?>"><?= htmlspecialchars($r['new_order_reference']) ?></a>
          <?php elseif ($r['status'] === 'rejected'): ?>
            <?= htmlspecialchars($r['rejection_reason'] ?? '') ?>
          <?php else: ?>
            —
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (empty($resolved)): ?>
        <tr><td colspan="6" class="muted">No resolved requests yet. A request you approve or reject moves here.</td></tr>
      <?php endif; ?>
    </table>
    </div>
  </div>
</div>
