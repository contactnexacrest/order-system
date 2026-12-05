<?php
/** Owner hard rule 2026-11-01: the same filters on the list and on the board. Whole-app redesign (5 Dec 2026, mockup a05):
 *  status filters as link tabs with counts (D-472 look), one compact filter row. */
$__q = ($q !== '' ? '&amp;q=' . rawurlencode($q) : '') . (($brand ?? '') !== '' ? '&amp;brand=' . rawurlencode((string) $brand) : ''); // D-431: the Brand filter is kept
$__view = !empty($listOfBoard) ? '&amp;view=list' : '';
?>
<nav class="tabs-nav" aria-label="Associate status" data-status-tabs>
  <a class="tab-btn" aria-selected="<?= $status === 'all' ? 'true' : 'false' ?>" href="/associates?status=all<?= $__view . $__q ?>">All (<?= array_sum($counts) ?>)</a>
  <?php foreach (\App\Repositories\AssociateRepository::STATUSES as $key => $label): if ($key === 'inactive' && $counts['inactive'] === 0) { continue; } ?>
    <a class="tab-btn" aria-selected="<?= $status === $key ? 'true' : 'false' ?>" href="/associates?status=<?= $key . $__view . $__q ?>"><?= htmlspecialchars($label) ?> (<?= (int) $counts[$key] ?>)</a>
  <?php endforeach; ?>
</nav>
<form method="get" action="/associates" class="filter-bar">
  <input type="hidden" name="status" value="<?= htmlspecialchars($status) ?>">
  <?php if (!empty($listOfBoard)): ?><input type="hidden" name="view" value="list"><?php endif; ?>
  <input type="search" name="q" value="<?= htmlspecialchars($q) ?>" maxlength="100" placeholder="Find: name, e-mail, code or country (e.g. Dubai)" aria-label="Search associates">
  <?php if (!empty($brands)): // D-431 ?>
  <select name="brand" data-brand-filter aria-label="Brand"><option value="">All brands</option><option value="none"<?= ($brand ?? '') === 'none' ? ' selected' : '' ?>>NexaCrest (no brand)</option>
    <?php foreach ($brands as $__b): ?><option value="<?= (int) $__b['id'] ?>"<?= ($brand ?? '') === (string) $__b['id'] ? ' selected' : '' ?>><?= htmlspecialchars((string) $__b['name']) ?></option><?php endforeach; ?>
  </select>
  <?php endif; ?>
  <button type="submit" class="btn-sm">Search</button>
  <?php if ($q !== '' || ($brand ?? '') !== ''): ?><a class="btn-sm btn-secondary" href="/associates?status=<?= htmlspecialchars($status) . $__view ?>">Clear</a><?php endif; ?>
</form>
<?php if ($canBank && $pendingBank > 0): ?><div class="alert alert-warning"><?= (int) $pendingBank ?> bank-detail change(s) wait for checking — open the associate, section "Bank details".</div><?php endif; ?>
