<?php
/** The Kanban UI template's My tasks board (D-214 phase 4): escalated, overdue, due today, coming up.
 *  App audit 5 Dec 2026: the same tabs with counts and Find row as the list (owner hard rule 2026-11-01). */
$renderKanbanCard = static function (array $t): string {
    ob_start();
    ?>
    <a class="entity-card kanban-card" href="<?= htmlspecialchars((string) $t['link']) ?>">
      <div class="entity-card-header">
        <span class="entity-card-title"><?= htmlspecialchars((string) $t['title']) ?></span>
      </div>
      <div class="entity-card-sub"><span class="dept-tag" style="--dept-color:<?= htmlspecialchars((string) $t['department_color']) ?>"><?= htmlspecialchars((string) $t['department_name']) ?></span> <?= htmlspecialchars((string) $t['order_reference']) ?></div>
      <?php if (!empty($t['subject'])): ?><div class="muted small"><?= htmlspecialchars((string) $t['subject']) ?></div><?php endif; ?>
      <div class="entity-card-footer">
        <span class="muted small">Due <?= htmlspecialchars(\App\Helpers\Dates::short((string) $t['due_on'])) ?><?= (int) $t['escalated'] === 1 ? ' <span class="badge badge-danger">Escalated</span>' : ((int) $t['overdue'] === 1 ? ' <span class="badge badge-danger">Overdue</span>' : '') ?></span>
        <span class="muted small"><?= $t['owner_name'] !== null ? htmlspecialchars((string) $t['owner_name']) : 'no owner yet' ?></span>
      </div>
      <span class="btn-sm">Open</span>
    </a>
    <?php
    return (string) ob_get_clean();
};
$__filtered = $find !== '' || $type !== '';
?>
<div class="card page-wide">
  <div class="page-header-row">
    <div>
      <h1>My tasks — Kanban Board</h1>
      <p class="muted" style="margin:0;">What <?= $acting ? htmlspecialchars($acting) : 'your department' ?> has to do next, earliest due first; a task goes away when you do it.</p>
    </div>
    <div class="btn-row" style="margin-top:0;">
      <a class="btn-sm btn-secondary" href="/my-tasks?view=list<?= $mine ? '&amp;show=mine' : '' ?>">Switch to list view</a>
    </div>
  </div>

  <?php if (!empty($ownOnly)): ?><p class="alert alert-info my-tasks-own-only"><?= htmlspecialchars('You are not a member of any department at the moment, so only tasks on orders you own are listed here. Admin can add you to a department to see its queue.') ?></p><?php endif; ?>
  <?php $listView = false; include __DIR__ . '/_my_tasks_filters.php'; ?>
  <details class="how-it-works">
    <summary>How it works</summary>
    <p>A task appears here when the step before it is done, and goes away when you do it. Overdue tasks stay at the top; after a few more days they are escalated to management.</p>
  </details>
  <?php if ($__filtered && array_sum(array_map(static fn (array $c): int => count($c['rows']), $columns)) === 0): ?>
    <p class="muted empty-state">No task matches — clear the search to see the whole queue.</p>
  <?php endif; ?>

  <div class="kanban-board">
    <?php foreach ($columns as $key => $col): ?>
    <div class="kanban-column" data-column="<?= htmlspecialchars($key) ?>">
      <div class="kanban-column-header">
        <span class="kanban-column-title"><?= htmlspecialchars($col['label']) ?></span>
        <span class="kanban-column-count"><?= count($col['rows']) ?></span>
      </div>
      <?php if ($col['rows'] === []): ?>
        <p class="kanban-column-empty">Nothing here</p>
      <?php else: ?>
        <?php foreach ($col['rows'] as $t): ?><?= $renderKanbanCard($t) ?><?php endforeach; ?>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
  </div>
</div>
