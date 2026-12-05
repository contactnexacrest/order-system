<?php
// Owner hard rule 2026-11-01: the same filters and the same cards as the Standard list (orders/_filters.php, orders/_card.php).
// App audit 5 Dec 2026 (mockup a03): Find box + status tabs; the Archived list is in the section menu bar.
?>
<div class="card page-wide">
  <div class="page-header-row">
    <div>
      <h1>Orders — Kanban Board</h1>
      <p class="muted" style="margin:0;"><?= (int) $counts['all'] ?> orders<?= ($search ?? '') !== '' ? ' match &ldquo;' . htmlspecialchars((string) $search) . '&rdquo;' : '' ?> &middot; <?= (int) $totalActive ?> active. New orders start from a client's page.</p>
    </div>
    <div class="btn-row" style="margin-top:0;">
      <a class="btn" href="/clients">Go to Clients to start a new order</a>
      <a class="btn-sm btn-secondary" href="/orders?view=list&amp;status=<?= htmlspecialchars(urlencode($statusFilter)) ?><?= ($search ?? '') !== '' ? '&amp;q=' . htmlspecialchars(urlencode((string) $search)) : '' ?>">Switch to list view</a>
    </div>
  </div>

  <?php $listOfBoard = false; include __DIR__ . '/_filters.php'; ?>

  <div class="kanban-board">
    <?php foreach ($columns as $key => $col): ?>
      <div class="kanban-column" id="col-<?= htmlspecialchars((string) $key) ?>" data-column="<?= htmlspecialchars((string) $key) ?>">
        <div class="kanban-column-header">
          <span class="kanban-column-title"><?= isset($col['stage']) ? 'Stage ' . (int) $col['stage'] . ' &middot; ' : '' ?><?= htmlspecialchars($col['title']) ?></span>
          <span class="kanban-column-count"><?= (int) ($col['total'] ?? count($col['orders'])) ?></span>
        </div>
        <?php if (empty($col['orders'])): ?>
          <p class="kanban-column-empty">No orders here</p>
        <?php else: ?>
          <?php foreach ($col['orders'] as $o): $cardHref = '/orders/' . (int) $o['id'] . '?from=kanban'; $kanbanCard = true; include __DIR__ . '/_card.php'; endforeach; ?>
          <?php if (!empty($col['moreUrl'])): ?>
            <a class="btn-sm btn-secondary kanban-show-more" href="<?= htmlspecialchars($col['moreUrl']) ?>">Show more (<?= (int) $col['total'] - count($col['orders']) ?> more)</a>
          <?php endif; ?>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>
</div>
