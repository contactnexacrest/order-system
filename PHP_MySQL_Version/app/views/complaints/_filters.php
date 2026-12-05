<?php /** The status tabs, shared by the Standard list and the Kanban board (owner hard rule 2026-11-01); App audit 5 Dec 2026: the D-472 tab bar (links, the filter is server-side). Expects $statusFilter, $listOfBoard. */ $__v = !empty($listOfBoard) ? 'view=list&amp;' : ''; ?>
  <div class="tabs-nav" aria-label="Complaint status">
    <a class="tab-btn" aria-selected="<?= $statusFilter === null ? 'true' : 'false' ?>" href="/complaints<?= !empty($listOfBoard) ? '?view=list' : '' ?>">All</a>
    <?php foreach (['open' => 'Open', 'acknowledged' => 'Acknowledged', 'resolved' => 'Resolved'] as $__s => $__l): ?>
      <a class="tab-btn" aria-selected="<?= $statusFilter === $__s ? 'true' : 'false' ?>" href="/complaints?<?= $__v ?>status=<?= $__s ?>"><?= $__l ?></a>
    <?php endforeach; ?>
  </div>
