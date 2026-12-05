<?php use App\Helpers\Csrf; use App\Helpers\View; ?>
<?php
/**
 * Products list. Owner decision D-361 (13 Nov 2026, mockup products_now_vs_after.png): one row
 * per product, built from the suppliers' products — Suppliers (active), Lowest – highest
 * supplier price (each a link to that offer's Edit price), the configured Base price, the USD
 * columns as before, the latest supplier quote, and where the product stands (Configured / Not
 * configured / No active supplier / No supplier yet) with a filter for each. New products come
 * from Procurement › Suppliers › "+ Add product" ("+ Add Product" and "Link suppliers" are gone
 * from here). Node twin: views/products/index.njk.
 */
$__filters = ['active' => 'Active', 'inactive' => 'Inactive', 'all' => 'All', 'not_configured' => 'Not configured', 'no_active_supplier' => 'No active supplier', 'no_supplier_yet' => 'No supplier yet'];
$__money = static fn (float $v): string => '₹' . \App\Helpers\MoneyFormat::indian($v, 2);
?>
<div class="card page-wide">
  <h1>Products</h1>
  <p class="muted">Every product you sell, with its category, HS code and price check.</p>
  <?php if (!empty($canPriceRules) || !empty($canPricingSettings) || !empty($canGoSuppliers)): ?><p class="related-pages">Related pages: <?php if (!empty($canPriceRules)): ?><a href="/products/price-rules">Category price rules →</a> <?php endif; ?><?php if (!empty($canPricingSettings)): ?><a href="/pricing/settings">Global pricing settings →</a> <?php endif; ?><?php if (!empty($canGoSuppliers)): ?><a href="/suppliers">Suppliers →</a><?php endif; ?></p><?php endif; ?>
  <details class="how-it-works"><summary>How it works</summary>
    <p>One row per product, built from the suppliers' products — specifications, HS code, suppliers and the configured base price. Products are picked on order lines and used for price checks. The prices here are internal and are never shown to buyers; an associate sees only their own price list.</p>
    <p>New products are added from <b>Procurement › Suppliers › + Add product</b>; they then appear here to configure.</p>
    <p>"Supplier prices" are the active suppliers' lowest – highest prices, quoted the same way as the base price. The <b>configured base price</b> is fixed when the product is configured (default = the highest supplier price) and never changes by itself; all USD columns are worked out from it. A product that is not configured, or has no active supplier, is not offered on orders. <span class="badge badge-danger">No supplier yet</span> = a product from before suppliers were linked: it keeps working until a supplier is linked.</p>
    <?php if (!empty($canBuildup)): ?><p>Supplier prices are in ₹; every other price is in USD per the product's unit, FOB, worked out from the configured base price. Yellow badge = this product overrides a pricing value; a supplier price older than the "stale" setting or past its valid-until date is marked.</p>
    <p><b>Cost</b> = the configured base price + CHA &amp; transport + other costs, in USD — what the stone really costs us at the port. <b>Min price</b> = cost + the minimum margin — never quote below it. "Show all columns" adds Associate lowest and the Latest supplier quote.</p><?php endif; ?>
  </details>

  <?php if ($everCount === 0 && !$searched): ?>
    <div class="empty-state" data-testid="products-empty">
      <h2>No products yet</h2>
      <p>1. Add a supplier · 2. Add the products they offer, with their price · 3. The products appear here — click <b>Configure</b> to set the selling price.</p>
      <?php if (!empty($canGoSuppliers)): ?><p><a class="btn-sm" href="/suppliers">Go to Suppliers</a></p><?php endif; ?>
    </div>
  <?php else: ?>

  <form method="get" action="/products" class="catalog-search filter-bar">
    <input type="text" name="q" value="<?= View::e($query) ?>" placeholder="Find: name, HS code or supplier (e.g. 6802)" aria-label="Search by name, HS code, specification or supplier">
    <?php if ($status !== 'active'): ?><input type="hidden" name="status" value="<?= View::e($status) ?>"><?php endif; ?>
    <?php // D-435: brand and category (a main category includes its sub-categories). ?>
    <select name="brand" aria-label="Brand">
      <option value="">All brands</option>
      <option value="none"<?= $catalogFilter['brand'] === 'none' ? ' selected' : '' ?>>Company-wide</option>
      <?php foreach ($catalogFilter['brands'] as $__b): ?><option value="<?= (int) $__b['id'] ?>"<?= $catalogFilter['brand'] === (string) $__b['id'] ? ' selected' : '' ?>><?= View::e((string) $__b['name']) ?></option><?php endforeach; ?>
    </select>
    <select name="category" aria-label="Category">
      <option value="">All categories</option>
      <?php foreach ($catalogFilter['categories'] as $__c): ?><option value="<?= (int) $__c['id'] ?>"<?= $catalogFilter['category'] === (string) $__c['id'] ? ' selected' : '' ?>><?= (int) ($__c['level'] ?? 1) === 2 ? '— ' : '' ?><?= View::e((string) $__c['name']) ?></option><?php endforeach; ?>
    </select>
    <button type="submit" class="btn-sm">Search</button>
    <?php if ($searched || $catalogFilter['qs'] !== ''): ?><a class="btn-sm" href="/products<?= $status !== 'active' ? '?status=' . View::e($status) : '' ?>">Clear</a><?php endif; ?>
  </form>
  <?php // Owner (12 Nov 2026): Active · Inactive · All; D-361: Not configured · No active supplier · No supplier yet. ?>
  <?php if ($statusCounts !== null): ?>
    <nav class="tabs-nav" aria-label="Show products by status">
      <?php foreach ($__filters as $__k => $__label): ?>
        <?php if (in_array($__k, ['active', 'inactive', 'all'], true) || (int) $statusCounts[$__k] > 0 || $status === $__k): ?>
        <a class="tab-btn" aria-selected="<?= $status === $__k ? 'true' : 'false' ?>" href="/products?status=<?= $__k ?><?= $searched ? '&amp;q=' . View::e(rawurlencode($query)) : '' ?><?= View::e($catalogFilter['qs']) ?>" data-filter="<?= $__k ?>"><?= $__label ?> (<?= (int) $statusCounts[$__k] ?>)</a>
        <?php endif; ?>
      <?php endforeach; ?>
    </nav>
    <?php if ($status !== 'active'): ?><p class="muted small">An inactive product cannot be picked on new order lines. "Used on" shows where it is still used: only a product that is not used anywhere can be deleted.</p><?php endif; ?>
  <?php endif; ?>

  <?php // D-304 (point 14): the pricing rate, explained — price build-up viewers only. ?>
  <?php if (!empty($canBuildup) && !empty($fx)): include __DIR__ . '/../pricing/_fx_rate_line.php'; endif; ?>
  <?php if (!empty($canLinkPrices) && $unlinkedCount > 0): ?><div class="btn-row"><a class="btn-sm" href="/products/link-prices" data-testid="link-these-prices">Link these prices (<?= (int) $unlinkedCount ?>)</a></div><?php endif; ?>

  <?php if (!$canBrowse && !$searched): ?>
    <p class="muted">Enter a search term above to find a product. You do not have permission to browse the full catalog list.</p>
  <?php else: ?>
    <?php /* D-365 (owner go, 13 Nov 2026, mockups plist2_t1 / plist2_t2): the short view — Name (with
       HS code · origin · "per <unit>" under it), Suppliers, Supplier prices (₹) and Base price with
       their unit and thickness, Cost and Min price highlighted, Staff lowest, Staff quote "/ unit",
       Status, Actions. "Show all columns" adds Associate lowest and Latest supplier quote (shaded),
       remembered per user in this browser; without JavaScript ?cols=all. Every figure on one line;
       the Name column stays put while the table scrolls sideways. */
      $__unitOf = static fn (array $p): string => \App\Services\LineUnits::label((string) ($p['reference_unit'] ?? '')) ?: 'unit';
      $__usdRate = !empty($fx) ? (float) $fx['rate'] : null;
      $__hasExtra = !empty($canBuildup) || $canViewPricing;
      // D-384 (18 Nov 2026): each product's "Sold as" (its ticked specifications), one query for the page.
      $__soldAs = \App\Services\ProductForms::soldAsByProduct(array_map(static fn (array $p): int => (int) $p['id'], $products)); ?>
    <?php if ($__hasExtra): ?>
      <form method="get" action="/products" class="show-all-form">
        <?php if ($status !== 'active'): ?><input type="hidden" name="status" value="<?= View::e($status) ?>"><?php endif; ?>
        <?php if ($searched): ?><input type="hidden" name="q" value="<?= View::e($query) ?>"><?php endif; ?>
        <label class="inline"><input type="checkbox" name="cols" value="all"<?= !empty($showAll) ? ' checked' : '' ?> data-show-all-columns="product-list" data-pref-key="products.showAllColumns.<?= (int) ($prefUser ?? 0) ?>"> Show all columns</label>
        <noscript><button type="submit" class="btn-sm btn-secondary">Apply</button></noscript>
      </form>
    <?php endif; ?>
    <div class="table-scroll product-list-scroll">
    <table class="list product-list<?= !empty($showAll) ? ' show-all' : '' ?>" id="product-list">
      <tr>
        <?php if ($canManage): // D-435: tick products to move them to another (sub-)category of the same brand ?><th class="col-select"><span class="sr-only">Select</span></th><?php endif; ?>
        <th class="name-col">Name</th>
        <?php if ($canViewPricing): ?><th>Suppliers</th><th>Supplier prices (₹)</th><th>Base price</th><?php endif; ?>
        <?php // Owner decision D-245 (4 Nov 2026): the price build-up for MD/ED; the quote and lowest price for selling-price staff. ?>
        <?php if (!empty($canBuildup)): ?><th class="num col-key">Cost (USD)<span class="col-sub">our real cost</span></th><th class="num col-key">Min price (USD)<span class="col-sub">never below</span></th><th class="num">Staff lowest (USD)</th><th class="num">Staff quote (USD)</th><th class="num col-extra">Associate lowest (USD)</th><?php endif; ?>
        <?php // D-305 (point 19): staff see only the quote and their own lowest price. ?>
        <?php if (!empty($canStaffPrice)): ?><th class="num">Quote price (USD)</th><th class="num">Your lowest (USD)</th><?php endif; ?>
        <?php if ($canViewPricing || !empty($canBuildup)): ?><th class="col-extra">Latest supplier quote</th><?php endif; ?>
        <th>Status</th>
        <?php if ($status !== 'active'): ?><th>Used on</th><?php endif; ?>
        <th>Actions</th>
      </tr>
      <?php if (empty($products)): ?>
        <tr><td colspan="16" class="muted">No products found.</td></tr>
      <?php endif; ?>
      <?php foreach ($products as $p): $__st = $p['standing']; $__o = $p['offers_view'] ?? null; $__u = $__unitOf($p);
        $__sub = array_values(array_filter([(string) ($p['hs_code'] ?? ''), (string) ($p['origin'] ?? '')], static fn (string $v): bool => trim($v) !== '')); $__sub[] = 'per ' . $__u; ?>
        <tr data-product-row="<?= (int) $p['id'] ?>">
          <?php if ($canManage): ?><td class="col-select"><input type="checkbox" name="product_ids[]" value="<?= (int) $p['id'] ?>" form="move-category-form" data-brand="<?= View::e((string) ($p['brand_name'] ?? '')) ?>" aria-label="Select <?= View::e($p['name']) ?>"></td><?php endif; ?>
          <td class="name-col"><a class="product-name" href="/products/<?= (int) $p['id'] ?>"><?= View::e($p['name']) ?></a><?php if (($p['approval_status'] ?? 'approved') !== 'approved'): // D-435 ?> <a class="badge <?= $p['approval_status'] === 'pending' ? 'badge-warning' : 'badge-danger' ?>" href="/products/<?= (int) $p['id'] ?>#approval" data-approval-badge><?= $p['approval_status'] === 'pending' ? 'Waiting for approval' : 'Not approved' ?></a><?php endif; ?><?= ($p['category_label'] ?? '') !== '' ? ' <small class="muted" data-category-label>' . View::e($p['category_label']) . '</small>' : '' ?><?php if (!empty($canBuildup) && ($p['ready_to_fix'] ?? 0) > 0): ?> <a class="badge badge-danger" href="/products/<?= (int) $p['id'] ?>#pricing-ready" title="Pricing ready? — something to fix before this product can be priced">Pricing: <?= (int) $p['ready_to_fix'] ?> to fix</a><?php endif; ?><?php if (!empty($canBuildup) && ($p['pricing']['overrides'] ?? []) !== []): ?> <span class="badge badge-warning" title="This product overrides a pricing value"><?= View::e(implode(', ', $p['pricing']['overrides'])) ?></span><?php endif; ?>
            <span class="name-sub"><?= View::e(implode(' · ', $__sub)) ?></span>
            <span class="name-sub sold-as-line" data-testid="sold-as-<?= (int) $p['id'] ?>">Sold as: <?= isset($__soldAs[(int) $p['id']]) ? View::e(implode(', ', array_column($__soldAs[(int) $p['id']], 'name'))) : '<span class="muted">not ticked (every specification)</span>' ?></span></td>
          <?php if ($canViewPricing): ?>
            <td><?= (int) $__st['usable'] ?> active<?php if ((int) $__st['paused'] > 0): ?><br><small class="muted"><?= (int) $__st['paused'] ?> paused</small><?php endif; ?></td>
            <td><?php if ($__o['lowest'] === null): ?>—<?php else: ?>
              <?php $__pair = (int) $__o['lowest']['id'] === (int) $__o['highest']['id'] ? [[$__o['lowest'], '']] : [[$__o['lowest'], 'price-low'], [$__o['highest'], 'price-high']]; ?>
              <?php foreach ($__pair as $__i => [$__r, $__cls]): ?><?= $__i > 0 ? ' – ' : '' ?><?php if (!empty($canEditPrice)): ?><a href="/products/suppliers/<?= (int) $__r['id'] ?>/edit-price?from=products" class="<?= $__cls ?>" title="<?= View::e((string) $__r['supplier_name']) ?> — Edit price">₹<?= View::e(\App\Services\ThicknessPrices::amount((float) $__r['base']['inr'])) ?></a><?php else: ?><span class="<?= $__cls ?>">₹<?= View::e(\App\Services\ThicknessPrices::amount((float) $__r['base']['inr'])) ?></span><?php endif; ?><?php endforeach; ?>
              <span class="unit-tail">/ <?= View::e((string) $__o['short']) ?></span><?php endif; ?></td>
            <td><?php if ($__o['base'] === null): ?><span class="muted">not set</span><?php else: ?>₹<?= View::e($__o['base']['amount']) ?> <span class="unit-tail">/ <?= View::e($__o['base']['short']) ?></span>
              <?php if ($canManage && $__usdRate !== null && $__usdRate > 0): // D-304: product editors only ?><br><b class="usd-approx">≈ USD <?= number_format((float) $__o['base']['inr'] / $__usdRate, 2) ?></b><?php endif; ?><?php endif; ?></td>
          <?php endif; ?>
          <?php if (!empty($canBuildup)): $__b = $p['pricing']['build']; ?>
            <?php if ($__b === null): ?>
              <td colspan="4" class="muted small wrap"><?= View::e((string) $p['pricing']['missing']) ?></td>
              <td class="num col-extra">—</td>
            <?php else: ?>
              <td class="num col-key"><b><?= number_format($__b['cost'], 2) ?></b></td>
              <td class="num col-key"><b><?= number_format($__b['minimum'], 2) ?></b></td>
              <td class="num"><?= number_format($__b['staff_floor'], 2) ?></td>
              <td class="num"><b><?= number_format($__b['staff_quote'], 2) ?></b> <span class="unit-tail">/ <?= View::e($__u) ?></span></td>
              <td class="num col-extra"><?= $p['pricing']['lowest'] === null ? '—' : number_format($p['pricing']['lowest']['floor'], 2) ?></td>
            <?php endif; ?>
          <?php endif; ?>
          <?php if (!empty($canStaffPrice)): $__b = $p['pricing']['build']; ?>
            <td class="num"><?php if ($__b === null): ?>—<?php else: ?><b><?= number_format($__b['staff_quote'], 2) ?></b> <span class="unit-tail">/ <?= View::e($__u) ?></span><?php endif; ?></td>
            <td class="num"><?= $__b === null ? '—' : number_format($__b['staff_floor'], 2) ?></td>
          <?php endif; ?>
          <?php if ($canViewPricing || !empty($canBuildup)): ?>
            <td class="col-extra"><?= View::e(\App\Helpers\Dates::short((string) (($__o['latest_quote'] ?? null) ?? ($p['pricing']['price_date'] ?? null) ?? '—'))) ?><?php if (!empty($canBuildup) && ($p['pricing']['staleness'] ?? null) !== null && $p['pricing']['build'] !== null): ?> <span class="badge <?= $p['pricing']['staleness'] === 'expired' ? 'badge-danger' : 'badge-warning' ?>"><?= $p['pricing']['staleness'] === 'expired' ? 'Expired' : 'Stale' ?></span><?php endif; ?></td>
          <?php endif; ?>
          <td><span class="badge <?= $p['is_active'] ? 'badge-active' : 'badge-inactive' ?>"><?= $p['is_active'] ? 'Active' : 'Inactive' ?></span>
            <br><span class="badge <?= View::e($__st['badge']) ?>" data-standing="<?= View::e($__st['key']) ?>"><?= View::e($__st['label']) ?></span></td>
          <?php if ($status !== 'active'): ?><td<?= $p['is_active'] || ($p['usage']['total'] ?? 0) === 0 ? ' class="muted"' : '' ?>><?= $p['is_active'] ? '—' : View::e($p['usage_text']) ?></td><?php endif; ?>
          <td>
            <?php /* D-363 (13 Nov 2026): small buttons on one line (.row-actions, as D-362) — the main action filled
                     (Edit, or Configure when not configured), View / Duplicate outlined; wraps neatly on a narrow screen. */ ?>
            <div class="row-actions product-list-actions">
            <?php if ($canManage): // D-361: Configure (not configured) or Edit — manage_product_catalog only (owner decision 2) ?>
              <?php if ($__st['configured']): ?><a class="btn-sm" href="/products/<?= (int) $p['id'] ?>/configure">Edit</a>
              <?php else: ?><a class="btn-sm" href="/products/<?= (int) $p['id'] ?>/configure">Configure</a><?php endif; ?>
            <?php endif; ?>
            <?php if ($__st['no_supplier_yet'] && !empty($canLinkSupplier)): // decision 1 part A ?><a class="btn-sm" href="/products/<?= (int) $p['id'] ?>/link-supplier">Link a supplier</a><?php endif; ?>
            <a class="btn-sm btn-secondary" href="/products/<?= (int) $p['id'] ?>">View</a>
            <?php if ($canManage): // Owner decision D-358 (13 Nov 2026) ?><a class="btn-sm btn-secondary" href="/products/<?= (int) $p['id'] ?>/duplicate" data-duplicate-link>Duplicate</a><?php endif; ?>
            <?php if ($canManage && !$p['is_active']): ?>
              <?php if ($__st['can_activate']): ?>
                <form method="post" action="/products/<?= (int) $p['id'] ?>/reactivate" class="inline-form" style="display:inline"><?= Csrf::field() ?><input type="hidden" name="return_to" value="list"><input type="hidden" name="status" value="<?= View::e($status) ?>"><?php if ($searched): ?><input type="hidden" name="q" value="<?= View::e($query) ?>"><?php endif; ?><button type="submit" class="btn-sm">Reactivate</button></form>
              <?php else: ?>
                <button type="button" class="btn-sm btn-secondary" disabled title="<?= View::e((string) $__st['reason']) ?>">Reactivate</button>
              <?php endif; ?>
              <?php if ($p['delete_refusal'] === null): ?>
                <form method="post" action="/products/<?= (int) $p['id'] ?>/delete" class="inline-form" style="display:inline" data-confirm="Delete &quot;<?= View::e($p['name']) ?>&quot;? It is not used anywhere. Its supplier prices, images and price history are deleted too. This cannot be undone."><?= Csrf::field() ?><button type="submit" class="btn-sm btn-danger-outline">Delete…</button></form>
              <?php else: ?>
                <button type="button" class="btn-sm btn-secondary" disabled title="<?= View::e($p['delete_refusal']) ?>">Delete</button>
              <?php endif; ?>
            <?php endif; ?>
            </div>
            <?php if ($canManage && !$p['is_active'] && $p['delete_refusal'] !== null): ?><div class="muted small"><?= View::e($p['delete_refusal']) ?></div><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
    </table>
    <?php if ($canManage && $products !== []): // D-435 ?>
    <form method="post" action="/products/move-category" id="move-category-form" class="filter-bar" data-move-category style="align-items:flex-end">
      <?= Csrf::field() ?>
      <input type="hidden" name="return_to" value="<?= View::e('/products?status=' . $status . ($searched ? '&q=' . rawurlencode($query) : '') . $catalogFilter['qs']) ?>">
      <label>Move the ticked products to *<select name="category_id" required data-category-select style="min-width:16rem">
        <option value="">Choose…</option>
        <?php $__catGroups = $moveGroups; $__catSelected = null; require __DIR__ . '/_category_options.php'; // D-491 ?>
      </select></label>
      <?php if (\App\Services\AssociateBrands::userBrandId() === null): // D-495 ?>
      <label>Reason <small class="muted">(only when a ticked product goes to another brand · Audit Log)</small><input type="text" name="move_reason" style="width:24rem;max-width:100%" maxlength="300" minlength="10" data-required-if-brand-changed="category_id" data-required-if-brand-changed-message="Give a reason for moving products to another brand (at least 10 characters)." placeholder="e.g. Created under the wrong brand; they are TextileCrest products"></label>
      <p class="notice notice-warning full" data-brand-warning hidden style="flex-basis:100%"></p>
      <?php endif; ?>
      <button type="submit" class="btn-sm">Move to category</button>
      <p class="muted small" style="flex-basis:100%;margin:0">Within the same brand freely; to another brand only by staff who see all brands, with a reason. Their documents print from the new category's settings for orders priced from now on; orders already priced keep theirs.</p>
    </form>
    <?php endif; ?>
    </div>
  <?php endif; ?>
  <?php endif; ?>
</div>
