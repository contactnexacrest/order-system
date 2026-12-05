<?php
/** D-310: the tabs with counts — the same on the list and on the board (owner hard rule 2026-11-01). Expects $tabs, $counts, $tab, $listView.
 *  App audit 5 Dec 2026 (owner "approve all", mockup a02): the D-472 tab bar (links, same set of tabs) instead of chips. */
$__q = !empty($listView) ? '&amp;view=list' : '';
$__n = static fn (int $n): string => $n > 0 ? ' <span class="nav-badge">' . $n . '</span>' : '';
?>
<div class="tabs-nav approvals-tabs" role="navigation" aria-label="Approval types">
  <a class="tab-btn" aria-selected="<?= $tab === 'all' ? 'true' : 'false' ?>" href="/approvals?tab=all<?= $__q ?>">All<?= $__n((int) $counts['all']) ?></a>
  <?php foreach ($tabs as $__key => $__label): ?>
  <a class="tab-btn" aria-selected="<?= $tab === $__key ? 'true' : 'false' ?>" href="/approvals?tab=<?= htmlspecialchars($__key) ?><?= $__q ?>"><?= htmlspecialchars($__label) ?><?= $__n((int) $counts[$__key]) ?></a>
  <?php endforeach; ?>
</div>
