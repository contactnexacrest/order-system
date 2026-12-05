<?php
/**
 * The Find box and the status tabs, shared by the Standard list and the Kanban board (owner hard rule 2026-11-01).
 * App audit 5 Dec 2026 (mockup a03): the status filters are the D-472 tab bar (links, as the filter is server-side)
 * with the count of each; the Find box searches the order ref, the client and the buyer's ref.
 * Expects $counts, $statusFilter, $search and $listOfBoard.
 */
$statusLabels = ['all' => 'All', 'active' => 'Active', 'overdue' => 'Overdue', 'prospects' => 'Prospects', 'shipped_docs_sent' => 'Docs Sent', 'complete' => 'Complete', 'lost' => 'Lost', 'cancellation_requested' => 'Cancellation requested', 'cancelled' => 'Cancelled'];
$__search = (string) ($search ?? '');
?>
  <form method="get" action="/orders" class="catalog-search list-find" role="search" data-orders-find>
    <input type="hidden" name="status" value="<?= htmlspecialchars($statusFilter) ?>">
    <?php if (!empty($listOfBoard)): ?><input type="hidden" name="view" value="list"><?php endif; ?>
    <input type="search" name="q" value="<?= htmlspecialchars($__search) ?>" placeholder="Find an order — e.g. NC/26/0412 or a client name" aria-label="Find an order (order ref, client or buyer ref)" maxlength="100">
    <button type="submit" class="btn-sm">Find</button>
    <?php if ($__search !== ''): ?><a class="btn-sm btn-secondary" href="/orders?status=<?= htmlspecialchars(urlencode($statusFilter)) ?><?= !empty($listOfBoard) ? '&amp;view=list' : '' ?>">Clear</a><?php endif; ?>
  </form>
  <div class="tabs-nav" aria-label="Order status">
    <?php foreach ($statusLabels as $key => $label): ?>
      <a class="tab-btn" aria-selected="<?= $statusFilter === $key ? 'true' : 'false' ?>" href="/orders?status=<?= $key ?><?= $__search !== '' ? '&amp;q=' . htmlspecialchars(urlencode($__search)) : '' ?><?= !empty($listOfBoard) ? '&amp;view=list' : '' ?>"><?= $label ?> <span class="nav-badge"><?= (int) $counts[$key] ?></span></a>
    <?php endforeach; ?>
  </div>
