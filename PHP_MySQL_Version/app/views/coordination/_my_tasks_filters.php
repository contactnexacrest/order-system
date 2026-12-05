<?php
/**
 * App audit 5 Dec 2026 (owner "approve all", mockup a01): the My tasks tabs (D-472 look; server-side links, the same
 * filter as before) and the Find row — shared by the list and the board (owner hard rule 2026-11-01).
 * Expects $mine, $ownOnly, $counts, $find, $type, $typeOptions, $listView (true on the list of a Kanban user).
 * Node twin: coordination/_my_tasks_filters.njk.
 */
$__view = !empty($listView) ? 'view=list' : '';
$__extra = static function (array $q) use ($find, $type): string {
    if ($find !== '') { $q['q'] = $find; }
    if ($type !== '') { $q['type'] = $type; }
    return $q === [] ? '' : '?' . htmlspecialchars(http_build_query($q));
};
?>
<?php if (empty($ownOnly)): ?>
<div class="tabs-nav my-tasks-tabs" role="navigation" aria-label="Whose tasks">
  <a class="tab-btn" aria-selected="<?= $mine ? 'false' : 'true' ?>" href="/my-tasks<?= $__extra(!empty($listView) ? ['view' => 'list'] : []) ?>">My department <span class="nav-badge"><?= (int) $counts['department'] ?></span></a>
  <a class="tab-btn" aria-selected="<?= $mine ? 'true' : 'false' ?>" href="/my-tasks<?= $__extra(['show' => 'mine'] + (!empty($listView) ? ['view' => 'list'] : [])) ?>">Only orders I own <span class="nav-badge"><?= (int) $counts['mine'] ?></span></a>
</div>
<?php endif; ?>
<form method="get" action="/my-tasks" class="filter-row my-tasks-find" role="search">
  <?php if ($mine && empty($ownOnly)): ?><input type="hidden" name="show" value="mine"><?php endif; ?>
  <?php if (!empty($listView)): ?><input type="hidden" name="view" value="list"><?php endif; ?>
  <input type="search" name="q" value="<?= htmlspecialchars($find) ?>" placeholder="Order or task, e.g. 0412030" aria-label="Find an order or task" maxlength="100">
  <select name="type" aria-label="Task type" style="max-width:18rem">
    <option value="">All task types</option>
    <?php foreach ($typeOptions as $__k => $__title): ?>
    <option value="<?= htmlspecialchars((string) $__k) ?>"<?= $type === (string) $__k ? ' selected' : '' ?>><?= htmlspecialchars($__title) ?></option>
    <?php endforeach; ?>
  </select>
  <button type="submit" class="btn-sm">Find</button>
  <?php if ($find !== '' || $type !== ''): ?><a class="btn-sm btn-secondary" href="/my-tasks<?= $mine && empty($ownOnly) ? '?show=mine' . (!empty($listView) ? '&amp;view=list' : '') : (!empty($listView) ? '?view=list' : '') ?>">Clear</a><?php endif; ?>
</form>
