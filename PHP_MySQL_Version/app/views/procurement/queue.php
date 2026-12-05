<div class="card page-wide">
  <h1>Procurement</h1>
  <p class="muted">Purchase requirements raised by Sales, earliest need first. Open one to record quotes, award, approve and record receipt.</p>
  <?php if (!empty($kanbanUser)): ?><div class="btn-row"><a class="btn-sm btn-secondary" href="/procurement">Switch to board view</a></div><?php endif; ?>
  <?php $listOfBoard = !empty($kanbanUser); include __DIR__ . '/_filters.php'; ?>
  <div class="table-scroll">
  <table class="list">
    <tr><th>PR</th><th>Order</th><th>What</th><th>Quantity</th><th>Needed by</th><th>Quotes</th><th>Status</th><th></th></tr>
    <?php foreach ($rows as $r): $late = !in_array($r['status'], ['received', 'cancelled'], true) && $r['needed_by'] < date('Y-m-d'); ?>
    <tr>
      <td>PR-<?= (int) $r['id'] ?></td>
      <td><?= htmlspecialchars((string) $r['order_reference']) ?></td>
      <td><?= htmlspecialchars((string) $r['description']) ?></td>
      <td><?= htmlspecialchars(rtrim(rtrim((string) $r['quantity'], '0'), '.')) ?> <?= htmlspecialchars((string) ($r['unit'] ?? '')) ?></td>
      <td><?= htmlspecialchars(\App\Helpers\Dates::short((string) $r['needed_by'])) ?><?= $late ? ' <span class="badge badge-danger">Late</span>' : '' ?></td>
      <td><?= (int) $r['quote_count'] ?></td>
      <td><span class="badge badge-muted"><?= htmlspecialchars($statuses[$r['status']] ?? $r['status']) ?></span></td>
      <td><a class="btn-sm" href="/procurement/<?= (int) $r['id'] ?>">Open</a></td>
    </tr>
    <?php endforeach; ?>
    <?php if ($rows === []): ?><tr><td colspan="8" class="muted"><?= $status === '' ? 'No open purchase requirements. They appear here when Sales raises one from an order page (Purchase requirements — for Procurement).' : 'No purchase requirements with this status — choose "All open" to see the rest.' ?></td></tr><?php endif; ?>
  </table>
  </div>
</div>
