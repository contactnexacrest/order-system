<?php /** The status tabs, shared by the Standard list and the Kanban board (owner hard rule 2026-11-01); App audit 5 Dec 2026: the D-472 tab bar (links, the filter is server-side). Expects $statusFilter, $statusOptions, $listOfBoard. */ $__v = !empty($listOfBoard) ? 'view=list&amp;' : ''; ?>
  <div class="tabs-nav" aria-label="Dispute status">
    <a class="tab-btn" aria-selected="<?= $statusFilter === null ? 'true' : 'false' ?>" href="/disputes<?= !empty($listOfBoard) ? '?view=list' : '' ?>">All</a>
    <?php foreach ($statusOptions as $opt): ?>
      <a class="tab-btn" aria-selected="<?= $statusFilter === $opt['option_value'] ? 'true' : 'false' ?>" href="/disputes?<?= $__v ?>status=<?= urlencode($opt['option_value']) ?>"><?= htmlspecialchars($opt['option_value']) ?></a>
    <?php endforeach; ?>
  </div>
