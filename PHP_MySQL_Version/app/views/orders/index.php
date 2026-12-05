<?php
// App audit 5 Dec 2026 (mockup a03): Find box + status tabs (orders/_filters.php); one plain intro line; the
// Archived list is in the section menu bar, so no second button here.
$__q = (string) ($search ?? '');
$__pageUrl = static fn (int $p): string => '/orders?status=' . urlencode($statusFilter) . ($__q !== '' ? '&q=' . urlencode($__q) : '') . '&page=' . $p . (!empty($kanbanUser) ? '&view=list' : '');
?>
<div class="card page-wide">
  <div class="page-header-row">
    <div>
      <h1>Orders</h1>
      <p class="muted" style="margin:0;"><?= (int) $counts['all'] ?> orders<?= $__q !== '' ? ' match &ldquo;' . htmlspecialchars($__q) . '&rdquo;' : '' ?>. New orders start from a client's page.</p>
    </div>
    <div class="btn-row" style="margin-top:0;">
      <a class="btn" href="/clients">Go to Clients to start a new order</a>
      <?php if (!empty($kanbanUser)): ?><a class="btn-sm btn-secondary" href="/orders">Switch to board view</a><?php endif; ?>
    </div>
  </div>

  <?php $listOfBoard = !empty($kanbanUser); include __DIR__ . '/_filters.php'; ?>

  <?php if (empty($orders)): ?>
    <p class="muted empty-line"><?= $__q !== '' ? 'No order matches this search — check the spelling or clear the search.' : 'No orders in this tab yet. Open a client from Clients and choose "+ New order" to start one.' ?></p>
  <?php else: ?>
  <div class="card-grid">
    <?php foreach ($orders as $o): $cardHref = '/orders/' . (int) $o['id']; $kanbanCard = false; include __DIR__ . '/_card.php'; endforeach; ?>
  </div>
  <?php if ($totalPages > 1): $__from = ($page - 1) * $perPage + 1; $__to = min($totalFiltered, $page * $perPage); ?>
  <div class="btn-row list-pager" style="justify-content:center; margin-top:16px;">
    <?php if ($page > 1): ?><a class="btn-sm btn-secondary" href="<?= htmlspecialchars($__pageUrl($page - 1)) ?>">&lsaquo; Previous</a><?php endif; ?>
    <span class="muted small"><?= $__from ?>&ndash;<?= $__to ?> of <?= (int) $totalFiltered ?></span>
    <?php if ($page < $totalPages): ?><a class="btn-sm btn-secondary" href="<?= htmlspecialchars($__pageUrl($page + 1)) ?>">Next &rsaquo;</a><?php endif; ?>
  </div>
  <?php endif; ?>
  <?php endif; ?>
</div>
