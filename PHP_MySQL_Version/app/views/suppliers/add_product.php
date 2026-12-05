<?php
use App\Helpers\View;

/**
 * Owner decision D-360 (13 Nov 2026): "+ Add product" opened from the Suppliers list — the same
 * form as the Edit supplier page's panel (suppliers/_add_product.php). Saving goes back to the
 * list with a green message. Node twin: add_product.njk.
 */
$__sup = $addProduct['supplier'];
?>
<div class="card page-wide">
  <?php // App redesign (5 Dec 2026, mockup a07): a full-size page heading; Cancel (secondary) goes back to the list. ?>
  <h1>Add product — <?= View::e((string) $__sup['supplier_legal_name']) ?></h1>
  <div class="add-offer-panel">
    <?php require __DIR__ . '/_add_product.php'; ?>
  </div>
</div>
