<?php
/**
 * App audit 5 Dec 2026 (mockup a04): the Clients tab bar (Active n / Deactivated n, D-472 look, links — each tab
 * is its own page) and the Find box. Shared by clients/index.php and clients/inactive.php. Expects $tabCounts,
 * $search, $activeTab ('active'|'inactive'); on the Active tab also $show and $counts (D-394 Show filter).
 */
$__q = (string) ($search ?? '');
$__base = $activeTab === 'inactive' ? '/clients/inactive' : '/clients';
?>
  <div class="tabs-nav" aria-label="Clients">
    <a class="tab-btn" aria-selected="<?= $activeTab === 'active' ? 'true' : 'false' ?>" href="/clients<?= $__q !== '' ? '?q=' . htmlspecialchars(urlencode($__q)) : '' ?>">Active <span class="nav-badge"><?= (int) ($tabCounts['active'] ?? 0) ?></span></a>
    <a class="tab-btn" aria-selected="<?= $activeTab === 'inactive' ? 'true' : 'false' ?>" href="/clients/inactive<?= $__q !== '' ? '?q=' . htmlspecialchars(urlencode($__q)) : '' ?>">Deactivated <span class="nav-badge"><?= (int) ($tabCounts['inactive'] ?? 0) ?></span></a>
  </div>
  <form method="get" action="<?= $__base ?>" class="catalog-search list-find" role="search" data-clients-find>
    <input type="search" name="q" value="<?= htmlspecialchars($__q) ?>" placeholder="Find a client, country or e-mail — e.g. Rotterdam" aria-label="Find a client (name, ref, country or e-mail)" maxlength="100">
    <?php if ($activeTab === 'active'): // Owner decision D-394: Show All · Clients · Prospects ?>
    <select name="show" aria-label="Show" style="flex:0 1 auto;width:auto;min-width:9rem" data-testid="client-show-chips" onchange="this.form.submit()">
      <?php foreach (['all' => 'All', 'clients' => 'Clients', 'prospects' => 'Prospects'] as $__k => $__l): ?>
        <option value="<?= $__k ?>" <?= ($show ?? 'all') === $__k ? 'selected' : '' ?>><?= $__l ?> (<?= (int) ($counts[$__k] ?? 0) ?>)</option>
      <?php endforeach; ?>
    </select>
    <?php endif; ?>
    <button type="submit" class="btn-sm">Find</button>
    <?php if ($__q !== '' || ($activeTab === 'active' && ($show ?? 'all') !== 'all')): ?><a class="btn-sm btn-secondary" href="<?= $__base ?>">Clear</a><?php endif; ?>
  </form>
