<?php
use App\Helpers\Csrf;
use App\Helpers\AuditWords;
// App audit 5 Dec 2026: one plain intro line, table.list in .table-scroll, dates "04 Dec 2026, 22:12", status in plain
// words, Restore a secondary button (not green); the menu bar already links back to the Orders list.
$__statusWords = ['active' => 'Active', 'shipped_docs_sent' => 'Docs sent', 'complete' => 'Complete', 'lost' => 'Lost', 'cancelled' => 'Cancelled'];
?>
<div class="card page-wide">
  <h1>Archived orders</h1>
  <p class="muted">Archiving only hides an order from the Orders list — nothing is deleted. Restore an order any time to bring it back.</p>

  <?php if (empty($orders)): ?>
    <p class="muted empty-line">No archived orders. An order archived from its page (More ▾ › Archive order) appears here.</p>
  <?php else: ?>
  <div class="table-scroll">
  <table class="list">
    <tr><th>Order ref</th><th>Client</th><th>Stage</th><th>Status</th><th>Archived</th><th></th></tr>
    <?php foreach ($orders as $o): ?>
    <tr>
      <td><a href="/orders/<?= (int) $o['id'] ?>"><?= htmlspecialchars($o['order_reference']) ?></a></td>
      <td><?= htmlspecialchars($o['company_legal_name']) ?></td>
      <td><?= htmlspecialchars($o['current_stage_name'] ?? 'Quotation') ?></td>
      <td><?= htmlspecialchars($__statusWords[$o['status']] ?? ucfirst(str_replace('_', ' ', (string) $o['status']))) ?></td>
      <td class="nowrap"><?= htmlspecialchars(AuditWords::when($o['archived_at'] ?? '')) ?><?php if (!empty($o['archived_by_name'])): ?><span class="cell-sub">by <?= htmlspecialchars($o['archived_by_name']) ?></span><?php endif; ?></td>
      <td class="row-actions">
        <form method="post" action="/orders/<?= (int) $o['id'] ?>/unarchive" style="display:inline" onsubmit="return confirm('Restore <?= htmlspecialchars(addslashes($o['order_reference'])) ?> to the main Orders list?');">
          <?= Csrf::field() ?>
          <button type="submit" class="btn-sm btn-secondary">Restore</button>
        </form>
      </td>
    </tr>
    <?php endforeach; ?>
  </table>
  </div>
  <?php endif; ?>
</div>
