<?php
/**
 * Owner decision D-306 (point 20, 11 Nov 2026): Products › Categories › <category> is one
 * page with tabs — General (name, units, HS code, packing, documents) | Options and their
 * price effect (was Admin › Pricing › Specifications) | Price rules (D-300) | Products in
 * this category. Node twin: views/products/category.njk.
 */
use App\Helpers\Csrf;
use App\Helpers\View;

$__c = $category;
$__id = (int) $__c['id'];
// D-492 (owner 4 Dec 2026, mockup 2): the sitewide tab bar (D-472) and Destination markets in its own tab.
$__tabs = ['general' => 'General'];
if ($seesPricing) {
    $__tabs['options'] = 'Options & price effect';
    $__tabs['rules'] = 'Price rules';
    $__tabs['markets'] = 'Destination markets';
}
$__tabs['products'] = 'Products (' . count($products) . ')';
$__return = "/products/categories/{$__id}?tab=general";
?>
<div class="card page-wide">
  <h1><?= $main !== null ? 'Sub-category' : 'Category' ?>: <?= View::e((string) $__c['name']) ?><?= (int) $__c['is_system'] === 1 ? ' <small class="muted">(today\'s products)</small>' : '' ?></h1>
  <?php // D-435: where the category sits — brand › main category › sub-category. ?>
  <p class="muted small">Brand: <strong><?= ($effective['brand_id'] ?? null) ? View::e((string) (array_column($brands, 'name', 'id')[(int) $effective['brand_id']] ?? '')) : 'Company-wide' ?></strong><?php if ($main !== null): ?> · Main category: <a href="/products/categories/<?= (int) $main['id'] ?>"><?= View::e((string) $main['name']) ?></a> — an empty setting here uses <?= View::e((string) $main['name']) ?>'s value.<?php endif; ?></p>
  <div class="tabs-nav" role="tablist" aria-label="Category sections">
    <?php foreach ($__tabs as $__k => $__l): ?>
      <a class="tab-btn" role="tab" aria-selected="<?= $tab === $__k ? 'true' : 'false' ?>" href="/products/categories/<?= $__id ?>?tab=<?= $__k ?>"<?= $tab === $__k ? ' aria-current="page"' : '' ?>><?= View::e($__l) ?></a>
    <?php endforeach; ?>
  </div>

  <?php if ($tab === 'general'): $__allowed = \App\Repositories\ProductCategoryRepository::allowedUnits($__c); $__ro = $canManageCatalog ? '' : ' disabled'; ?>
    <?php if ((int) $__c['is_system'] !== 1): ?>
      <h2>Name and attributes</h2>
      <p class="muted small">The attributes an order line of this category carries — they print on the Quotation, Proforma Invoice and Commercial Invoice in the line's detail row, in this order, followed by the HS code.</p>
      <form method="post" action="/products/categories/<?= $__id ?>">
        <?= Csrf::field() ?>
        <input type="hidden" name="return_to" value="<?= View::e($__return) ?>">
        <?php // D-363 (13 Nov 2026): same layout as "Add a category" — name alone, then the attributes two per row. ?>
        <div class="cat-attr-grid">
        <label class="cat-name">Name *<input type="text" name="name" required minlength="2" maxlength="80" value="<?= View::e((string) $__c['name']) ?>" placeholder="e.g. Granite slabs"<?= $__ro ?>></label>
        <?php for ($i = 0; $i < $maxAttributes; $i++): $__req = $i === 0 && $main === null; ?>
        <label<?= $i === 0 ? ' class="cat-attr-first"' : '' ?>>Attribute <?= $i + 1 ?><?= $__req ? ' *' : '' ?><input type="text" name="attributes[]" maxlength="60" <?= $__req ? 'required' : '' ?> value="<?= View::e((string) ($__c['attributes'][$i] ?? '')) ?>" placeholder="<?= $main !== null ? View::e('As ' . $main['name'] . ': ' . ((string) ($main['attributes'][$i] ?? '') !== '' ? (string) $main['attributes'][$i] : 'none')) : (['e.g. Size', 'e.g. Grade', 'e.g. Colour', 'e.g. Finish', 'e.g. Thickness', 'e.g. Packing'][$i] ?? 'e.g. Finish') ?>"<?= $__ro ?>></label>
        <?php endfor; ?>
        </div>
        <?php if ($canSetBrand): ?>
        <label>Brand <small class="muted">(its sub-categories and products follow; empty = company-wide)</small><select name="brand_id">
          <option value="">Company-wide (no brand)</option>
          <?php foreach ($brands as $b): ?><option value="<?= (int) $b['id'] ?>"<?= (int) ($__c['brand_id'] ?? 0) === (int) $b['id'] ? ' selected' : '' ?>><?= View::e((string) $b['name']) ?></option><?php endforeach; ?>
        </select></label>
        <?php endif; ?>
        <label class="checkbox-row"><input type="checkbox" name="is_active" value="1" <?= (int) $__c['is_active'] === 1 ? 'checked' : '' ?><?= $__ro ?>> Active (offered on new order lines)</label>
        <?php if ($canManageCatalog): ?><div class="btn-row"><button type="submit" class="btn-sm">Save <?= View::e((string) $__c['name']) ?></button></div><?php endif; ?>
      </form>
    <?php else: ?>
      <p class="muted">Natural Stone is today's products: its Dimensions and Finish stay exactly as they are.</p>
      <?php if ($canSetBrand): ?>
      <form method="post" action="/products/categories/<?= $__id ?>" class="inline-form">
        <?= Csrf::field() ?>
        <input type="hidden" name="return_to" value="<?= View::e($__return) ?>">
        <input type="hidden" name="brand_only" value="1">
        <label>Brand <small class="muted">(its sub-categories and products follow; empty = company-wide)</small><select name="brand_id">
          <option value="">Company-wide (no brand)</option>
          <?php foreach ($brands as $b): ?><option value="<?= (int) $b['id'] ?>"<?= (int) ($__c['brand_id'] ?? 0) === (int) $b['id'] ? ' selected' : '' ?>><?= View::e((string) $b['name']) ?></option><?php endforeach; ?>
        </select></label>
        <button type="submit" class="btn-sm">Save brand</button>
      </form>
      <?php endif; ?>
    <?php endif; ?>

    <?php if ($subCategories !== []): ?>
      <h2>Sub-categories</h2>
      <p class="muted small"><?php foreach ($subCategories as $__i => $__s): ?><?= $__i > 0 ? ' · ' : '' ?><a href="/products/categories/<?= (int) $__s['id'] ?>"><?= View::e((string) $__s['name']) ?></a><?php endforeach; ?> — each uses this category's settings where it has none of its own.</p>
    <?php endif; ?>
    <h2>Settings</h2>
    <?php if ($main !== null): ?>
      <p class="muted small">Empty here = <?= View::e((string) $main['name']) ?>'s value. Now in use: unit <?= View::e((string) (($effective['default_unit'] ?? '') ?: 'any')) ?>, HS code <?= View::e((string) (($effective['default_hs_code'] ?? '') ?: '—')) ?>, packing <?= View::e((string) (($effective['packing_type'] ?? '') ?: '—')) ?>, T&amp;C clauses <?= View::e((string) ($tcClauseSets[$effective['tc_clause_set'] ?? ''] ?? '—')) ?>.</p>
    <?php endif; ?>
    <p class="muted small">What an order line of the category starts with: its unit (and the only units it may use), its HS code for goods, its packing type, the quality documents its orders must collect, and the T&amp;C clause set.</p>
    <form method="post" action="/products/categories/<?= $__id ?>/settings">
      <?= Csrf::field() ?>
      <input type="hidden" name="return_to" value="<?= View::e($__return) ?>">
      <label>Default unit
        <select name="default_unit"<?= $__ro ?>>
          <option value="">No default (as today)</option>
          <?php foreach ($units as $u): ?><option value="<?= View::e($u) ?>" <?= strtoupper($u) === strtoupper((string) ($__c['default_unit'] ?? '')) ? 'selected' : '' ?>><?= View::e($u) ?></option><?php endforeach; ?>
        </select>
      </label>
      <fieldset><legend>Allowed units</legend>
        <p class="help-line">None ticked = any unit.</p>
        <div class="unit-check-grid" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(9rem,1fr));gap:.25rem .75rem">
        <?php foreach ($units as $u): ?><label class="checkbox-row"><input type="checkbox" name="allowed_units[]" value="<?= View::e($u) ?>" <?= in_array(strtoupper($u), $__allowed, true) ? 'checked' : '' ?><?= $__ro ?>> <?= View::e($u) ?></label><?php endforeach; ?>
        </div>
      </fieldset>
      <label>Default HS code <small class="muted">(goods; from the HS Code master list)</small><input type="text" name="default_hs_code" list="category_hs_codes" pattern="\d{6,8}" maxlength="8" data-in-list="category_hs_codes" data-in-list-message="Pick a code from the HS Code Master List." value="<?= View::e((string) ($__c['default_hs_code'] ?? '')) ?>" placeholder="e.g. 680293"<?= $__ro ?>></label>
      <label>Packing type
        <select name="packing_type"<?= $__ro ?>>
          <option value="">Not set</option>
          <?php foreach ($packageTypes as $p): ?><option value="<?= View::e($p) ?>" <?= $p === (string) ($__c['packing_type'] ?? '') ? 'selected' : '' ?>><?= View::e($p) ?></option><?php endforeach; ?>
        </select>
      </label>
      <label>Quality documents its orders need <small class="muted">(one per line, at most <?= \App\Repositories\ProductCategoryRepository::MAX_QUALITY_DOCUMENTS ?>)</small><textarea name="quality_documents" rows="3" maxlength="1300" placeholder="e.g. Mill test certificate 3.1&#10;Drawing approval"<?= $__ro ?>><?= View::e((string) ($__c['quality_documents'] ?? '')) ?></textarea></label>
      <label>Weight per CBM (tonnes) <small class="muted">(for Ton prices and the container weight limit; also on Category price rules)</small><input type="number" name="weight_t_per_cbm" min="0.1" max="20" step="0.001" value="<?= ($__c['weight_t_per_cbm'] ?? null) !== null ? View::e(rtrim(rtrim((string) $__c['weight_t_per_cbm'], '0'), '.')) : '' ?>" placeholder="e.g. 2.7"<?= $__ro ?>></label>
      <label>T&amp;C clause set
        <select name="tc_clause_set"<?= $__ro ?>>
          <option value="">Not set</option>
          <?php foreach ($tcClauseSets as $k => $label): ?><option value="<?= View::e($k) ?>" <?= $k === (string) ($__c['tc_clause_set'] ?? '') ? 'selected' : '' ?>><?= View::e($label) ?></option><?php endforeach; ?>
        </select>
      </label>
      <?php // Owner decision D-402 (21 Nov 2026): the category's marine insurance rate (incl. breakage) and cover wording. ?>
      <div class="field-grid" id="category-insurance">
        <label>Insurance rate incl. breakage (%) <small class="muted">(CIF orders; empty = the default rate in Global pricing settings › Marine Insurance. An order with products from more than one category uses the highest rate.)</small><input type="number" name="insurance_rate_pct" min="0.0001" max="5" step="0.0001" value="<?= ($__c['insurance_rate_pct'] ?? null) !== null ? View::e(rtrim(rtrim((string) $__c['insurance_rate_pct'], '0'), '.')) : '' ?>" placeholder="e.g. 0.30 — empty = the default rate"<?= $__ro ?>></label>
        <label>Cover wording on documents <small class="muted">(printed on the Quotation and Proforma Invoice of a CIF order; empty = the default wording)</small><input type="text" name="insurance_cover_wording" maxlength="80" value="<?= View::e((string) ($__c['insurance_cover_wording'] ?? '')) ?>" placeholder="e.g. ICC (A) incl. breakage"<?= $__ro ?>></label>
      </div>
      <?php if ($canManageCatalog): ?><div class="btn-row"><button type="submit" class="btn-sm">Save settings</button></div><?php endif; ?>
    </form>
    <datalist id="category_hs_codes"><?php foreach ($hsCodes as $h): ?><option value="<?= View::e((string) $h['code']) ?>"><?= View::e((string) ($h['description'] ?? '')) ?></option><?php endforeach; ?></datalist>

  <?php elseif ($tab === 'options'): ?>
    <?php if (!empty($inheritedSpecs)): // D-435 ?><p class="muted small" data-inherited-specs>Also from <?= View::e((string) ($main['name'] ?? 'the main category')) ?> (change them there): <?= View::e(implode(', ', $inheritedSpecs)) ?>.</p><?php endif; ?>
    <?php include __DIR__ . '/../pricing/_spec_table.php'; ?>

  <?php elseif ($tab === 'rules'): ?>
    <?php include __DIR__ . '/_price_rules.php'; ?>

  <?php elseif ($tab === 'markets'): ?>
    <?php // D-441 (mockup B3): the category's own destination-market % and margin (company → category → product).
      if (!empty($__c['parent_id'])): ?>
      <p class="muted small" id="destination-markets" data-market-follows>Destination markets: a sub-category follows its main category — set them on <?= View::e((string) ($main['name'] ?? 'the main category')) ?>.</p>
    <?php else: $__own = \App\Services\DestinationMarkets::overrides('category', (int) $__c['id']); $__ro2 = !empty($canManagePricing) ? '' : ' disabled'; ?>
      <form method="post" action="/pricing/markets/override" id="destination-markets" data-market-overrides>
        <?= \App\Helpers\Csrf::field() ?><input type="hidden" name="scope" value="category"><input type="hidden" name="scope_id" value="<?= (int) $__c['id'] ?>">
        <h3>Destination markets for this category <small class="muted">(empty = the company's; a product may set its own)</small></h3>
        <table class="list">
          <tr><th></th><?php foreach (\App\Services\DestinationMarkets::markets() as $__k2 => $__m): if ($__k2 === 'standard') { continue; } ?><th><?= View::e((string) $__m['name']) ?></th><?php endforeach; ?></tr>
          <?php foreach (['price_pct' => 'Price %', 'margin_pct' => 'Margin %'] as $__k => $__lab): ?>
            <tr><td><?= $__lab ?></td><?php foreach (\App\Services\DestinationMarkets::markets() as $__k2 => $__m): if ($__k2 === 'standard') { continue; } $__v = $__own[$__k2][$__k] ?? null;
              $__ph = $__k === 'price_pct' ? 'empty = ' . \App\Services\DestinationMarkets::pctLabel((float) $__m['price_pct']) : ($__m['margin_pct'] !== null ? 'empty = ' . rtrim(rtrim(number_format((float) $__m['margin_pct'], 2, '.', ''), '0'), '.') : 'empty = Standard'); ?>
              <td><input type="number" name="<?= $__k ?>[<?= View::e($__k2) ?>]" step="0.01" min="<?= $__k === 'price_pct' ? '-50' : '0' ?>" max="<?= $__k === 'price_pct' ? '50' : '99.99' ?>" value="<?= $__v !== null ? View::e(rtrim(rtrim(number_format((float) $__v, 2, '.', ''), '0'), '.')) : '' ?>" placeholder="<?= View::e($__ph) ?>" aria-label="<?= View::e((string) $__m['name']) ?> <?= $__lab ?>" style="width:120px"<?= $__ro2 ?>></td>
            <?php endforeach; ?></tr>
          <?php endforeach; ?>
        </table>
        <p class="help-line">Example: a quartz category could set Premium +5 because of US duties. Not below the lowest margin allowed (<?= View::e(rtrim(rtrim(number_format(\App\Services\DestinationMarkets::lowestMargin(), 2, '.', ''), '0'), '.')) ?>%).</p>
        <?php if (!empty($canManagePricing)): ?><label>Reason for the change * <small class="muted">(Audit Log)</small><input type="text" name="reason" required minlength="10" maxlength="300" placeholder="e.g. quartz to the USA: US duties, Premium +5"></label><button type="submit" class="btn-sm">Save destination markets</button><?php endif; ?>
      </form>
    <?php endif; ?>

  <?php else: ?>
    <table class="list">
      <tr><th>Product</th><th>HS code</th><th>Unit</th><th>Status</th><th></th></tr>
      <?php foreach ($products as $p): ?>
        <tr><td><a href="/products/<?= (int) $p['id'] ?>"><?= View::e((string) $p['name']) ?></a><?= ($p['thick_k_factor'] ?? null) !== null || ($p['container_cbm'] ?? null) !== null || ($p['container_max_t'] ?? null) !== null ? ' <span class="badge badge-warning">own rule</span>' : '' ?></td>
          <td><?= View::e((string) $p['hs_code']) ?></td><td><?= View::e((string) ($p['reference_unit'] ?? '—')) ?></td>
          <td><?= (int) $p['is_active'] === 1 ? 'Active' : 'Inactive' ?></td><td><a class="btn-sm" href="/products/<?= (int) $p['id'] ?>">View</a></td></tr>
      <?php endforeach; ?>
      <?php if ($products === []): ?><tr><td colspan="5" class="muted">No products in this category yet.</td></tr><?php endif; ?>
    </table>
  <?php endif; ?>
</div>
