<?php
/**
 * The Clients tab bar and Find box, shared by clients/index.php and clients/inactive.php.
 * Owner 5 Dec 2026 ("approve 3"): ONE D-472 link-tab bar "All (n) · Clients (n) · Prospects (n) · Deactivated (n)"
 * — the D-394 choice back as visible one-click tabs (it had become a drop-down in the Find row). All / Clients /
 * Prospects list active records; Deactivated is its own page (/clients/inactive). Every count follows the Find box.
 * Expects $tabCounts (all, clients, prospects, inactive), $search, $activeTab ('all'|'clients'|'prospects'|'inactive').
 */
$__q = (string) ($search ?? '');
$__tabs = [
    'all' => ['All', '/clients', []],
    'clients' => ['Clients', '/clients', ['show' => 'clients']],
    'prospects' => ['Prospects', '/clients', ['show' => 'prospects']],
    'inactive' => ['Deactivated', '/clients/inactive', []],
];
$__tabUrl = static function (string $key, bool $withSearch) use ($__tabs, $__q): string {
    [, $path, $query] = $__tabs[$key];
    if ($withSearch && $__q !== '') {
        $query = ['q' => $__q] + $query;
    }
    return $path . ($query ? '?' . http_build_query($query) : '');
};
?>
  <nav class="tabs-nav" aria-label="Clients" data-testid="client-tabs">
    <?php foreach ($__tabs as $__k => [$__label]): ?>
    <a class="tab-btn" aria-selected="<?= $activeTab === $__k ? 'true' : 'false' ?>" href="<?= htmlspecialchars($__tabUrl($__k, true)) ?>" data-client-tab="<?= $__k ?>"><?= $__label ?> <span class="nav-badge"><?= (int) ($tabCounts[$__k] ?? 0) ?></span></a>
    <?php endforeach; ?>
  </nav>
  <form method="get" action="<?= $activeTab === 'inactive' ? '/clients/inactive' : '/clients' ?>" class="catalog-search list-find" role="search" data-clients-find>
    <input type="search" name="q" value="<?= htmlspecialchars($__q) ?>" placeholder="Find a client, country or e-mail — e.g. Rotterdam" aria-label="Find a client (name, ref, country or e-mail)" maxlength="100">
    <?php if (in_array($activeTab, ['clients', 'prospects'], true)): // Find stays on the open tab ?>
    <input type="hidden" name="show" value="<?= $activeTab ?>">
    <?php endif; ?>
    <button type="submit" class="btn-sm">Find</button>
    <?php if ($__q !== ''): ?><a class="btn-sm btn-secondary" href="<?= htmlspecialchars($__tabUrl($activeTab, false)) ?>">Clear</a><?php endif; ?>
  </form>
