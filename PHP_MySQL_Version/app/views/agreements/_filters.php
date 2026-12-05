<?php
/**
 * Owner hard rule 2026-11-01: the same filters on the list and on the board.
 * App audit 5 Dec 2026: one filter bar — Find + small selects (status with its count, with, type, expiring) + Clear;
 * no separate chip row.
 */
$__anyFilter = $f['status'] !== 'all' || $f['party'] !== '' || $f['type'] !== '' || $f['within'] !== '' || $f['q'] !== '';
?>
<form method="get" action="/agreements" class="catalog-search list-find" role="search" data-agreements-filter>
  <?php if (!empty($listOfBoard)): ?><input type="hidden" name="view" value="list"><?php endif; ?>
  <input type="search" name="q" value="<?= htmlspecialchars($f['q']) ?>" maxlength="100" placeholder="Find — a name, type, title or note" aria-label="Search agreements">
  <select name="status" aria-label="Status" style="flex:0 1 auto;width:auto;min-width:9rem" onchange="this.form.submit()">
    <option value="all"<?= $f['status'] === 'all' ? ' selected' : '' ?>>All statuses (<?= array_sum($counts) ?>)</option>
    <?php foreach (\App\Repositories\AgreementRepository::STATUSES as $key => $label): if ($key === 'renewed' && $counts['renewed'] === 0) { continue; } ?>
      <option value="<?= $key ?>"<?= $f['status'] === $key ? ' selected' : '' ?>><?= htmlspecialchars($label) ?> (<?= (int) $counts[$key] ?>)</option>
    <?php endforeach; ?>
  </select>
  <select name="party" aria-label="With" style="flex:0 1 auto;width:auto;min-width:9rem" onchange="this.form.submit()">
    <option value="">With everyone</option>
    <?php foreach (\App\Repositories\AgreementRepository::PARTY_TYPES as $k => $label): if ($k === 'staff' && empty($canManage)) { continue; } ?>
      <option value="<?= $k ?>"<?= $f['party'] === $k ? ' selected' : '' ?>><?= htmlspecialchars($label) ?></option>
    <?php endforeach; ?>
  </select>
  <select name="type" aria-label="Type" style="flex:0 1 auto;width:auto;min-width:9rem" onchange="this.form.submit()">
    <option value="">All types</option>
    <?php foreach ($types as $t): ?><option value="<?= htmlspecialchars($t) ?>"<?= $f['type'] === $t ? ' selected' : '' ?>><?= htmlspecialchars($t) ?></option><?php endforeach; ?>
  </select>
  <select name="within" aria-label="Expiring within" style="flex:0 1 auto;width:auto;min-width:9rem" onchange="this.form.submit()">
    <option value="">Expiring any time</option>
    <?php foreach (['7', '30', '60', '90'] as $d): ?><option value="<?= $d ?>"<?= $f['within'] === $d ? ' selected' : '' ?>>Expiring within <?= $d ?> days</option><?php endforeach; ?>
  </select>
  <button type="submit" class="btn-sm">Find</button>
  <?php if ($__anyFilter): ?><a class="btn-sm btn-secondary" href="/agreements<?= !empty($listOfBoard) ? '?view=list' : '' ?>">Clear</a><?php endif; ?>
</form>
