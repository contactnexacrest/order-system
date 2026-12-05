<?php
/**
 * Pricing › Specifications without a category (whole-app redesign bug fix, 5 Dec 2026, mockup a06): it used to open
 * category 1 only; now it asks which category — each row opens that category's "Options & price effect" tab.
 * Expects $categories (ProductCategoryRepository::tree()). Node twin: views/pricing/spec_picker.njk.
 */
use App\Helpers\View;
?>
<div class="card page-wide">
  <h1>Specifications</h1>
  <p class="muted">Pick a category to see and change its specifications and the options that change its prices.</p>
  <div class="filter-bar"><input type="search" placeholder="Find a category (e.g. Granite)" aria-label="Find a category" data-table-filter="#spec-category-list"></div>
  <div class="table-scroll"><table class="list" id="spec-category-list" data-spec-picker>
    <tr><th>Category</th><th>Brand</th><th>Status</th><th></th></tr>
    <?php foreach ($categories as $c): $__sub = (int) ($c['level'] ?? 1) === 2; ?>
      <tr>
        <td><?= $__sub ? '<span class="muted">↳</span> ' : '' ?><a href="/products/categories/<?= (int) $c['id'] ?>?tab=options"><?= View::e((string) $c['name']) ?></a><?= $__sub ? '<span class="cell-sub">sub-category of ' . View::e((string) ($c['main_category_name'] ?? '')) . '</span>' : '' ?></td>
        <td><?= ($c['brand_name'] ?? '') !== '' ? View::e((string) $c['brand_name']) : '<span class="muted">Company-wide</span>' ?></td>
        <td><span class="badge <?= (int) $c['is_active'] === 1 ? 'badge-success' : 'badge-muted' ?>"><?= (int) $c['is_active'] === 1 ? 'Active' : 'Inactive' ?></span></td>
        <td><a class="btn-sm btn-secondary" href="/products/categories/<?= (int) $c['id'] ?>?tab=options">Open options</a></td>
      </tr>
    <?php endforeach; ?>
    <?php if ($categories === []): ?><tr><td colspan="4" class="muted">No categories yet. Add one under Products › Categories first.</td></tr><?php endif; ?>
  </table></div>
</div>
