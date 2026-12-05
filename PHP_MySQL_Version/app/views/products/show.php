<?php use App\Helpers\Csrf; use App\Helpers\View; ?>
<div class="card page-wide">
  <p class="muted small"><a href="/products">&larr; Back to Products</a></p>
  <h1><?= View::e($product['name']) ?> <span class="badge <?= $product['is_active'] ? 'badge-active' : 'badge-inactive' ?>"><?= $product['is_active'] ? 'Active' : 'Inactive' ?></span></h1>
  <p class="muted">HS Code: <strong><?= View::e($product['hs_code']) ?></strong> &nbsp;·&nbsp; Origin: <?= View::e($product['origin'] ?? '—') ?></p>

  <?php // Owner decision D-358 (13 Nov 2026): a copy made by Duplicate says where it came from while it is still inactive. ?>
  <?php // D-435: a product added by a brand manager waits for approval before it can be quoted or seen by associates. ?>
  <?php $__ap = (string) ($product['approval_status'] ?? 'approved'); if ($__ap !== 'approved'): ?>
    <div class="alert<?= $__ap === 'rejected' ? ' alert-error' : '' ?>" id="approval" data-approval="<?= View::e($__ap) ?>">
      <strong><?= $__ap === 'pending' ? 'Waiting for approval' : 'Not approved' ?></strong> —
      <?= $__ap === 'pending' ? 'it cannot be quoted, ordered or seen by associates until someone with "Approve new products" approves it (Approvals › New products).'
          : 'reason: ' . View::e((string) ($product['approval_reason'] ?? '')) . '. Change what is asked, then send it again.' ?>
      <?php if ($approvalRefusal === ''): ?>
      <form method="post" action="/products/<?= (int) $product['id'] ?>/approval" class="field-grid">
        <?= \App\Helpers\Csrf::field() ?>
        <label>Note or reason <small class="muted">(needed to refuse; the brand manager sees it)</small><textarea name="reason" rows="2" maxlength="300" placeholder="e.g. HS code should be 680293 — please correct"></textarea></label>
        <div class="btn-row">
          <button type="submit" name="decision" value="approve" class="btn-sm btn-success">Approve product</button>
          <button type="submit" name="decision" value="reject" class="btn-sm btn-danger">Do not approve</button>
        </div>
      </form>
      <?php elseif ($__ap === 'rejected' && $canManage): ?>
      <form method="post" action="/products/<?= (int) $product['id'] ?>/resubmit" class="inline-form">
        <?= \App\Helpers\Csrf::field() ?>
        <button type="submit" class="btn-sm">Send for approval again</button>
      </form>
      <?php endif; ?>
    </div>
  <?php endif; ?>
  <?php if (!empty($copiedFrom)): ?>
    <div class="alert" data-copied-from style="background:var(--navy-soft);color:var(--ink);border-left:4px solid var(--navy)">Copied from <?php if ($copiedFrom['source_exists']): ?><a href="/products/<?= (int) $copiedFrom['source_id'] ?>"><?= View::e((string) $copiedFrom['source_name']) ?></a><?php else: ?>product #<?= (int) $copiedFrom['source_id'] ?> (since deleted)<?php endif; ?> on <?= View::e($copiedFrom['copied_at']) ?> by <?= View::e($copiedFrom['by']) ?>. Check the details, update the supplier price, then switch it to <strong>Active</strong>.</div>
  <?php endif; ?>
  <?php // Owner (12 Nov 2026): where the product is used; a used or active product is never deleted. ?>
  <p class="muted">Used on: <strong><?= View::e($usageText) ?></strong></p>
  <?php if ($canManage): ?>
    <p class="row-actions product-actions"><?php // owner 4 Dec 2026: Edit pricing / Edit details / Duplicate as buttons, not links (D-362 style) ?>
      <?php // D-361: Configure / Edit pricing (the base price and the three levels). ?>
      <a class="btn-sm btn-primary" href="/products/<?= (int) $product['id'] ?>/configure"><?= \App\Services\SupplierOffers::isConfigured($product) ? 'Edit pricing' : 'Configure' ?></a>
      <a class="btn-sm" href="/products/<?= (int) $product['id'] ?>/edit">Edit details</a>
      <?php if ($product['is_active']): ?>
        <form method="post" action="/products/<?= (int) $product['id'] ?>/deactivate" style="display:inline" data-confirm="Deactivate &quot;<?= View::e($product['name']) ?>&quot;? It is hidden from the active list and cannot be picked on new order lines. Orders that already use it are not changed. You can reactivate it at any time.">
          <?= Csrf::field() ?>
          <button type="submit" class="btn-sm btn-danger-outline">Deactivate</button>
        </form>
      <?php else: ?>
        <form method="post" action="/products/<?= (int) $product['id'] ?>/reactivate" style="display:inline">
          <?= Csrf::field() ?>
          <button type="submit" class="btn-sm">Reactivate</button>
        </form>
        <?php if ($deleteRefusal === null): ?>
          <form method="post" action="/products/<?= (int) $product['id'] ?>/delete" style="display:inline" data-confirm="Delete &quot;<?= View::e($product['name']) ?>&quot;? It is not used anywhere. Its supplier prices, images and price history are deleted too. This cannot be undone.">
            <?= Csrf::field() ?>
            <button type="submit" class="btn-sm btn-danger-outline">Delete…</button>
          </form>
        <?php else: ?>
          <button type="button" class="btn-sm btn-secondary" disabled title="<?= View::e($deleteRefusal) ?>">Delete</button>
          <span class="muted small"><?= View::e($deleteRefusal) ?></span>
        <?php endif; ?>
      <?php endif; ?>
      <?php // Owner decision D-358 (13 Nov 2026): a copy of this product, Inactive until checked. ?>
      <a class="btn-sm btn-secondary" href="/products/<?= (int) $product['id'] ?>/duplicate" data-duplicate-link>Duplicate</a>
    </p>
  <?php endif; ?>

  <?php // D-492 (owner 4 Dec 2026, mockups 3-4): the product page in tabs (D-472 style). Each part is captured and
  // only a tab with something in it is shown (what a person may see is unchanged). A link to an anchor inside a tab
  // (e.g. #destination-markets) opens that tab.
  $__tabHtml = []; ?>
  <?php ob_start(); ?>
  <div class="section">
    <h2>Specifications</h2>
    <p><?= nl2br(View::e($product['specifications'])) ?></p>
    <?php /* Owner decision D-255 (5 Nov 2026): the options that change the price. */
    $__su = \App\Services\AuthService::currentUser(); $__sr = $__su !== null && $__su['role_id'] !== null ? (int) $__su['role_id'] : null;
    $__canSpecs = $__su !== null && (\App\Services\PermissionService::can((int) $__su['id'], $__sr, 'view_price_buildup') || \App\Services\PermissionService::can((int) $__su['id'], $__sr, 'manage_product_specifications') || \App\Services\PermissionService::can((int) $__su['id'], $__sr, 'manage_pricing'));
    if ($__canSpecs): ?><p><a class="btn-sm btn-secondary" href="/products/<?= (int) $product['id'] ?>/specifications">Price options (specifications)</a>
      <?php // D-300 (point 12): the category's price rules; a product with its own values shows "own rule". ?>
      <?php $__catId = \App\Services\ProductSpecs::categoryIdFor($product); if ($__catId !== null && (\App\Services\PermissionService::can((int) $__su['id'], $__sr, 'view_price_buildup') || \App\Services\PermissionService::can((int) $__su['id'], $__sr, 'manage_pricing'))): ?><a class="btn-sm btn-secondary" href="/products/categories/<?= (int) $__catId ?>?tab=rules">Category price rules</a><?php endif; ?>
      <?php if (($product['thick_k_factor'] ?? null) !== null || ($product['container_cbm'] ?? null) !== null || ($product['container_max_t'] ?? null) !== null): ?> <span class="badge badge-warning" title="This product has its own price rule (× K or container) — set on Edit">own rule</span><?php endif; ?></p><?php endif; ?>
  </div>


  <?php include __DIR__ . '/_pricing_ready.php'; ?>
  <?php $__tabHtml['overview'] = trim((string) ob_get_clean()); ?>
  <?php ob_start(); ?>
  <?php include __DIR__ . '/_pricing.php'; ?>
  <?php $__tabHtml['pricing'] = trim((string) ob_get_clean()); ?>
  <?php ob_start(); ?>
  <?php include __DIR__ . '/_unit_prices.php'; // D-339 ?>
  <?php $__tabHtml['units'] = trim((string) ob_get_clean()); ?>
  <?php ob_start(); ?>
  <?php if ($canViewPricing): ?>
  <div class="section">
    <?php // Owner decision D-335 (12 Nov 2026): "Costs to FOB" replaces the old default cost components. ?>
    <h2>Costs to FOB</h2>
    <p class="muted small">Added to every supplier price of this product: CHA + transport per container (turned into a cost per CBM from what one container holds), and packing + loading when a supplier price does not include them.</p>
    <div class="kv-grid">
      <?php if ($sees['logistics']): ?>
      <div><span class="k">CHA + transport per container (₹)</span><span class="v"><?= ($product['cha_transport_per_container'] ?? null) === null ? '—' : number_format((float) $product['cha_transport_per_container'], 2) ?></span></div>
      <div><span class="k">Packing + loading per unit (₹)</span><span class="v"><?= ($product['default_packing_cost'] ?? null) === null && ($product['default_loading_cost'] ?? null) === null ? '—' : number_format((float) ($product['default_packing_cost'] ?? 0) + (float) ($product['default_loading_cost'] ?? 0), 2) ?></span></div><?php endif; ?>
    </div>
  </div>
  <?php endif; ?>
  <?php if ($canViewPricing && !empty($canSeeSuppliers)): ?>
  <div class="section">
    <h2>Suppliers</h2>
    <table class="list">
      <tr>
        <th>Supplier</th><th>Location</th><th>Contact</th><th>FOB Source</th><th>Effective FOB</th><th>Used for pricing</th><th></th>
      </tr>
      <?php if (empty($suppliers)): ?>
        <tr><td colspan="7" class="muted">No suppliers on file yet.</td></tr>
      <?php endif; ?>
      <?php foreach ($suppliers as $s): ?>
        <tr>
          <td><?= View::e($s['supplier_name']) ?></td>
          <td><?= View::e($s['location'] ?? '—') ?></td>
          <td>
            <?= View::e($s['contact_person'] ?? '—') ?>
            <?php if ($s['contact_phone']): ?><br><small class="muted"><?= View::e($s['contact_phone']) ?></small><?php endif; ?>
            <?php if ($s['contact_email']): ?><br><small class="muted"><?= View::e($s['contact_email']) ?></small><?php endif; ?>
          </td>
          <td><?= $s['fob_source'] === 'computed' ? 'Computed <small class="muted">(adds up the cost parts)</small>' : View::e(ucfirst($s['fob_source'])) ?></td>
          <td><?= $s['effective_fob'] === null ? 'To Be Confirmed' : number_format((float) $s['effective_fob'], 2) ?></td>
          <td><?= $s['is_primary'] ? '&#9733;' : '' ?></td>
          <td>
            <?php if ($canManage): ?>
              <?php if (!$s['is_primary']): ?>
                <form method="post" action="/products/suppliers/<?= (int) $s['id'] ?>/set-primary" style="display:inline">
                  <?= Csrf::field() ?>
                  <button type="submit" class="btn-sm">Use for pricing</button>
                </form>
              <?php endif; ?>
              <details style="display:inline-block">
                <summary class="btn-sm" style="display:inline-block;cursor:pointer">Edit</summary>
                <div class="card-nested">
                  <form method="post" action="/products/suppliers/<?= (int) $s['id'] ?>/update">
                    <?= Csrf::field() ?>
                    <label>Supplier Name *<input type="text" name="supplier_name" value="<?= View::e($s['supplier_name']) ?>" required placeholder="e.g. Sri Balaji Granites" maxlength="255"></label>
                    <label>Location<input type="text" name="location" value="<?= View::e($s['location'] ?? '') ?>" placeholder="e.g. Krishnagiri, Tamil Nadu" maxlength="150"></label>
                    <label>Contact Person<input type="text" name="contact_person" value="<?= View::e($s['contact_person'] ?? '') ?>" placeholder="e.g., Sales Manager" maxlength="150"></label>
                    <label>Contact Phone<input type="tel" name="contact_phone" pattern="\+?[0-9][0-9 \-]{6,18}" title="Digits, spaces or dashes, with the country code, e.g. +91-0000000000" value="<?= View::e($s['contact_phone'] ?? '') ?>" placeholder="e.g. +91-0000000000" maxlength="50"></label>
                    <label>Contact Email<input type="email" name="contact_email" value="<?= View::e($s['contact_email'] ?? '') ?>" placeholder="e.g. name@company.com" maxlength="150"></label>
                    <?php // Owner decision D-338 (2a): "add up the cost parts" (Computed) only for a price already saved that way — it can be turned into one typed price. ?>
                    <?php if ($s['fob_source'] === 'computed'): ?>
                    <label>FOB Source
                      <select name="fob_source">
                        <option value="computed" selected>Computed — adds up the cost parts (older price)</option>
                        <option value="direct">Direct — change to one typed price (FOB Value)</option>
                      </select>
                    </label>
                    <label>FOB Value (direct only)<input type="number" step="0.01" min="0" name="fob_value" value="<?= View::e($s['fob_value'] !== null ? (string) $s['fob_value'] : '') ?>" placeholder="e.g. 4500.00"></label>
                    <label>Factory Cost override<input type="number" step="0.01" min="0" name="factory_cost" value="<?= View::e($s['factory_cost'] !== null ? (string) $s['factory_cost'] : '') ?>" placeholder="e.g. 350000"></label>
                    <label>Transportation Cost override<input type="number" step="0.01" min="0" name="transportation_cost" value="<?= View::e($s['transportation_cost'] !== null ? (string) $s['transportation_cost'] : '') ?>" placeholder="e.g. 9000"></label>
                    <label>Packing Cost override<input type="number" step="0.01" min="0" name="packing_cost" value="<?= View::e($s['packing_cost'] !== null ? (string) $s['packing_cost'] : '') ?>" placeholder="e.g. 12000"></label>
                    <label>Loading Cost override<input type="number" step="0.01" min="0" name="loading_cost" value="<?= View::e($s['loading_cost'] !== null ? (string) $s['loading_cost'] : '') ?>" placeholder="e.g. 8000"></label>
                    <label>CHA Cost override<input type="number" step="0.01" min="0" name="cha_cost" value="<?= View::e($s['cha_cost'] !== null ? (string) $s['cha_cost'] : '') ?>" placeholder="e.g. 15000"></label>
                    <?php else: ?>
                    <input type="hidden" name="fob_source" value="direct">
                    <label>FOB Value (₹)<input type="number" step="0.01" min="0" name="fob_value" value="<?= View::e($s['fob_value'] !== null ? (string) $s['fob_value'] : '') ?>" placeholder="e.g. 4500.00"></label>
                    <?php endif; ?>
                    <label>Notes<textarea name="notes" rows="2" placeholder="Optional notes"><?= View::e($s['notes'] ?? '') ?></textarea></label>
                    <label><input type="checkbox" name="is_primary" value="1" <?= $s['is_primary'] ? 'checked' : '' ?>> Used for pricing</label>
                    <button type="submit" class="btn-sm">Save</button>
                  </form>
                </div>
              </details>
              <form method="post" action="/products/suppliers/<?= (int) $s['id'] ?>/delete" style="display:inline" onsubmit="return confirm('Remove this supplier?');">
                <?= Csrf::field() ?>
                <button type="submit" class="btn-sm btn-danger">Delete</button>
              </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </table>

    <?php if ($canManage): ?>
      <details>
        <summary class="btn-sm" style="display:inline-block;cursor:pointer">+ Add Supplier</summary>
        <div class="card-nested">
          <form method="post" action="/products/<?= (int) $product['id'] ?>/suppliers/add">
            <?= Csrf::field() ?>
            <label>Supplier Name *<input type="text" name="supplier_name" required placeholder="e.g. Sri Balaji Granites" maxlength="255"></label>
            <label>Location<input type="text" name="location" placeholder="e.g. Krishnagiri, Tamil Nadu" maxlength="150"></label>
            <label>Contact Person<input type="text" name="contact_person" placeholder="e.g., Sales Manager" maxlength="150"></label>
            <label>Contact Phone<input type="tel" name="contact_phone" pattern="\+?[0-9][0-9 \-]{6,18}" title="Digits, spaces or dashes, with the country code, e.g. +91-0000000000" placeholder="e.g. +91-0000000000" maxlength="50"></label>
            <label>Contact Email<input type="email" name="contact_email" placeholder="e.g. name@company.com" maxlength="150"></label>
            <?php // Owner decision D-338 (2a): a new price is one typed price — "add up the cost parts" is no longer offered. ?>
            <input type="hidden" name="fob_source" value="direct">
            <label>FOB Value (₹)<input type="number" step="0.01" min="0" name="fob_value" placeholder="e.g. 4500.00"></label>
            <label>Notes<textarea name="notes" rows="2" placeholder="Optional notes"></textarea></label>
            <label><input type="checkbox" name="is_primary" value="1"> Used for pricing</label>
            <button type="submit" class="btn-sm btn-accent">Add Supplier</button>
          </form>
        </div>
      </details>
    <?php endif; ?>
  </div>

  <div class="section">
    <h2>Misc Charges <span class="muted small">(reference only — never included in any FOB calculation)</span></h2>
    <table class="list">
      <tr><th>Label</th><th>Amount</th><th>Notes</th><th></th></tr>
      <?php if (empty($miscCharges)): ?>
        <tr><td colspan="4" class="muted">No misc charges on file.</td></tr>
      <?php endif; ?>
      <?php foreach ($miscCharges as $mc): ?>
        <tr>
          <td><?= View::e($mc['label']) ?></td>
          <td><?= number_format((float) $mc['amount'], 2) ?></td>
          <td><?= View::e($mc['notes'] ?? '') ?></td>
          <td>
            <?php if ($canManage): ?>
              <form method="post" action="/products/misc-charges/<?= (int) $mc['id'] ?>/delete" style="display:inline" onsubmit="return confirm('Remove this misc charge?');">
                <?= Csrf::field() ?>
                <button type="submit" class="btn-sm btn-danger">Delete</button>
              </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </table>
    <?php if ($canManage): ?>
      <form method="post" action="/products/<?= (int) $product['id'] ?>/misc-charges/add" style="display:flex;gap:8px;align-items:center">
        <?= Csrf::field() ?>
        <input type="text" name="label" placeholder="e.g. Bank charges" required aria-label="Label">
        <input type="number" step="0.01" min="-999999999999.99" max="999999999999.99" name="amount" placeholder="Amount" required aria-label="Amount">
        <input type="text" name="notes" placeholder="Notes (optional)" aria-label="Notes">
        <button type="submit" class="btn-sm btn-accent">Add</button>
      </form>
    <?php endif; ?>
  </div>
  <?php else: ?>
    <p class="muted">You do not have permission to view supplier prices or misc charges for this product.</p>
  <?php endif; ?>
  <?php $__tabHtml['suppliers'] = trim((string) ob_get_clean()); ?>
  <?php ob_start(); ?>
  <div class="section">
    <h2>Images</h2>
    <div class="asset-grid">
      <?php foreach ($images as $img): ?>
        <div class="asset-tile" style="position:relative">
          <img src="/products/images/<?= (int) $img['id'] ?>/view" alt="Product image" class="asset-preview">
          <?php if ($canManage): ?>
            <form method="post" action="/products/images/<?= (int) $img['id'] ?>/delete" style="position:absolute;top:4px;right:4px" onsubmit="return confirm('Remove this image?');">
              <?= Csrf::field() ?>
              <button type="submit" class="btn-sm btn-danger" title="Remove image">&times;</button>
            </form>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
      <?php if (empty($images)): ?><p class="muted">No images uploaded yet.</p><?php endif; ?>
    </div>
    <?php if ($canManage): ?>
      <form method="post" action="/products/<?= (int) $product['id'] ?>/images/upload" enctype="multipart/form-data" style="margin-top:0.75rem">
        <?= Csrf::field() ?>
        <input type="file" name="image" accept=".png,.jpg,.jpeg" required aria-label="Image">
        <button type="submit" class="btn-sm">Upload Image</button>
      </form>
    <?php endif; ?>
  </div>
  <?php $__tabHtml['images'] = trim((string) ob_get_clean()); ?>
  <?php $__tabLabels = ['overview' => 'Overview', 'pricing' => $pricingFull !== null ? 'Price build-up & markets' : 'Price', 'units' => 'Prices in other units',
      'suppliers' => 'Suppliers & costs' . (!empty($canSeeSuppliers) && $canViewPricing ? ' (' . count($suppliers ?? []) . ')' : ''), 'images' => 'Images (' . count($images ?? []) . ')'];
  $__tabShown = array_filter($__tabHtml, static fn (string $h): bool => $h !== ''); ?>
  <div class="staff-tabs product-tabs" data-page-tabs>
    <div class="tabs-nav" role="tablist">
      <?php foreach (array_keys($__tabShown) as $__i => $__k): ?><button type="button" class="tab-btn" data-tab-target="product-<?= $__k ?>" aria-selected="<?= $__i === 0 ? 'true' : 'false' ?>"><?= View::e($__tabLabels[$__k]) ?></button><?php endforeach; ?>
    </div>
    <?php foreach ($__tabShown as $__k => $__h): ?><div id="product-<?= $__k ?>" data-page-tab-panel><?= $__h ?></div><?php endforeach; ?>
  </div>
</div>
