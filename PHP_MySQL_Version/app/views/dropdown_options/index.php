<?php use App\Helpers\Csrf; use App\Helpers\DropdownListLabels; ?>
<div class="card page-wide">
  <h1>Dropdown lists</h1>
  <p class="muted">The choices shown in drop-downs across the app — e.g. Container type on the Quotation form, Certificate of origin type. An option is never deleted outright; deactivate one you no longer want instead, since an older order or submission may still carry its exact text.</p>

  <?php // Settings audit s4 (5 Dec 2026): pick a list on the left (plain names, option counts); the chosen list on the right. ?>
  <div class="sop-layout list-picker-layout">
    <nav class="sop-nav list-picker" aria-label="Dropdown lists" data-testid="list-picker">
      <ul class="sop-chapter-list">
        <?php foreach ($grouped as $__k => $__opts): ?>
          <li><a href="/admin/dropdown-options?list=<?= htmlspecialchars(rawurlencode((string) $__k)) ?>"<?= (string) $__k === $selectedKey ? ' class="active" aria-current="page"' : '' ?>><?= htmlspecialchars(DropdownListLabels::name((string) $__k)) ?> <span class="muted small">(<?= count($__opts) ?>)</span></a></li>
        <?php endforeach; ?>
      </ul>
    </nav>
    <div class="list-picker-body" style="min-width:0">
  <?php foreach ($grouped as $listKey => $options): if ((string) $listKey !== $selectedKey) { continue; } ?>
    <?php $__finish = $listKey === \App\Services\SurfaceFinishList::LIST_KEY; // D-357: the one list of surface-finish names ?>
    <div class="section" id="list-<?= htmlspecialchars($listKey) ?>">
      <h2><?= htmlspecialchars(DropdownListLabels::name((string) $listKey)) ?> <small class="muted" title="Technical name"><?= htmlspecialchars($listKey) ?></small></h2>
      <?php if ($__finish): ?>
        <p class="notice notice-info small" data-testid="finish-used-in">Used in: <b>Pick from Products</b> (price per finish in Pricing › Specifications), <b>order lines</b>, the <b>Supplier PO</b>, the <b>buyer's quotation form</b> and every <b>document</b>. This is the one place to name a finish — a rename here reaches Pick from Products, Pricing › Specifications and the lines of orders whose quotation is not approved yet.</p>
      <?php endif; ?>
      <form method="post" action="/admin/dropdown-options/<?= urlencode($listKey) ?>/update">
        <?= Csrf::field() ?>
        <table class="list">
          <tr><th>Option</th><th>Order</th><th>Default</th><th>Active</th><?php if ($__finish): ?><th>Price change (from Pricing › Specifications)</th><?php if (!empty($productForms)): ?><th>Offered for forms</th><?php endif; ?><?php endif; ?></tr>
          <?php foreach ($options as $o): ?>
            <tr>
              <td><input type="text" name="option_value[<?= (int) $o['id'] ?>]" required<?= $__finish ? ' maxlength="' . \App\Services\SurfaceFinishList::MAX_NAME . '"' : '' ?> value="<?= htmlspecialchars($o['option_value']) ?>" placeholder="<?= $__finish ? 'e.g., Natural Polish' : 'e.g., 20ft Standard' ?>" aria-label="Option value" style="min-width:10rem"><?php if ($__finish && isset($finishSaved['renamed'][(int) $o['id']])): ?> <small class="muted">was "<?= htmlspecialchars((string) $finishSaved['renamed'][(int) $o['id']]) ?>"</small><?php endif; ?></td>
              <td><input type="number" min="0" step="1" required name="sort_order[<?= (int) $o['id'] ?>]" value="<?= (int) $o['sort_order'] ?>" placeholder="e.g., 1" style="width:4rem" aria-label="Sort order"></td>
              <td><input type="radio" name="default_id" value="<?= (int) $o['id'] ?>" <?= $o['is_default'] ? 'checked' : '' ?> aria-label="Default option"></td>
              <td><input type="checkbox" name="is_active[<?= (int) $o['id'] ?>]" value="1" <?= $o['is_active'] ? 'checked' : '' ?> aria-label="Is active"></td>
              <?php if ($__finish): ?>
                <td class="finish-price"><?php foreach ($finishPrices[(int) $o['id']] ?? [] as $__fp): ?><div><?= $__fp['category'] !== '' ? htmlspecialchars($__fp['category']) . ': ' : '' ?><?= htmlspecialchars($__fp['text']) ?><?php if ($__fp['unset']): ?> <a class="tag tag-gold" href="<?= htmlspecialchars($__fp['link']) ?>">set it in Pricing › Specifications</a><?php endif; ?></div><?php endforeach; ?><?php if (($finishPrices[(int) $o['id']] ?? []) === []): ?><span class="muted">—</span><?php endif; ?></td>
                <?php // D-383 (18 Nov 2026): the forms of stone this finish is offered for (a form with no ticks at all offers every finish). ?>
                <?php if (!empty($productForms)): ?>
                <td class="finish-forms small" data-testid="finish-forms-<?= (int) $o['id'] ?>"><?php foreach ($productForms as $__pf): ?><label class="inline"><input type="checkbox" name="finish_forms[<?= (int) $o['id'] ?>][<?= (int) $__pf['id'] ?>]" value="1"<?= in_array((int) $__pf['id'], $finishFormMap[(int) $o['id']] ?? [], true) ? ' checked' : '' ?>> <?= htmlspecialchars((string) $__pf['name']) ?></label> <?php endforeach; ?></td>
                <?php endif; ?>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
        </table>
        <?php if ($__finish && !empty($productForms)): ?>
          <input type="hidden" name="finish_forms_present" value="1">
          <p class="muted small">Offered for forms: an order line sold as a form offers only the finishes ticked for it (<?php if (!empty($canOpenForms)): ?><a href="/pricing/forms">Forms of stone</a><?php else: ?>Pricing › Forms of stone<?php endif; ?>); a form with no finish ticked offers every finish. Lines already saved keep their finish.</p>
          <label>Reason <small class="muted">(needed when you change the forms a finish is offered for)</small><input type="text" name="reason" minlength="10" maxlength="500" placeholder="e.g. Flamed is not offered on raw blocks"></label>
        <?php endif; ?>
        <button type="submit" class="btn-sm">Save changes</button>
      </form>
      <?php if ($__finish && !empty($finishSaved['messages'])): ?>
        <div class="alert alert-success finish-saved" data-testid="finish-saved">
          <?php foreach ($finishSaved['messages'] as $__m): ?>
            <div><b>Saved.</b> <?= htmlspecialchars((string) $__m['saved']) ?></div>
            <div class="small muted"><?= htmlspecialchars((string) $__m['kept']) ?></div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <form method="post" action="/admin/dropdown-options/<?= urlencode($listKey) ?>/create" class="btn-row">
        <?= Csrf::field() ?>
        <input type="text" name="option_value" required<?= $__finish ? ' maxlength="' . \App\Services\SurfaceFinishList::MAX_NAME . '"' : '' ?> placeholder="<?= htmlspecialchars(DropdownListLabels::addPlaceholder((string) $listKey)) ?>" aria-label="Add an option to <?= htmlspecialchars(DropdownListLabels::name((string) $listKey)) ?>">
        <button type="submit" class="btn-sm btn-secondary">+ Add option</button>
      </form>
    </div>
  <?php endforeach; ?>
    </div>
  </div>
</div>
<script>
// Settings audit s4: an older link to a list's anchor (e.g. #list-surface_finish from Pricing ›
// Specifications) opens that list.
(function () {
  if (/[?&]list=/.test(window.location.search)) { return; }
  var m = /^#list-(.+)$/.exec(window.location.hash);
  if (m) { window.location.replace('/admin/dropdown-options?list=' + m[1] + window.location.hash); }
})();
</script>
