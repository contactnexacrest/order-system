<?php
/**
 * My tasks — list (D-214 phase 4). App audit 5 Dec 2026 (owner "approve all", mockup a01): tabs with counts, a Find
 * row, the tasks in folds Overdue / Due this week / Later, Open first, dates "04 Dec 2026"; on a phone only the
 * table scrolls. Node twin: coordination/my_tasks.njk; board: my_tasks_kanban.php.
 */
$__filtered = $find !== '' || $type !== '';
$__firstOpen = null;
foreach ($groups as $__k => $__g) { if ($__g['rows'] !== []) { $__firstOpen = $__k; break; } }
?>
<div class="card page-wide">
  <h1>My tasks</h1>
  <p class="muted">What <?= $acting ? htmlspecialchars($acting) : 'your department' ?> has to do next, earliest due first; a task goes away when you do it.</p>
  <?php if (!empty($ownOnly)): ?><p class="alert alert-info my-tasks-own-only"><?= htmlspecialchars('You are not a member of any department at the moment, so only tasks on orders you own are listed here. Admin can add you to a department to see its queue.') ?></p><?php endif; ?>
  <?php $listView = !empty($kanbanUser); include __DIR__ . '/_my_tasks_filters.php'; ?>
  <?php if (!empty($kanbanUser)): ?><div class="btn-row"><a class="btn-sm btn-secondary" href="/my-tasks<?= $mine ? '?show=mine' : '' ?>">Switch to board view</a></div><?php endif; ?>
  <details class="how-it-works">
    <summary>How it works</summary>
    <p>A task appears here when the step before it is done, and goes away when you do it. Overdue tasks stay at the top; after a few more days they are escalated to management.</p>
  </details>

  <?php if ($tasks === []): ?>
    <p class="muted empty-state"><?= $__filtered ? 'No task matches — clear the search to see the whole queue.' : 'Nothing to do right now. A task appears here when the step before it on one of your orders is done.' ?></p>
  <?php else: ?>
  <?php foreach ($groups as $__key => $__g): ?>
  <details class="task-fold settings-section" data-due-group="<?= htmlspecialchars($__key) ?>"<?= ($__key === 'overdue' || $__key === $__firstOpen || $__filtered) && $__g['rows'] !== [] ? ' open' : '' ?>>
    <summary><span class="task-fold-title"><?= htmlspecialchars($__g['label']) ?></span> <span class="muted small task-fold-count" style="margin-left:auto;font-weight:400"><?= count($__g['rows']) ?> task<?= count($__g['rows']) === 1 ? '' : 's' ?></span></summary>
    <?php if ($__g['rows'] === []): ?>
      <p class="muted small" style="padding:0 1.25rem">Nothing here.</p>
    <?php else: ?>
    <div class="table-scroll">
    <table class="list my-tasks-table">
      <tr><th></th><th>Order</th><th>Task</th><th>Due</th><th>Owner</th></tr>
      <?php foreach ($__g['rows'] as $t): ?>
      <tr>
        <td><a class="btn-sm" href="<?= htmlspecialchars((string) $t['link']) ?>">Open</a></td>
        <td class="nowrap"><?= htmlspecialchars((string) $t['order_reference']) ?></td>
        <td><span class="dept-tag" style="--dept-color:<?= htmlspecialchars((string) $t['department_color']) ?>"><?= htmlspecialchars((string) $t['department_name']) ?></span> <?= htmlspecialchars((string) $t['title']) ?><?php if ((string) ($t['subject'] ?? '') !== ''): ?><span class="cell-sub"><?= htmlspecialchars((string) $t['subject']) ?></span><?php endif; ?></td>
        <td class="nowrap"><?= htmlspecialchars(\App\Helpers\Dates::short((string) $t['due_on'])) ?><?= (int) $t['escalated'] === 1 ? ' <span class="badge badge-danger">Escalated</span>' : ((int) $t['overdue'] === 1 ? ' <span class="badge badge-danger">Overdue</span>' : '') ?></td>
        <td><?= $t['owner_name'] !== null ? htmlspecialchars((string) $t['owner_name']) : '<span class="muted">no owner yet</span>' ?></td>
      </tr>
      <?php endforeach; ?>
    </table>
    </div>
    <?php endif; ?>
  </details>
  <?php endforeach; ?>
  <?php endif; ?>
</div>
