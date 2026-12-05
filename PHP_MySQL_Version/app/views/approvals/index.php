<?php use App\Services\ApprovalsInbox; ?>
<div class="card page-wide">
  <h1>Approvals waiting for you (<?= (int) $counts['all'] ?>)</h1>
  <?php if (!empty($kanbanUser)): ?><div class="btn-row"><a class="btn-sm btn-secondary" href="/approvals?tab=<?= htmlspecialchars($tab) ?>&amp;view=board">Switch to board view</a></div><?php endif; ?>
  <?php /* D-512 (owner 5 Dec 2026, "go with your recommendation"): the section menu bar above already shows these tabs with their counts (D-310), so the page's own copy of the bar is gone. */ ?>
  <?php include __DIR__ . '/_footer.php'; ?>
  <div class="table-scroll">
  <table class="list approvals-table">
    <tr><th></th><th>Waiting since</th><th>What</th><th>Order / who</th><th>Details</th></tr>
    <?php foreach ($items as $__i): include __DIR__ . '/_cell.php'; ?>
    <tr id="approval-<?= htmlspecialchars(str_replace(':', '-', (string) $__i['key'])) ?>">
      <td><?= $__button ?></td>
      <td><?= htmlspecialchars(ApprovalsInbox::sinceLabel((string) $__i['since'], $today)) ?></td>
      <td><?= $__whatPart ?></td>
      <td><?= $__whoPart !== '' ? $__whoPart : '—' ?></td>
      <td><?= htmlspecialchars((string) $__i['details']) ?></td>
    </tr>
    <?php endforeach; ?>
    <?php if ($items === []): ?>
    <tr><td colspan="5" class="muted">Nothing is waiting for your approval<?= $tab !== 'all' ? ' here' : '' ?>. Items appear here when someone asks you to approve a price, a document, an e-mail or another request.</td></tr>
    <?php endif; ?>
  </table>
  </div>
</div>
